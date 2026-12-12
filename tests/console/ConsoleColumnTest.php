<?php

declare(strict_types=1);

namespace yii\debug\tests\console;

use PHPForge\Debug\Storage\RequestSummary;
use PHPForge\Debug\View\History\HistoryRow;
use PHPUnit\Framework\Attributes\Group;
use yii\debug\panels\console\ConsoleColumn;
use yii\debug\tests\support\TestCase;

use function array_map;

/**
 * Unit tests for {@see ConsoleColumn} marking the console runs of the History grid and filtering by them.
 */
#[Group('console')]
final class ConsoleColumnTest extends TestCase
{
    public function testCellMarksOnlyAConsoleRun(): void
    {
        self::assertSame(
            '<span class="yii-debug-badge yii-debug-badge-info">Yes</span>',
            ConsoleColumn::cell(self::row('console', 'CONSOLE', 'php yii migrate/up')),
            'Console run must be marked with a badge.',
        );
        self::assertSame(
            'No',
            ConsoleColumn::cell(self::row('web', 'GET')),
            'Web request must stay plain text.',
        );
    }

    public function testFilterKeepsEveryRowForAnyOtherValue(): void
    {
        $rows = self::rows();

        self::assertSame(
            [
                $rows,
                $rows,
            ],
            [
                ConsoleColumn::filter($rows, ''),
                ConsoleColumn::filter($rows, 'yes'),
            ],
            'Unknown filter value must keep every row.',
        );
    }

    public function testFilterNarrowsToConsoleRunsOrToWebRequests(): void
    {
        $rows = self::rows();

        self::assertSame(
            [
                ['console-1',
                    'console-2'],
                [
                    'web-1',
                    'web-2',
                    'web-3',
                ],
            ],
            [
                self::tags(ConsoleColumn::filter($rows, ConsoleColumn::FILTER_YES)),
                self::tags(ConsoleColumn::filter($rows, ConsoleColumn::FILTER_NO)),
            ],
            'Filter must split console runs from web requests, reindexed.',
        );
    }

    public function testMatchesNoWebRequestSentWithTheConsoleMethod(): void
    {
        self::assertSame(
            [
                false,
                false,
            ],
            [
                ConsoleColumn::matches(self::row('a', 'CONSOLE', 'https://example.test/?_method=CONSOLE')),
                ConsoleColumn::matches(self::row('b', 'CONSOLE', '/site/index')),
            ],
            'A web URL must keep the row a web request.',
        );
    }

    public function testMatchesOnlyTheConsoleMethodWithACommandLine(): void
    {
        self::assertSame(
            [
                true,
                true,
                false,
                false,
                false,
            ],
            [
                ConsoleColumn::matches(self::row('a', 'CONSOLE', 'php yii migrate/up')),
                ConsoleColumn::matches(self::row('b', 'CONSOLE', 'php yii')),
                ConsoleColumn::matches(self::row('c', 'console', 'php yii migrate/up')),
                ConsoleColumn::matches(self::row('d', 'GET', 'php yii migrate/up')),
                ConsoleColumn::matches(self::row('e', 'GET', 'https://example.test/')),
            ],
            'Only the console method stored with a command line must match.',
        );
    }

    private static function row(string $tag, string $method, string $url = 'https://example.test/'): HistoryRow
    {
        return HistoryRow::fromSummary(RequestSummary::create($tag)->withRequest($url, $method, '', 0.0));
    }

    /**
     * @return list<HistoryRow>
     */
    private static function rows(): array
    {
        return [
            self::row('web-1', 'GET'),
            self::row('console-1', 'CONSOLE', 'php yii migrate/up'),
            self::row('web-2', 'POST'),
            self::row('console-2', 'CONSOLE', 'php yii queue/run'),
            self::row('web-3', 'CONSOLE'),
        ];
    }

    /**
     * @param list<HistoryRow> $rows
     *
     * @return array<int, string>
     */
    private static function tags(array $rows): array
    {
        return array_map(static fn(HistoryRow $row): string => $row->tag, $rows);
    }
}
