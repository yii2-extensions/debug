<?php

declare(strict_types=1);

namespace yii\debug\db;

use PDO;
use PDOException;
use PDOStatement;

/**
 * Records the row count produced by every executed prepared statement.
 *
 * The Yii profiler captures each query's SQL and timing but discards the {@see PDOStatement}, so the row count is
 * unrecoverable downstream. This subclass hooks {@see PDOStatement::execute()} to read `rowCount()` right after
 * execution and append it to a request-scoped list in execution order.
 *
 * Registered by {@see \yii\debug\collectors\DbCollector} via {@see PDO::ATTR_STATEMENT_CLASS} on the collector-bound DB
 * connection, so every prepared statement returned by the underlying PDO instance is one of these.
 */
class DebugPdoStatement extends PDOStatement
{
    /**
     * Whether executed statements append their row count to {@see self::$rowCounts}.
     *
     * {@see \yii\debug\collectors\DbCollector::uninstrument()} turns recording off for a command the debugger does not
     * capture, so statements already hooked stop recording; {@see \yii\debug\collectors\DbCollector::instrument()}
     * turns it back on.
     */
    public static bool $recording = true;
    /**
     * @var list<int|null> Row count per executed statement, appended in execution order; `null` marks a statement whose
     * execution threw or whose rows the driver does not count, so later statements keep their sequence position.
     */
    public static array $rowCounts = [];

    /**
     * Visibility is `protected` because {@see PDO::ATTR_STATEMENT_CLASS} requires it; callers must not instantiate the
     * class outside of the PDO factory.
     *
     * @param bool $countsReturnedRows Whether the driver reports how many rows a statement returns.
     */
    protected function __construct(private readonly bool $countsReturnedRows = true) {}

    /**
     * Executes the prepared statement and, while {@see self::$recording} is on, records its row count in
     * {@see self::$rowCounts}.
     *
     * A statement that throws still occupies a slot, holding `null`, because the Database panel aligns the list with
     * the trailing captured timings, and so does one whose returned rows the driver does not count: skipping the failed statement would shift every later row count onto the wrong
     * query.
     *
     * @param array<int|string, mixed>|null $params Values bound to the statement placeholders, if any.
     *
     * @throws PDOException When the driver rejects the statement in `PDO::ERRMODE_EXCEPTION` mode.
     *
     * @return bool `true` on success, `false` on failure.
     */
    public function execute(array|null $params = null): bool
    {
        if (!self::$recording) {
            return parent::execute($params);
        }

        try {
            $result = parent::execute($params);
        } catch (PDOException $exception) {
            self::$rowCounts[] = null;

            throw $exception;
        }

        self::$rowCounts[] = $this->countsReturnedRows || $this->columnCount() === 0 ? $this->rowCount() : null;

        return $result;
    }
}
