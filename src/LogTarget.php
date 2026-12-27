<?php

declare(strict_types=1);

namespace yii\debug;

use Override;
use PHPForge\Debug\Collector\CollectorCoordinator;
use PHPForge\Debug\Helper\{Coerce, Vocabulary};
use PHPForge\Debug\Storage\{DebugSnapshot, PanelFailure, RequestSummary};
use Throwable;
use Yii;
use yii\base\Exception;
use yii\console\Request as ConsoleRequest;
use yii\debug\collectors\{DbCollector, MailCollector};
use yii\debug\panels\JsonPanel;
use yii\debug\service\{CoreDefinitions, ServerRequestReader};
use yii\debug\storage\SnapshotStore;
use yii\log\Target;

use function array_intersect_key;
use function array_push;
use function array_values;
use function bin2hex;
use function count;
use function is_array;
use function microtime;
use function random_bytes;

/**
 * Per-request JSON snapshot collector consumed by the debug toolbar.
 *
 * @phpstan-import-type LogMessage from \yii\log\Logger
 */
class LogTarget extends Target
{
    /**
     * Collectors that read the messages of this target, indexed by ID.
     */
    private const array LOG_COLLECTORS = ['db' => true, 'dump' => true, 'log' => true, 'profiling' => true];

    /**
     * Unique tag identifying the current request.
     */
    public string $tag = '';

    /**
     * Capture written for the current request while it can still be completed, or `null`.
     */
    private DebugSnapshot|null $captured = null;
    /**
     * Messages the written capture holds, kept to complete it when the request logs more.
     *
     * @var array<int, LogMessage>
     */
    private array $capturedMessages = [];
    /**
     * Time the debugger started capturing the current request.
     */
    private float $captureStart;
    /**
     * Whether a final flush of the current request already wrote its capture.
     */
    private bool $exported = false;
    /**
     * Number of requests, or console commands, this target has captured.
     */
    private int $requests = 0;
    /**
     * Memoized snapshot store bound to the module's data path, instantiated lazily by {@see store()}.
     */
    private SnapshotStore|null $store = null;

    /**
     * Adopts the owning module and registers itself as the module's log target when none is wired yet, so collectors
     * reading through {@see Module::$logTarget} see the messages this target accumulates.
     *
     * @param Module $module Debugger module owning this target.
     * @param array<string, mixed> $config Standard {@see \yii\base\BaseObject} configuration.
     */
    public function __construct(public Module $module, array $config = [])
    {
        parent::__construct($config);

        $this->tag = bin2hex(random_bytes(16));

        // a request that fails before `beginRequest()` is captured too.
        $this->captureStart = microtime(true);

        if (!$module->logTarget instanceof self) {
            $module->logTarget = $this;
        }
    }

    /**
     * Starts a fresh persistent-worker request with an isolated tag and message buffer.
     */
    public function beginRequest(): void
    {
        $this->tag = bin2hex(random_bytes(16));

        $this->captured = null;
        $this->capturedMessages = [];
        $this->captureStart = microtime(true);
        $this->exported = false;
        $this->messages = [];

        $this->requests++;
    }

    /**
     * Accumulates the flushed log messages and writes the capture once the request ends.
     *
     * A request can end with several final flushes: the Yii error handler, a PSR bridge that finalizes the request, and
     * the shutdown function of the logger each request one. A flush after the capture was written completes it when it
     * brings messages, and is ignored otherwise. With a bound PSR-7 request the finalization ends the request, so what
     * the worker logs afterwards belongs to none and nothing is kept in its memory.
     *
     * @param array<int|string, LogMessage> $messages Messages flushed by the logger.
     * @param bool $final Whether this is the final flush of the request.
     */
    #[Override]
    public function collect($messages, $final): void
    {
        if ($this->exported && ServerRequestReader::bound(Yii::$app->getRequest()) !== null) {
            return;
        }

        array_push($this->messages, ...array_values($messages));

        if ($final && (!$this->exported || $this->messages !== [])) {
            $this->export();
        }
    }

    /**
     * Captures every panel into a typed DTO, writes one JSON snapshot, and updates the JSON manifest.
     *
     * Called again for the same request, it completes the capture with the messages logged since: the panels built from
     * the log are captured again, and the others keep what they hold.
     *
     * A failing panel is isolated as a {@see PanelFailure}; root, encoding, and filesystem failures remain explicit.
     * Releases buffered messages and detaches the collectors even if the summary or the write fails.
     *
     * @throws Exception when the debug data directory cannot be created.
     */
    public function export(): void
    {
        $this->messages = [
            ...$this->capturedMessages,
            ...$this->messages,
        ];

        try {
            $snapshot = $this->write($this->module->getCollectorCoordinator());

            if (ServerRequestReader::bound(Yii::$app->getRequest()) === null) {
                $this->captured = $snapshot;
                $this->capturedMessages = $this->messages;
            }
        } finally {
            $this->exported = true;
            $this->messages = [];

            $this->module->getDispatcherAttacher()->detach();
        }
    }

    /**
     * Returns when the current request started, the origin of every time and duration the debugger reports.
     *
     * Reads `REQUEST_TIME_FLOAT` where the runtime sets it for this request: the bound PSR-7 request, or `$_SERVER`
     * when none is bound. `$_SERVER` holds the start of the process once the same application runs again without a
     * bound request; that run, and a bound request without the parameter, start when the debugger begins capturing.
     *
     * @return float Unix timestamp with microseconds.
     */
    public function getRequestStart(): float
    {
        $psr7Request = ServerRequestReader::bound(Yii::$app->getRequest());

        if ($psr7Request === null && $this->requests > 1) {
            return $this->captureStart;
        }

        $server = ServerRequestReader::serverParams($psr7Request);

        return Coerce::floatOrNull($server['REQUEST_TIME_FLOAT'] ?? null) ?? $this->captureStart;
    }

    /**
     * Reads the manifest of retained captures.
     *
     * @return array<string, RequestSummary> Manifest entries keyed by tag, newest first.
     */
    public function loadManifest(): array
    {
        return $this->store()->loadManifest();
    }

    /**
     * Returns the immutable snapshot envelope for a captured request.
     *
     * Unlike {@see loadTagToPanels()}, this method does not mutate the registered panel instances. It is intended for
     * cross-request workflows such as history comparison where two captures must be inspected at the same time.
     *
     * @param string $tag Captured request tag.
     *
     * @return DebugSnapshot|null Snapshot envelope, or `null` when the tag is unavailable.
     */
    public function loadSnapshot(string $tag): DebugSnapshot|null
    {
        return $this->store()->readSnapshot($tag);
    }

    /**
     * Hydrates all registered panels for a tag and returns its typed request summary.
     *
     * Invalid root JSON or summary data rejects the snapshot. Invalid panel payloads are isolated as visible panel
     * errors while the remaining panels continue to load.
     *
     * @param string $tag Capture to load.
     *
     * @return RequestSummary|null Summary of the capture, or `null` when it cannot be read.
     */
    public function loadTagToPanels(string $tag): RequestSummary|null
    {
        $snapshot = $this->store()->readSnapshot($tag);

        if ($snapshot === null) {
            return null;
        }

        foreach ($snapshot->panels as $id => $_payload) {
            $this->registerFallbackPanel($id);
        }

        foreach ($snapshot->failures as $id => $_failure) {
            $this->registerFallbackPanel($id);
        }

        foreach ($this->module->panels as $id => $panel) {
            $failure = $snapshot->failures[$id] ?? null;

            if (isset($snapshot->panels[$id])) {
                $panel->tag = $tag;

                try {
                    $panel->hydrate($snapshot->panels[$id]);
                } catch (Throwable $throwable) {
                    $failure = PanelFailure::fromThrowable(
                        PanelFailure::HYDRATE,
                        $throwable,
                    );
                }
            } elseif ($failure === null) {
                unset($this->module->panels[$id]);

                continue;
            }

            if ($failure !== null) {
                $panel->tag = $tag;
                $panel->setError($failure->exception);
            }
        }

        return $snapshot->summary;
    }

    /**
     * Captures the canonical manifest summary for the current request.
     *
     * A console run is summarized with the `CONSOLE` method, the command line {@see ConsoleCommand} rebuilds with
     * its sensitive values redacted, the exit code as status code, and the name of the user owning the process in
     * place of the client IP; the name is empty when the `posix` extension is not available.
     *
     * @return RequestSummary Manifest entry describing the current request.
     */
    protected function collectSummary(): RequestSummary
    {
        $time = $this->getRequestStart();

        $mailFiles = [];

        $mailCollector = $this->module->getCollectorCoordinator()->collector('mail');

        if ($mailCollector instanceof MailCollector) {
            $mailFiles = $mailCollector->getMessagesFileName();
        }

        $requestComponent = Yii::$app->get('request');

        if ($requestComponent instanceof ConsoleRequest) {
            $command = ConsoleCommand::read($requestComponent, $this->module->createCapturePolicy());

            $summary = RequestSummary::create($this->tag)
                ->withRequest($command->commandLine, Vocabulary::CONSOLE_METHOD, self::processOwner(), $time)
                ->withResponse($command->exitCode);
        } else {
            $request = Yii::$app->getRequest();

            $summary = RequestSummary::create($this->tag)
                ->withRequest(
                    $this->module->createCapturePolicy()->redactUrl($request->getAbsoluteUrl()),
                    $request->getMethod(),
                    $request->getUserIP() ?? '',
                    $time,
                    $request->getIsAjax(),
                )
                ->withResponse(ServerRequestReader::responseStatus());
        }

        return $summary
            ->withDatabase($this->getSqlTotalCount(), $this->getExcessiveDbCallersCount())
            ->withMail(count($mailFiles), array_values($mailFiles));
    }

    /**
     * Counts the call sites flagged as issuing too many statements.
     *
     * @return int Number of call sites that issued at least the configured threshold of queries; `0` when the
     * Database collector is not registered.
     */
    protected function getExcessiveDbCallersCount(): int
    {
        $collector = $this->module->getCollectorCoordinator()->collector('db');

        return $collector instanceof DbCollector ? $collector->getExcessiveCallersCount() : 0;
    }

    /**
     * Counts the statements executed during the request.
     *
     * @return int Number of queries executed during the request; `0` when the Database collector is not
     * registered.
     */
    protected function getSqlTotalCount(): int
    {
        $collector = $this->module->getCollectorCoordinator()->collector('db');

        return $collector instanceof DbCollector ? (int) (count($collector->getProfileLogs()) / 2) : 0;
    }

    /**
     * Captures every collector, and every panel without one, for the current request.
     *
     * @param CollectorCoordinator $coordinator Coordinator driving the module collectors.
     *
     * @return DebugSnapshot Capture of the request.
     */
    private function captureRequest(CollectorCoordinator $coordinator): DebugSnapshot
    {
        $collected = $coordinator->capture($this->collectSummary());

        $panels = $collected->panels;
        $failures = $collected->failures;

        foreach ($this->module->panels as $id => $panel) {
            if ($coordinator->hasCollector($id)) {
                continue;
            }

            try {
                $panelSnapshot = $panel->capture();

                if ($panelSnapshot !== null) {
                    $panels[$id] = \PHPForge\Debug\Storage\Json::payload($panelSnapshot->jsonSerialize());
                }
            } catch (Throwable $throwable) {
                $failures[$id] = PanelFailure::fromThrowable(
                    PanelFailure::CAPTURE,
                    $throwable,
                );
            }
        }

        return new DebugSnapshot(self::profiledSummary($collected->summary, $panels), $panels, $failures);
    }

    /**
     * Captures the panels built from the log again and keeps everything else a written capture holds.
     *
     * @param CollectorCoordinator $coordinator Coordinator driving the module collectors.
     * @param DebugSnapshot $captured Capture written before for the same request.
     *
     * @return DebugSnapshot Completed capture.
     */
    private function completeCapture(CollectorCoordinator $coordinator, DebugSnapshot $captured): DebugSnapshot
    {
        $collected = $coordinator->capture(
            $captured->summary->withDatabase($this->getSqlTotalCount(), $this->getExcessiveDbCallersCount()),
        );

        $panels = [
            ...$captured->panels,
            ...array_intersect_key($collected->panels, self::LOG_COLLECTORS),
        ];
        $failures = [
            ...$captured->failures,
            ...array_intersect_key($collected->failures, self::LOG_COLLECTORS),
        ];

        return new DebugSnapshot(self::profiledSummary($collected->summary, $panels), $panels, $failures);
    }

    /**
     * Returns the name of the user owning the current process.
     *
     * @return string User name, or `''` when the `posix` extension is not available or the user cannot be resolved.
     */
    private static function processOwner(): string
    {
        if (!function_exists('posix_getpwuid')) {
            return '';
        }

        $owner = posix_getpwuid(posix_getuid());

        return $owner === false ? '' : $owner['name'];
    }

    /**
     * Adds the duration and the peak memory of the Profiling payload to the summary.
     *
     * @param RequestSummary $summary Summary of the request.
     * @param array<string, mixed> $panels Captured payloads indexed by panel ID.
     *
     * @return RequestSummary Summary with both values, or unchanged when the payload lacks them.
     */
    private static function profiledSummary(RequestSummary $summary, array $panels): RequestSummary
    {
        $profiling = $panels['profiling'] ?? null;

        if (!is_array($profiling)) {
            return $summary;
        }

        $time = Coerce::floatOrNull($profiling['time'] ?? null);
        $memory = Coerce::intOrNull($profiling['memory'] ?? null);

        return $time === null || $memory === null
            ? $summary
            : $summary->withProfiling($time, $memory);
    }

    /**
     * Deletes the captured `.eml` files no retained capture refers to.
     *
     * @param array<string, RequestSummary>|null $entries Committed manifest entries, or `null` after a failed read.
     */
    private function reconcileMailFiles(array|null $entries): void
    {
        if ($entries === null) {
            return;
        }

        $mailCollector = $this->module->getCollectorCoordinator()->collector('mail');

        if (!$mailCollector instanceof MailCollector) {
            return;
        }

        $referencedFiles = [];

        foreach ($entries as $entry) {
            foreach ($entry->mailFiles as $file) {
                $referencedFiles[] = $file;
            }
        }

        $mailCollector->reconcileFiles($referencedFiles);
    }

    /**
     * Registers a raw JSON panel for a captured payload whose panel is no longer configured, so the data stays
     * readable instead of disappearing from the UI. Explicitly disabled panels stay hidden.
     *
     * @param string $id Panel id found in the capture.
     */
    private function registerFallbackPanel(string $id): void
    {
        if ($this->module->getPanelRegistry()->isDisabled($id)) {
            return;
        }

        if (isset($this->module->panels[$id])) {
            return;
        }

        if ($id === 'timeline' && $this->module->getCollectorCoordinator()->hasCollector($id) === false) {
            return;
        }

        if (
            CoreDefinitions::isAvailable($id) === false
            && $this->module->getCollectorCoordinator()->hasCollector($id) === false
        ) {
            return;
        }

        $panel = new JsonPanel();

        $panel->id = $id;
        $panel->module = $this->module;

        $this->module->panels[$id] = $panel;
    }

    /**
     * Deletes the `.eml` files referenced by a capture that is being rotated out of the manifest.
     *
     * @param RequestSummary $summary Summary of the capture being discarded.
     */
    private function removeMailFiles(RequestSummary $summary): void
    {
        $mailCollector = $this->module->getCollectorCoordinator()->collector('mail');

        if (!$mailCollector instanceof MailCollector) {
            return;
        }

        $mailCollector->removeFiles($summary->mailFiles);
    }

    /**
     * Returns the snapshot store bound to the module's data path, creating it on first use.
     *
     * @return SnapshotStore Store reading and writing this module's captures.
     */
    private function store(): SnapshotStore
    {
        return $this->store ??= SnapshotStore::forModule($this->module);
    }

    /**
     * Captures the request inside a complete collector lifecycle and commits the snapshot with its mail cleanup.
     *
     * @param CollectorCoordinator $coordinator Coordinator driving the module collectors.
     *
     * @return DebugSnapshot Written capture.
     */
    private function write(CollectorCoordinator $coordinator): DebugSnapshot
    {
        return $coordinator->run(function () use ($coordinator): DebugSnapshot {
            $snapshot = $this->captured === null
                ? $this->captureRequest($coordinator)
                : $this->completeCapture($coordinator, $this->captured);

            try {
                $result = $this->store()->writeSnapshotResult($snapshot, $this->module->historySize);
            } catch (Throwable $failure) {
                // the capture written before still refers to the files.
                if ($this->captured === null) {
                    $this->removeMailFiles($snapshot->summary);
                }

                throw $failure;
            }

            foreach ($result->removed as $removedSummary) {
                $this->removeMailFiles($removedSummary);
            }

            $this->reconcileMailFiles($result->entries);

            return $snapshot;
        });
    }
}
