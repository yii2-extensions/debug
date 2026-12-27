<?php

declare(strict_types=1);

namespace yii\debug\collectors;

use Closure;
use PDO;
use PHPForge\Debug\Panel\Db\{DbSnapshot, QueryRow};
use PHPForge\Debug\Panel\Profile\ProfileTimings;
use Yii;
use yii\base\Event;
use yii\db\Connection;
use yii\debug\db\DebugPdoStatement;
use yii\debug\LogTarget;
use yii\log\Logger;

use function array_filter;
use function array_pad;
use function array_shift;
use function array_values;
use function count;
use function hash;
use function hash_algos;
use function in_array;
use function is_int;
use function is_string;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * Captures every database query emitted during the request for the Database panel.
 *
 * Hooks every DB connection so each prepared statement records its row count, calculates per-query timings from the
 * profile log, and exposes the totals the exported summary adopts (query count, excessive callers).
 *
 * The hook installs {@see PDO::ATTR_STATEMENT_CLASS} on each profiled connection, an attribute PDO rejects on
 * persistent instances, so persistent PDO connections are not supported while the collector is active.
 *
 * @phpstan-import-type LogTuple from \PHPForge\Debug\Panel\Log\LogSnapshot
 */
class DbCollector extends Collector
{
    /**
     * Application component id of the DB connection whose prepared statements are instrumented.
     */
    public string $db = 'db';
    /**
     * @var list<string> Profile log categories scanned for query timings.
     */
    public array $dbEventNames = [
        'yii\db\Command::query',
        'yii\db\Command::execute',
    ];
    /**
     * Number of DB calls the same backtrace can make before being flagged as an "Excessive Caller". `null` disables
     * the check.
     */
    public int|null $excessiveCallerThreshold = null;
    /**
     * @var list<string> Paths whose backtrace frames are skipped when determining the "Caller".
     *
     * Empty by default, so every frame counts. Path aliases are resolved through {@see Yii::getAlias()}.
     */
    public array $ignoredPathsInBacktrace = [];

    /**
     * @var (Closure(Event): void)|null Active class-level after-open listener, kept so {@see stop()} can detach it.
     */
    private Closure|null $afterOpenListener = null;
    /**
     * Request tag the counts in {@see DebugPdoStatement::$rowCounts} belong to: `false` while no window has been
     * opened, `null` for the window {@see instrument()} opens during the module bootstrap, before the log target
     * exists.
     */
    private string|false|null $countsTag = false;
    /**
     * Whether the statement hook is installed; guards {@see instrument()} against reinstalling the listener and
     * against reopening the row-count window.
     */
    private bool $instrumented = false;
    /**
     * @var list<LogTuple>|null Current database profile logs
     */
    private array|null $profileLogs = null;
    /**
     * @var array<int, array{
     *   info: string,
     *   category: string,
     *   timestamp: float,
     *   trace: array<int, array<string, mixed>>,
     *   level: int,
     *   duration: float,
     *   memory: int,
     *   memoryDiff: int,
     *   traceHash: string
     * }>|null Current database request timings
     */
    private array|null $timings = null;

    /**
     * @var string|null Algorithm used to hash the backtrace for stable identification.
     */
    private static string|null $traceHashAlgo = null;

    /**
     * Calculates and caches the per-query timings for the request, dropping backtrace frames that match
     * {@see $ignoredPathsInBacktrace} and tagging each timing with a stable hash of its remaining trace.
     *
     * The first call reads the log messages buffered so far and keeps the result until the collector stops, so call
     * it once the request's messages are complete, as the capture does when the logger writes it.
     *
     * @return array<int, array{
     *   info: string,
     *   category: string,
     *   timestamp: float,
     *   trace: array<int, array<string, mixed>>,
     *   level: int,
     *   duration: float,
     *   memory: int,
     *   memoryDiff: int,
     *   traceHash: string
     * }> Timings indexed sequentially, each carrying the SQL token, category, capture timestamp, trace, nesting
     * level, duration, memory snapshots, and trace hash.
     */
    public function calculateTimings(): array
    {
        if ($this->timings === null) {
            $this->timings = [];

            $rawTimings = ProfileTimings::calculate($this->getProfileLogs());

            $ignoredPathsInBacktrace = array_map(Yii::getAlias(...), $this->ignoredPathsInBacktrace);

            $hashAlgo = self::traceHashAlgo();

            foreach ($rawTimings as $timing) {
                if ($ignoredPathsInBacktrace !== []) {
                    foreach ($timing['trace'] as $index => $trace) {
                        $file = $trace['file'] ?? null;

                        if (!is_string($file)) {
                            continue;
                        }

                        foreach ($ignoredPathsInBacktrace as $ignoredPathInBacktrace) {
                            if (str_starts_with($file, $ignoredPathInBacktrace)) {
                                unset($timing['trace'][$index]);
                            }
                        }
                    }

                    $timing['trace'] = array_values($timing['trace']);
                }

                $timing['traceHash'] = hash($hashAlgo, json_encode($timing['trace'], JSON_THROW_ON_ERROR));

                $this->timings[] = $timing;
            }
        }

        return $this->timings;
    }

    /**
     * Counts how many times the same backtrace originated a DB query.
     *
     * @return array<string, int> Call counts indexed by the backtrace hash of the caller.
     */
    public function countCallerCals(): array
    {
        $counts = [];

        foreach ($this->resolveRows() as $row) {
            $counts[$row->getTraceHash()] = ($counts[$row->getTraceHash()] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * Returns the call counts for backtraces that issued at least {@see $excessiveCallerThreshold} queries.
     *
     * @return array<string, int> Call counts indexed by the backtrace hash of each excessive caller; empty when the
     * check is disabled.
     */
    public function getExcessiveCallers(): array
    {
        if ($this->excessiveCallerThreshold === null) {
            return [];
        }

        return array_filter(
            $this->countCallerCals(),
            fn(int $count): bool => $count >= $this->excessiveCallerThreshold,
        );
    }

    /**
     * Returns the number of distinct backtraces flagged as excessive callers.
     *
     * @return int Number of distinct backtraces that issued at least the threshold number of queries.
     */
    public function getExcessiveCallersCount(): int
    {
        return count($this->getExcessiveCallers());
    }

    /**
     * Returns the profile log entries scanned for query timings (categories listed in {@see $dbEventNames}).
     *
     * The first call reads the log messages buffered so far and keeps the result until the collector stops; read the
     * entries once the request's messages are complete.
     *
     * @return list<LogTuple> Profile log entries in capture order.
     */
    public function getProfileLogs(): array
    {
        if ($this->profileLogs === null) {
            $this->profileLogs = $this->getLogMessages(Logger::LEVEL_PROFILE, $this->dbEventNames);
        }

        return $this->profileLogs;
    }

    /**
     * Returns the stable ID pairing this collector with the Database panel.
     *
     * @return string Stable collector ID.
     */
    public function id(): string
    {
        return 'db';
    }

    /**
     * Installs the {@see DebugPdoStatement} class on every DB connection so each prepared statement records its
     * `rowCount()`.
     *
     * The hook is applied through {@see PDO::ATTR_STATEMENT_CLASS} rather than `Connection::$commandClass`, since the
     * latter is not exposed by every Yii 2 fork. Connections already instantiated and open are hooked immediately; a
     * class-level {@see Connection::EVENT_AFTER_OPEN} listener covers every connection opened later in the request,
     * whatever its component id. Instrumenting them all keeps the recorded counts aligned with the profile timings,
     * which the logger collects from every profiled connection.
     *
     * {@see \yii\debug\Module::initCollectors()} calls this while the debugger bootstraps, ahead of the panels, so
     * queries issued by a panel constructor are counted as well; that first call also opens the row-count window.
     * Reinstallation is skipped while the hook is active, so the counts recorded so far survive {@see start()}.
     * Installing the hook turns recording back on after {@see uninstrument()}.
     */
    public function instrument(): void
    {
        if ($this->instrumented) {
            return;
        }

        $db = Yii::$app->get($this->db, false);

        if (!$db instanceof Connection) {
            return;
        }

        $this->instrumented = true;

        DebugPdoStatement::$recording = true;

        if ($this->countsTag === false) {
            // The log target, and with it the request tag, is wired after the collectors: leave the window anonymous
            // until start() adopts the tag of the request it belongs to.
            $this->countsTag = null;

            DebugPdoStatement::$rowCounts = [];
        }

        foreach (Yii::$app->getComponents(false) as $component) {
            self::installStatementClass($component);
        }

        $this->afterOpenListener = static function (Event $event): void {
            self::installStatementClass($event->sender);
        };

        Event::on(Connection::class, Connection::EVENT_AFTER_OPEN, $this->afterOpenListener);
    }

    /**
     * Stops recording row counts and discards those recorded, for a command the module does not capture.
     *
     * Connections opened afterwards are no longer hooked, and statements already hooked keep executing without
     * recording, so a long-running command keeps no row counts however many statements it runs. Recording stays off
     * for the whole process until {@see instrument()} installs the hook again.
     */
    public function uninstrument(): void
    {
        $this->detachListener();

        DebugPdoStatement::$recording = false;
        DebugPdoStatement::$rowCounts = [];
    }

    /**
     * Resolves the logger timings into typed query rows and snapshots them.
     *
     * @return DbSnapshot|null Captured query payload; `null` when the collector never started.
     */
    protected function snapshot(): DbSnapshot|null
    {
        if (!$this->isStarted()) {
            return null;
        }

        return DbSnapshot::capture($this->resolveRows());
    }

    /**
     * Resets the per-request caches, binds the row-count window to the current request tag, and installs the statement
     * hook through {@see instrument()} when the module has not already done so.
     *
     * The counts are discarded only when they belong to another request, so the collector survives being restarted
     * inside one request: {@see LogTarget::export()} runs a full startup/shutdown cycle, and runs again when the
     * request logs more after its capture was written.
     */
    protected function start(): void
    {
        $this->profileLogs = null;
        $this->timings = null;

        $logTarget = $this->module?->logTarget;
        $tag = $logTarget instanceof LogTarget ? $logTarget->tag : null;

        if ($this->countsTag !== null && $this->countsTag !== $tag) {
            DebugPdoStatement::$rowCounts = [];
        }

        $this->countsTag = $tag;

        $this->instrument();
    }

    /**
     * Detaches the class-level after-open listener and clears the per-request caches, so a reused worker process starts
     * clean.
     *
     * The recorded row counts stay in place: they are discarded by the next {@see start()} that belongs to a different
     * request, which keeps them readable when the same request captures more than once.
     */
    protected function stop(): void
    {
        $this->detachListener();

        $this->profileLogs = null;
        $this->timings = null;
    }

    /**
     * Detaches the class-level after-open listener, so connections opened later are not hooked, and marks the hook as
     * removed so the next {@see instrument()} installs it again.
     */
    private function detachListener(): void
    {
        if ($this->afterOpenListener !== null) {
            Event::off(Connection::class, Connection::EVENT_AFTER_OPEN, $this->afterOpenListener);

            $this->afterOpenListener = null;
        }

        $this->instrumented = false;
    }

    /**
     * Installs the row-count statement class on the given candidate when it is an open DB connection.
     *
     * @param mixed $candidate Application component or event sender to hook; anything but an open {@see Connection} is
     * ignored.
     */
    private static function installStatementClass(mixed $candidate): void
    {
        if ($candidate instanceof Connection && $candidate->enableProfiling) {
            $candidate->pdo?->setAttribute(
                PDO::ATTR_STATEMENT_CLASS,
                [
                    DebugPdoStatement::class,
                    // SQLite reports no count for the rows a statement returns, only for those it changes.
                    [$candidate->getDriverName() !== 'sqlite'],
                ],
            );
        }
    }

    /**
     * Resolves the typed query rows from the live logger timings.
     *
     * Row counts are appended from the moment {@see instrument()} installs the statement hook and every instrumented
     * execution contributes exactly one entry, so the recorded list maps onto the trailing timings: queries the logger
     * profiled before the hook was in place (the debugger's own bootstrap, or another bootstrap component) report
     * `null`. The list is therefore left-padded to the timing count instead of being read by absolute position, which
     * would shift every count onto the wrong query. Counts outnumbering timings means the profiler missed executions
     * the hook saw, leaving nothing to align against; the whole request falls back to `null`.
     *
     * @return list<QueryRow> Rows in capture order.
     */
    private function resolveRows(): array
    {
        $timings = $this->calculateTimings();

        $rowCounts = DebugPdoStatement::$rowCounts;

        $rows = [];

        $aligned = count($rowCounts) > count($timings) ? [] : array_pad($rowCounts, -count($timings), null);

        foreach ($timings as $seq => $timing) {
            $count = array_shift($aligned);

            $rows[] = QueryRow::fromTiming(
                $timing,
                QueryRow::extractType($timing['info']),
                $seq,
                is_int($count) && $count >= 0 ? $count : null,
            );
        }

        return $rows;
    }

    /**
     * Returns the hash algorithm used to fingerprint backtraces.
     *
     * Prefers `xxh3`, falling back to `crc32` on hosts whose PHP installation does not expose it. The answer is
     * cached because {@see hash_algos()} is process-stable.
     *
     * @return string Hash algorithm name usable with {@see hash()}.
     */
    private static function traceHashAlgo(): string
    {
        if (self::$traceHashAlgo === null) {
            self::$traceHashAlgo = in_array('xxh3', hash_algos(), true) ? 'xxh3' : 'crc32';
        }

        return self::$traceHashAlgo;
    }
}
