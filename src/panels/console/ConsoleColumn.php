<?php

declare(strict_types=1);

namespace yii\debug\panels\console;

use PHPForge\Debug\Helper\Badge;
use PHPForge\Debug\Tone;
use PHPForge\Debug\View\History\HistoryRow;
use yii\debug\ConsoleCommand;

use function array_filter;
use function array_values;
use function str_starts_with;

/**
 * Describes the Console column of the History grid and the layout of the columns that make room for it.
 *
 * A console run is stored under the `CONSOLE` method, but the grid keeps its Method column for HTTP verbs: a console
 * row leaves that cell empty and is marked in a column of its own, with a filter narrowing the grid to console runs or
 * to web requests. The Method and AJAX columns are sized to their content, so the three columns together take the
 * width the Method and AJAX columns took before and the grid does not grow.
 *
 * A web client can send the `CONSOLE` method, directly or through a method override, so a row is a console run only
 * when its URL is also a rebuilt command line; a web request keeps its absolute URL and stays a web request.
 */
final class ConsoleColumn
{
    /**
     * Inline style of the AJAX column heading.
     */
    public const string AJAX_HEADER_STYLE = 'width: 60px; padding-inline: 6px; text-align: center;';
    /**
     * Class centering the body and filter cells of the Method, Status, AJAX, and Console columns.
     *
     * The History stylesheet reserves room for a counter column when a heading carries this class, so the headings
     * are centered with their inline style instead.
     */
    public const string CELL_CLASS = 'yii-debug-col-num';
    /**
     * Filter value selecting web requests.
     */
    public const string FILTER_NO = '0';
    /**
     * Inline style of the filter cell of the Method, AJAX, and Console columns.
     */
    public const string FILTER_STYLE = 'padding-inline: 3px;';
    /**
     * Filter value selecting console runs.
     */
    public const string FILTER_YES = '1';
    /**
     * Inline style of the Console column heading.
     */
    public const string HEADER_STYLE = 'width: 66px; padding-inline: 6px; text-align: center;';
    /**
     * Inline style of the Method column heading.
     */
    public const string METHOD_HEADER_STYLE = 'width: 86px; padding-inline: 6px; text-align: center;';
    /**
     * Inline style of the Status column heading.
     */
    public const string STATUS_HEADER_STYLE = 'text-align: center;';

    /**
     * Renders the Console cell of a row.
     *
     * @param HistoryRow $row Capture the row describes.
     *
     * @return string Badge reading `Yes` for a console run; the plain text `No` for any other capture.
     */
    public static function cell(HistoryRow $row): string
    {
        return self::matches($row)
            ? Badge::render(ConsoleMessage::YES->value, Tone::INFO)->render()
            : ConsoleMessage::NO->value;
    }

    /**
     * Narrows the rows to console runs or to web requests.
     *
     * @param list<HistoryRow> $rows Rows to filter.
     * @param string $value Submitted filter value: {@see self::FILTER_YES} keeps the console runs,
     * {@see self::FILTER_NO} keeps the other captures, and any other value keeps every row.
     *
     * @return list<HistoryRow> Rows matching the filter.
     */
    public static function filter(array $rows, string $value): array
    {
        if ($value !== self::FILTER_YES && $value !== self::FILTER_NO) {
            return $rows;
        }

        return array_values(
            array_filter(
                $rows,
                static fn(HistoryRow $row): bool => self::matches($row) === ($value === self::FILTER_YES),
            ),
        );
    }

    /**
     * Returns whether a row describes a console run.
     *
     * @param HistoryRow $row Capture the row describes.
     *
     * @return bool `true` for a capture stored under the `CONSOLE` method whose URL starts with
     * {@see ConsoleCommand::PROGRAM}; `false` otherwise.
     */
    public static function matches(HistoryRow $row): bool
    {
        return $row->method === ConsoleMessage::METHOD->value && str_starts_with($row->url, ConsoleCommand::PROGRAM);
    }
}
