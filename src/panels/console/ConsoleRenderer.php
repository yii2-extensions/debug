<?php

declare(strict_types=1);

namespace yii\debug\panels\console;

use Closure;
use PHPForge\Debug\Helper\{Disclosure, Format, Table, Vocabulary};
use PHPForge\Debug\Panel\Request\{RequestSection, RequestSectionRenderer};
use PHPForge\Debug\Storage\{ExceptionSnapshot, RequestSummary};
use PHPForge\Debug\Theme\Css;
use PHPForge\Debug\Tone;
use UIAwesome\Html\Flow\Div;
use UIAwesome\Html\Heading\H2;
use UIAwesome\Html\List\{Dd, Dl, Dt};
use UIAwesome\Html\Phrasing\{Code, Span, Strong};
use UIAwesome\Html\Root\Header;
use UIAwesome\Html\Sectioning\Section;
use UIAwesome\Html\Table\{Td, Tr};

use function date;
use function is_int;
use function is_string;
use function sprintf;

/**
 * Renders one captured console run in the layout of the Request panel.
 *
 * The overview takes the place of the Request overview: the `CONSOLE` pill and the redacted command line where a
 * request shows its verb and URL, one status pill carrying the exit code and colored by the outcome where it shows the
 * status code, then the name, the handler, and the duration, followed by the user, the start time, the peak memory,
 * and the working directory read from the capture summary.
 *
 * An exception that ended the run follows as a section of its own: its class, message, and the location that threw
 * it, the chain of exceptions that caused it, and the source locations it passed through behind a disclosure. The
 * trace lists files and lines only, never the arguments of a call.
 *
 * The arguments and the options close the view as the collapsible sections the Request panel renders for its input:
 * open when they hold values, collapsed when they hold none, with a redacted value reading exactly as a redacted
 * request parameter does.
 */
final class ConsoleRenderer
{
    /**
     * Renders the overview, the exception when there is one, and the argument and option sections.
     *
     * @param ConsoleSnapshot $snapshot Captured console run.
     * @param RequestSummary|null $summary Manifest entry of the capture, or `null` to leave out the readouts it holds.
     * @param Closure(array<string, mixed>): string $traceLine Renders one source frame as a link line.
     *
     * @return string Rendered detail view.
     */
    public static function render(ConsoleSnapshot $snapshot, RequestSummary|null $summary, Closure $traceLine): string
    {
        return self::overview($snapshot, $summary)
            . ($snapshot->exception === null ? '' : self::exception($snapshot->exception, $traceLine))
            . RequestSectionRenderer::renderDisclosureSection(
                new RequestSection(ConsoleMessage::ARGUMENTS->value, $snapshot->arguments(), true, 'arguments'),
            )
            . RequestSectionRenderer::renderDisclosureSection(
                new RequestSection(ConsoleMessage::OPTIONS->value, $snapshot->options(), true, 'options'),
            );
    }

    /**
     * Renders the section describing the exception that ended the run.
     *
     * The exception is followed by every exception that caused it, outermost first, and by the disclosure listing the
     * source locations it passed through. The first location is the line that threw; trace frames without a file,
     * such as calls made by PHP itself, are left out.
     *
     * @param ExceptionSnapshot $exception Captured exception.
     * @param Closure(array<string, mixed>): string $traceLine Renders one source frame as a link line.
     *
     * @return string Exception section markup.
     */
    private static function exception(ExceptionSnapshot $exception, Closure $traceLine): string
    {
        $blocks = [self::thrown($exception, Tone::DANGER, $traceLine)];

        for ($cause = $exception->getPrevious(); $cause !== null; $cause = $cause->getPrevious()) {
            $blocks[] = self::thrown($cause, Tone::MUTED, $traceLine);
        }

        $frames = [['file' => $exception->getFile(), 'line' => $exception->getLine()]];

        foreach ($exception->getTrace() as $frame) {
            $file = $frame['file'] ?? null;
            $line = $frame['line'] ?? null;

            if (is_string($file) && is_int($line)) {
                $frames[] = [
                    'file' => $file,
                    'line' => $line,
                ];
            }
        }

        $rows = [];

        foreach ($frames as $index => $frame) {
            $rows[] = Tr::tag()->html(
                Td::tag()
                    ->class(Css::CELL_NUMERIC)
                    ->content((string) ($index + 1)),
                Td::tag()
                    ->class(Css::CELL_MONO)
                    ->html($traceLine($frame)),
            );
        }

        $blocks[] = Disclosure::render(
            ConsoleMessage::STACK_TRACE->value,
            Table::render([ConsoleMessage::NUMBER->value, ConsoleMessage::LOCATION->value], $rows),
        );

        return Section::tag()
            ->addAriaAttribute('label', ConsoleMessage::EXCEPTION->value)
            ->html(
                Header::tag()
                    ->class(Css::SECTION_HEADER)
                    ->html(
                        H2::tag()
                            ->class('yii-debug-request-section-title')
                            ->content(ConsoleMessage::EXCEPTION->value),
                    ),
                ...$blocks,
            )
            ->render();
    }

    /**
     * Renders one labeled item of the overview meta strip.
     *
     * @param string $label Item label.
     * @param string $value Item value.
     *
     * @return Span Meta strip item.
     */
    private static function metaItem(string $label, string $value): Span
    {
        return Span::tag()
            ->class('yii-debug-request-overview-meta-item')
            ->html(
                Span::tag()
                    ->class('yii-debug-request-overview-meta-label')
                    ->content($label),
                Span::tag()
                    ->class('yii-debug-request-overview-tag')
                    ->title($value)
                    ->content($value),
            );
    }

    /**
     * Renders one metric of the overview.
     *
     * @param string $label Metric label.
     * @param string $value Metric value, also used as the title of the value cell; `''` shows it as unavailable.
     *
     * @return Div Overview metric.
     */
    private static function metric(string $label, string $value): Div
    {
        $value = $value === '' ? ConsoleMessage::UNAVAILABLE->value : $value;

        return Div::tag()
            ->class('yii-debug-request-overview-metric')
            ->html(
                Dt::tag()->content($label),
                Dd::tag()
                    ->title($value)
                    ->content($value),
            );
    }

    /**
     * Renders the overview: the command line with its exit status, the metrics, and the capture metadata.
     *
     * The metadata strip lists only the values the capture recorded, and is left out when it recorded none.
     *
     * The status pill is the only outcome indicator: it carries the exit code, takes the success hue for `0` and the
     * danger hue otherwise, and names the outcome in its title.
     *
     * @param ConsoleSnapshot $snapshot Captured console run.
     * @param RequestSummary|null $summary Manifest entry of the capture, or `null` to leave out the readouts it holds.
     *
     * @return string Overview markup.
     */
    private static function overview(ConsoleSnapshot $snapshot, RequestSummary|null $summary): string
    {
        $failed = $snapshot->exitCode !== 0;

        $processingTime = $summary?->processingTime;
        $peakMemory = $summary?->peakMemory;
        $time = $summary->time ?? 0.0;

        $fields = [
            ConsoleMessage::USER->value => $summary->ip ?? '',
            ConsoleMessage::TIME->value => $time > 0 ? date('H:i:s', (int) $time) : '',
            ConsoleMessage::PEAK_MEMORY->value => $peakMemory === null ? '' : Format::bytesToMb($peakMemory),
            ConsoleMessage::WORKING_DIRECTORY->value => $snapshot->workingDirectory,
        ];

        $meta = [];

        foreach ($fields as $label => $value) {
            if ($value !== '') {
                $meta[] = self::metaItem($label, $value);
            }
        }

        return Section::tag()
            ->addAriaAttribute('label', ConsoleMessage::CONSOLE_OVERVIEW->value)
            ->class('yii-debug-request-overview ' . Css::verb(Vocabulary::verb(ConsoleMessage::METHOD->value)))
            ->html(
                Header::tag()
                    ->class('yii-debug-request-overview-header')
                    ->html(
                        Div::tag()
                            ->class('yii-debug-request-overview-identity')
                            ->html(
                                Div::tag()
                                    ->class('yii-debug-request-hero-line')
                                    ->html(
                                        RequestSectionRenderer::renderMethodPill(ConsoleMessage::METHOD->value),
                                        Span::tag()
                                            ->class('yii-debug-request-hero-url')
                                            ->title($snapshot->commandLine)
                                            ->content($snapshot->commandLine),
                                    ),
                            ),
                        Div::tag()
                            ->class('yii-debug-request-overview-status')
                            ->html(
                                Span::tag()
                                    ->class(
                                        'yii-debug-request-overview-status-value yii-debug-snapshot-status '
                                        . Css::status($failed ? '5xx' : '2xx'),
                                    )
                                    ->title($failed ? ConsoleMessage::FAILED->value : ConsoleMessage::SUCCEEDED->value)
                                    ->content(sprintf(ConsoleMessage::EXIT->value, $snapshot->exitCode)),
                            ),
                    ),
                Dl::tag()
                    ->class('yii-debug-request-overview-metrics')
                    ->html(
                        self::metric(ConsoleMessage::NAME->value, $snapshot->command),
                        self::metric(ConsoleMessage::HANDLER->value, $snapshot->handler ?? ''),
                        self::metric(
                            ConsoleMessage::DURATION->value,
                            $processingTime === null ? '' : sprintf('%.1f ms', $processingTime * 1000),
                        ),
                    ),
                ...($meta === [] ? [] : [Div::tag()->class('yii-debug-request-overview-meta')->html(...$meta)]),
            )
            ->render();
    }

    /**
     * Renders one exception of the chain: its class, its message, and the location that threw it.
     *
     * @param ExceptionSnapshot $exception Exception to describe.
     * @param Tone $tone Tone of the block: danger for the exception that ended the run, muted for one that caused it.
     * @param Closure(array<string, mixed>): string $traceLine Renders one source frame as a link line.
     *
     * @return Div Callout naming the exception, introduced as a cause when the tone is muted.
     */
    private static function thrown(ExceptionSnapshot $exception, Tone $tone, Closure $traceLine): Div
    {
        $lines = [];

        if ($tone === Tone::MUTED) {
            $lines[] = Span::tag()
                ->class(Css::MUTED)
                ->content(ConsoleMessage::CAUSED_BY->value);
        }

        $lines[] = Strong::tag()->content($exception->getClass());

        if ($exception->getMessage() !== '') {
            $lines[] = Span::tag()->content($exception->getMessage());
        }

        $lines[] = Code::tag()->html($traceLine(['file' => $exception->getFile(), 'line' => $exception->getLine()]));

        $content = [];

        foreach ($lines as $index => $line) {
            if ($index > 0) {
                $content[] = '<br>';
            }

            $content[] = $line;
        }

        return Div::tag()
            ->class(Css::callout($tone))
            ->html(Div::tag()->html(...$content));
    }
}
