<?php

declare(strict_types=1);

namespace yii\debug\tests\console;

use PHPForge\Debug\Helper\Trace;
use PHPForge\Debug\Panel\Request\{RequestSection, RequestSectionRenderer};
use PHPForge\Debug\Storage\{DebugArray, ExceptionSnapshot, RequestSummary};
use PHPUnit\Framework\Attributes\Group;
use yii\debug\panels\console\{ConsoleRenderer, ConsoleSnapshot};
use yii\debug\tests\support\TestCase;

use function date;

/**
 * Unit tests for {@see ConsoleRenderer} covering the overview, the exception section, and the argument and option
 * sections of a captured console run.
 */
#[Group('console')]
final class ConsoleRendererTest extends TestCase
{
    public function testRenderLeavesOutTheReadoutsTheSummaryDidNotRecord(): void
    {
        $html = ConsoleRenderer::render(self::succeeded(), RequestSummary::create('tag'), self::traceLine(...));

        self::assertStringStartsWith(
            self::overview(
                'php yii probe/run alice --secret=[redacted] --force',
                '2xx',
                'Succeeded',
                'Exit 0',
                'probe/run',
                'app\commands\ProbeController::actionRun()',
                'Unavailable',
                <<<HTML
                <div class="yii-debug-request-overview-meta">
                <span class="yii-debug-request-overview-meta-item"><span class="yii-debug-request-overview-meta-label">Working directory</span><span class="yii-debug-request-overview-tag" title="/srv/app">/srv/app</span></span>
                </div>

                HTML,
            ) . '<details',
            $html,
            'Unrecorded readouts must be left out.',
        );
    }

    public function testRenderShowsTheExceptionChainAndItsSourceLocations(): void
    {
        $snapshot = new ConsoleSnapshot(
            '',
            'php yii',
            null,
            DebugArray::capture([]),
            DebugArray::capture([]),
            1,
            ExceptionSnapshot::fromArray(
                self::exception(
                    'RuntimeException',
                    'Import failed.',
                    '/app/commands/ImportController.php',
                    10,
                    [
                        self::frame('/app/vendor/Runner.php', 82),
                        self::frame(null, 7),
                        self::frame('/app/internal.php', null),
                        self::frame('/app/yii', 8),
                    ],
                    self::exception(
                        'LogicException',
                        '',
                        '/app/src/Reader.php',
                        5,
                        [],
                        self::exception('DomainException', 'Bad <row>.', '/app/src/Row.php', 3, [], null),
                    ),
                ),
            ),
            '',
        );

        $exception = <<<HTML
        <section aria-label="Exception">
        <header class="yii-debug-section-header">
        <h2 class="yii-debug-request-section-title">
        Exception
        </h2>
        </header><div class="yii-debug-callout yii-debug-callout-danger">
        <div>
        <strong>RuntimeException</strong><br><span>Import failed.</span><br><code>/app/commands/ImportController.php:10</code>
        </div>
        </div><div class="yii-debug-callout yii-debug-callout-muted">
        <div>
        <span class="yii-debug-muted">Caused by</span><br><strong>LogicException</strong><br><code>/app/src/Reader.php:5</code>
        </div>
        </div><div class="yii-debug-callout yii-debug-callout-muted">
        <div>
        <span class="yii-debug-muted">Caused by</span><br><strong>DomainException</strong><br><span>Bad &lt;row&gt;.</span><br><code>/app/src/Row.php:3</code>
        </div>
        </div><details class="yii-debug-disclosure">
        <summary class="yii-debug-disclosure-summary">
        <span class="yii-debug-disclosure-title">Stack trace</span><span class="yii-debug-disclosure-hint" aria-hidden="true"><span data-yii-debug-hint="collapsed">click to expand</span><span data-yii-debug-hint="expanded">click to collapse</span></span>
        </summary><div class="yii-debug-disclosure-body">
        <div class="yii-debug-table-wrap">
        <table class="yii-debug-table">
        <thead>
        <tr>
        <th scope="col">
        #
        </th><th scope="col">
        Location
        </th>
        </tr>
        </thead><tbody>
        <tr>
        <td class="yii-debug-cell-numeric">
        1
        </td><td class="yii-debug-cell-mono">
        /app/commands/ImportController.php:10
        </td>
        </tr><tr>
        <td class="yii-debug-cell-numeric">
        2
        </td><td class="yii-debug-cell-mono">
        /app/vendor/Runner.php:82
        </td>
        </tr><tr>
        <td class="yii-debug-cell-numeric">
        3
        </td><td class="yii-debug-cell-mono">
        /app/yii:8
        </td>
        </tr>
        </tbody>
        </table>
        </div>
        </div>
        </details>
        </section>
        HTML;

        self::assertSame(
            self::overview('php yii', '5xx', 'Failed', 'Exit 1', 'Unavailable', 'Unavailable', 'Unavailable', "\n")
            . $exception
            . self::section('Arguments', [], 'arguments')
            . self::section('Options', [], 'options'),
            ConsoleRenderer::render($snapshot, null, self::traceLine(...)),
            'Exception must follow the overview as its own section.',
        );
    }

    public function testRenderShowsTheOverviewAndTheInputSectionsOfASuccessfulRun(): void
    {
        $summary = RequestSummary::create('tag')
            ->withRequest('php yii probe/run', 'CONSOLE', 'deploy', 1700000000.5)
            ->withResponse(0)
            ->withProfiling(1.2345, 11193168);

        $time = date('H:i:s', 1700000000);

        self::assertSame(
            self::overview(
                'php yii probe/run alice --secret=[redacted] --force',
                '2xx',
                'Succeeded',
                'Exit 0',
                'probe/run',
                'app\commands\ProbeController::actionRun()',
                '1234.5 ms',
                <<<HTML
                <div class="yii-debug-request-overview-meta">
                <span class="yii-debug-request-overview-meta-item"><span class="yii-debug-request-overview-meta-label">User</span><span class="yii-debug-request-overview-tag" title="deploy">deploy</span></span><span class="yii-debug-request-overview-meta-item"><span class="yii-debug-request-overview-meta-label">Time</span><span class="yii-debug-request-overview-tag" title="{$time}">{$time}</span></span><span class="yii-debug-request-overview-meta-item"><span class="yii-debug-request-overview-meta-label">Peak memory</span><span class="yii-debug-request-overview-tag" title="10.67 MB">10.67 MB</span></span><span class="yii-debug-request-overview-meta-item"><span class="yii-debug-request-overview-meta-label">Working directory</span><span class="yii-debug-request-overview-tag" title="/srv/app">/srv/app</span></span>
                </div>

                HTML,
            )
            . self::section('Arguments', ['name' => 'alice'], 'arguments')
            . self::section('Options', ['secret' => '[redacted]', 'force' => true], 'options'),
            ConsoleRenderer::render(self::succeeded(), $summary, self::traceLine(...)),
            'Overview must be followed by the argument and option sections.',
        );
    }

    /**
     * Builds a serialized exception with the given origin, trace, and cause.
     *
     * @param list<array<string, mixed>> $trace
     * @param array<string, mixed>|null $previous
     *
     * @return array<string, mixed>
     */
    private static function exception(
        string $class,
        string $message,
        string $file,
        int $line,
        array $trace,
        array|null $previous,
    ): array {
        return [
            'class' => $class,
            'message' => $message,
            'code' => 0,
            'file' => $file,
            'line' => $line,
            'trace' => $trace,
            'toString' => "{$class}: {$message}",
            'previous' => $previous,
        ];
    }

    /**
     * Builds a serialized trace frame.
     *
     * @return array<string, mixed>
     */
    private static function frame(string|null $file, int|null $line): array
    {
        return [
            'namespace' => '',
            'short_class' => '',
            'class' => '',
            'type' => '',
            'function' => 'run',
            'file' => $file,
            'line' => $line,
            'args' => DebugArray::capture([])->jsonSerialize(),
        ];
    }

    /**
     * Builds the expected overview markup.
     */
    private static function overview(
        string $commandLine,
        string $status,
        string $outcome,
        string $exit,
        string $name,
        string $handler,
        string $duration,
        string $meta,
    ): string {
        return <<<HTML
        <section class="yii-debug-request-overview yii-debug-verb-other" aria-label="Console overview">
        <header class="yii-debug-request-overview-header">
        <div class="yii-debug-request-overview-identity">
        <div class="yii-debug-request-hero-line">
        <span class="yii-debug-request-hero-method yii-debug-verb-other">CONSOLE</span><span class="yii-debug-request-hero-url" title="{$commandLine}">{$commandLine}</span>
        </div>
        </div><div class="yii-debug-request-overview-status">
        <span class="yii-debug-request-overview-status-value yii-debug-snapshot-status yii-debug-status-{$status}" title="{$outcome}">{$exit}</span>
        </div>
        </header><dl class="yii-debug-request-overview-metrics">
        <div class="yii-debug-request-overview-metric">
        <dt>
        Name
        </dt><dd title="{$name}">
        {$name}
        </dd>
        </div><div class="yii-debug-request-overview-metric">
        <dt>
        Handler
        </dt><dd title="{$handler}">
        {$handler}
        </dd>
        </div><div class="yii-debug-request-overview-metric">
        <dt>
        Duration
        </dt><dd title="{$duration}">
        {$duration}
        </dd>
        </div>
        </dl>{$meta}</section>
        HTML;
    }

    /**
     * Renders the collapsible section the Request panel renders for a group of input values.
     *
     * @param array<int|string, mixed> $entries
     */
    private static function section(string $caption, array $entries, string $id): string
    {
        return RequestSectionRenderer::renderDisclosureSection(new RequestSection($caption, $entries, true, $id));
    }

    private static function succeeded(): ConsoleSnapshot
    {
        return new ConsoleSnapshot(
            'probe/run',
            'php yii probe/run alice --secret=[redacted] --force',
            'app\commands\ProbeController::actionRun()',
            DebugArray::capture(['name' => 'alice']),
            DebugArray::capture(['secret' => '[redacted]', 'force' => true]),
            0,
            null,
            '/srv/app',
        );
    }

    /**
     * Renders a source frame as plain `file:line` text.
     *
     * @param array<string, mixed> $frame
     */
    private static function traceLine(array $frame): string
    {
        return Trace::create()->withTemplate('{text}')->render($frame);
    }
}
