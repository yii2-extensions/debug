<?php

declare(strict_types=1);

namespace yii\debug\tests\db;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\{Group, TestWith};
use ReflectionMethod;
use yii\debug\db\DebugPdoStatement;
use yii\debug\tests\support\TestCase;

/**
 * Unit tests for {@see DebugPdoStatement} covering the row-count capture hook invoked after every prepared statement
 * execution, and its recording switch.
 */
#[Group('db')]
final class DebugPdoStatementTest extends TestCase
{
    public function testExecuteAppendsRowCountAfterPreparedStatementRuns(): void
    {
        $pdo = new PDO('sqlite::memory:');

        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [DebugPdoStatement::class]);
        $pdo->exec('CREATE TABLE rowcounts (id INTEGER PRIMARY KEY, label TEXT NOT NULL)');

        $insert = $pdo->prepare('INSERT INTO rowcounts (label) VALUES (:label)');

        self::assertInstanceOf(
            DebugPdoStatement::class,
            $insert,
            'Prepared statements must use the debug wrapper.',
        );
        self::assertTrue(
            $insert->execute([':label' => 'first']),
            'Prepared INSERT must succeed against the in-memory SQLite fixture.',
        );
        self::assertTrue(
            $insert->execute([':label' => 'second']),
            'Second INSERT must also succeed.',
        );

        $rowCounts = DebugPdoStatement::$rowCounts;

        DebugPdoStatement::$rowCounts = [];

        self::assertCount(
            2,
            $rowCounts,
            'One row-count entry must be appended.',
        );
        self::assertSame(
            [1, 1],
            $rowCounts,
            'Each INSERT must record `1` rows affected.',
        );
    }

    public function testExecuteKeepsSequenceAlignmentWhenAStatementFails(): void
    {
        $pdo = new PDO('sqlite::memory:');

        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [DebugPdoStatement::class]);
        $pdo->exec('CREATE TABLE rowcounts (id INTEGER PRIMARY KEY, label TEXT NOT NULL)');

        $failing = $pdo->prepare('INSERT INTO rowcounts (label) VALUES (:label)');

        self::assertInstanceOf(
            DebugPdoStatement::class,
            $failing,
            'Prepared statements must use the debug wrapper.',
        );

        try {
            $failing->execute([':label' => null]);

            self::fail(
                'The NOT NULL constraint must reject the statement.',
            );
        } catch (PDOException) {
            // The rethrown driver failure is the trigger; the recorded slot is asserted below.
        }

        $succeeding = $pdo->prepare('INSERT INTO rowcounts (label) VALUES (:label)');

        self::assertInstanceOf(
            DebugPdoStatement::class,
            $succeeding,
            'The follow-up statement must use the debug wrapper too.',
        );
        self::assertTrue(
            $succeeding->execute([':label' => 'second']),
            'The statement after the failure must still run.',
        );

        $rowCounts = DebugPdoStatement::$rowCounts;

        DebugPdoStatement::$rowCounts = [];

        self::assertSame(
            [
                null,
                1,
            ],
            $rowCounts,
            'A failed statement must hold its slot so later counts stay aligned.',
        );
    }

    public function testExecuteRecordsNoCountForReturnedRowsTheDriverDoesNotCount(): void
    {
        $pdo = new PDO('sqlite::memory:');

        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [DebugPdoStatement::class, [false]]);

        DebugPdoStatement::$rowCounts = [];

        $pdo->exec('CREATE TABLE item (id INTEGER)');

        $insert = $pdo->prepare('INSERT INTO item VALUES (1), (2)');
        $select = $pdo->prepare('SELECT id FROM item');

        self::assertInstanceOf(
            DebugPdoStatement::class,
            $insert,
            'PDO must create the statement with its argument.',
        );
        self::assertInstanceOf(
            DebugPdoStatement::class,
            $select,
            'PDO must create the statement with its argument.',
        );

        $insert->execute();
        $select->execute();

        self::assertSame(
            [
                2,
                null,
            ],
            DebugPdoStatement::$rowCounts,
            'Only the changed rows are known.',
        );
    }

    public function testExecuteRecordsNothingWhileRecordingIsOff(): void
    {
        $pdo = new PDO('sqlite::memory:');

        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [DebugPdoStatement::class]);
        $pdo->exec('CREATE TABLE rowcounts (id INTEGER PRIMARY KEY, label TEXT NOT NULL)');

        $insert = $pdo->prepare('INSERT INTO rowcounts (label) VALUES (:label)');

        self::assertInstanceOf(
            DebugPdoStatement::class,
            $insert,
            'Prepared statements must use the debug wrapper.',
        );

        DebugPdoStatement::$recording = false;

        self::assertTrue(
            $insert->execute([':label' => 'first']),
            'Statement must still run.',
        );
        self::assertSame(
            [],
            DebugPdoStatement::$rowCounts,
            'No row count must be recorded.',
        );
        self::assertSame(
            1,
            $insert->rowCount(),
            'Row must be written.',
        );
    }

    public function testExecuteRecordsTheCountOfReturnedRowsByDefault(): void
    {
        $pdo = new PDO('sqlite::memory:');

        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [DebugPdoStatement::class]);

        DebugPdoStatement::$rowCounts = [];

        $select = $pdo->prepare('SELECT 1');

        self::assertInstanceOf(
            DebugPdoStatement::class,
            $select,
            'PDO must create the statement without an argument.',
        );

        $select->execute();

        self::assertSame(
            [0],
            DebugPdoStatement::$rowCounts,
            'The count of the driver must be kept.',
        );
    }

    /**
     * @param class-string $class Library class exposing the stable entry point.
     * @param 'protected'|'public' $visibility Access required by consumers or subclasses.
     */
    #[TestWith([DebugPdoStatement::class, '__construct', 'protected'])]
    public function testExtensionEntryPointsRetainVisibility(string $class, string $method, string $visibility): void
    {
        $entry = new ReflectionMethod($class, $method);

        self::assertTrue(
            $visibility === 'public' ? $entry->isPublic() : $entry->isProtected(),
            "{$class}::{$method} must retain {$visibility} access for consuming applications.",
        );
    }

    protected function setUp(): void
    {
        parent::setUp();

        DebugPdoStatement::$rowCounts = [];
    }
}
