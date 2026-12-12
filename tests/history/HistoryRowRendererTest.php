<?php

declare(strict_types=1);

namespace yii\debug\tests\history;

use PHPForge\Debug\Storage\RequestSummary;
use PHPForge\Debug\View\History\{HistoryRow, HistoryStatusBucket, HistorySummary};
use PHPUnit\Framework\Attributes\Group;
use Yii;
use yii\debug\models\search\DebugSearch;
use yii\debug\Module;
use yii\debug\panels\DbPanel;
use yii\debug\tests\support\TestCase;
use yii\debug\widgets\history\HistoryRowRenderer;

/**
 * Unit tests for {@see HistoryRowRenderer} covering the per-column rendering helpers, the row-options builder
 * (`data-yii-debug-*` attributes for the sidebar cursor JS) and the summary header composition.
 */
#[Group('panel')]
#[Group('history')]
final class HistoryRowRendererTest extends TestCase
{
    public function testBuildRowOptionsAddsDataAttributesForCursorJs(): void
    {
        $row = self::row(
            [
                'tag' => 'abc',
                'method' => 'GET',
                'url' => '/path',
                'statusCode' => 200,
                'time' => 1_700_000_000,
                'ajax' => true,
            ],
        );

        $options = HistoryRowRenderer::buildRowOptions(
            $row,
            new DebugSearch(),
        );

        self::assertSame(
            [
                'tag' => 'abc',
                'method' => 'GET',
                'url' => '/path',
                'status' => '200',
                'ajax' => '1',
            ],
            [
                'tag' => $options['data-yii-debug-tag'] ?? null,
                'method' => $options['data-yii-debug-method'] ?? null,
                'url' => $options['data-yii-debug-url'] ?? null,
                'status' => $options['data-yii-debug-status'] ?? null,
                'ajax' => $options['data-yii-debug-ajax'] ?? null,
            ],
            'Row data-yii-debug-* attributes must mirror the typed row.',
        );
    }

    public function testBuildRowOptionsFlagsCriticalStatusCodesWithDangerHighlight(): void
    {
        $row = self::row(
            [
                'tag' => 'critical',
                'statusCode' => 500,
            ],
        );

        $searchModel = new DebugSearch();

        $options = HistoryRowRenderer::buildRowOptions(
            $row,
            $searchModel,
        );

        self::assertIsString(
            $options['class'] ?? null,
            'class entry must be a string.',
        );
        self::assertStringContainsString(
            'yii-debug-row-danger',
            $options['class'],
            'Critical status codes must surface the danger highlight class.',
        );
    }

    public function testBuildRowOptionsFlagsFailedConsoleRunsWithDangerHighlight(): void
    {
        $options = HistoryRowRenderer::buildRowOptions(
            self::consoleRow(['statusCode' => 1]),
            new DebugSearch(),
        );

        self::assertIsString(
            $options['class'] ?? null,
            'class entry must be a string.',
        );
        self::assertStringContainsString(
            'yii-debug-row-danger',
            $options['class'],
            'Non-zero exit code must surface the danger highlight.',
        );
    }

    public function testBuildRowOptionsLeavesSuccessfulConsoleRunsUnflagged(): void
    {
        $options = HistoryRowRenderer::buildRowOptions(
            self::consoleRow(['statusCode' => 0]),
            new DebugSearch(),
        );

        self::assertArrayNotHasKey(
            'class',
            $options,
            'Exit code 0 must not be highlighted.',
        );
    }

    public function testRenderAjaxCellMapsBoolToYesOrNo(): void
    {
        self::assertSame(
            'Yes',
            HistoryRowRenderer::renderAjaxCell(self::row(['ajax' => true])),
            "Boolean ajax value must map to 'Yes'.",
        );
        self::assertSame(
            'No',
            HistoryRowRenderer::renderAjaxCell(self::row(['ajax' => false])),
            "Boolean ajax value must map to 'No'.",
        );
    }

    public function testRenderCellsKeepAWebRequestSentWithTheConsoleMethodAsAWebRequest(): void
    {
        $row = self::row(
            [
                'method' => 'CONSOLE',
                'url' => 'https://example.test/?_method=CONSOLE',
                'statusCode' => 200,
            ],
        );

        self::assertSame(
            [
                '<span class="yii-debug-method yii-debug-verb-other">CONSOLE</span>',
                '<span class="yii-debug-badge yii-debug-status-2xx">200</span>',
                'No',
            ],
            [
                HistoryRowRenderer::renderMethodCell($row),
                HistoryRowRenderer::renderStatusCell($row),
                HistoryRowRenderer::renderConsoleCell($row),
            ],
            'Method, HTTP status and console mark must describe a web request.',
        );
    }

    public function testRenderConsoleCellMarksOnlyConsoleRuns(): void
    {
        self::assertSame(
            [
                '<span class="yii-debug-badge yii-debug-badge-info">Yes</span>',
                'No',
            ],
            [
                HistoryRowRenderer::renderConsoleCell(self::consoleRow()),
                HistoryRowRenderer::renderConsoleCell(self::row(['method' => 'GET'])),
            ],
            'Console run must wear the badge; web request must stay plain.',
        );
    }

    public function testRenderDurationCellFormatsMilliseconds(): void
    {
        self::assertSame(
            '125 ms',
            HistoryRowRenderer::renderDurationCell(self::row(['processingTime' => 0.125]), 0.0),
            "Seconds must format as 'X ms'.",
        );
        self::assertSame(
            '2,000 ms',
            HistoryRowRenderer::renderDurationCell(self::row(['processingTime' => 2.0]), 0.0),
            'Second-scale durations must keep the thousands separator.',
        );
    }

    public function testRenderDurationCellScalesGaugeAgainstPageMaximum(): void
    {
        $html = HistoryRowRenderer::renderDurationCell(
            self::row(['processingTime' => 0.125]),
            0.25,
        );

        self::assertSame(
            <<<HTML
            <span class="yii-debug-gauge" style='--yii-debug-gauge: 50%;'><span class="yii-debug-gauge-value">125 ms</span><span class="yii-debug-gauge-bar" aria-hidden="true"></span></span>
            HTML,
            $html,
            'Rail must sit at half the page maximum.',
        );
        self::assertStringContainsString(
            '--yii-debug-gauge: 100%;',
            HistoryRowRenderer::renderDurationCell(self::row(['processingTime' => 0.25]), 0.25),
            'The slowest row must fill its rail.',
        );
        self::assertStringContainsString(
            '--yii-debug-gauge: 0%;',
            HistoryRowRenderer::renderDurationCell(self::row(['processingTime' => 0.0]), 0.25),
            'A zero measurement must show an empty rail.',
        );
    }

    public function testRenderDurationCellShowsNotSetWhenMissing(): void
    {
        $html = HistoryRowRenderer::renderDurationCell(
            self::row([]),
            0.25,
        );

        self::assertStringContainsString(
            '(not set)',
            $html,
            'Missing duration must surface the muted placeholder.',
        );
        self::assertStringNotContainsString(
            'yii-debug-gauge',
            $html,
            'Missing duration must not draw a rail.',
        );
    }

    public function testRenderMemoryCellFormatsMb(): void
    {
        self::assertSame(
            '2.000 MB',
            HistoryRowRenderer::renderMemoryCell(self::row(['peakMemory' => 2097152]), 0),
            "Bytes must format as 'X.XXX MB'.",
        );
    }

    public function testRenderMemoryCellScalesGaugeAgainstPageMaximum(): void
    {
        $html = HistoryRowRenderer::renderMemoryCell(
            self::row(['peakMemory' => 2097152]),
            4194304,
        );

        self::assertStringContainsString(
            '--yii-debug-gauge: 50%;',
            $html,
            'Rail must sit at half the page maximum.',
        );
        self::assertStringContainsString(
            '2.000 MB',
            $html,
            'Readout must keep its formatted value.',
        );
    }

    public function testRenderMemoryCellShowsNotSetWhenMissing(): void
    {
        $html = HistoryRowRenderer::renderMemoryCell(
            self::row([]),
            4194304,
        );

        self::assertStringContainsString(
            '(not set)',
            $html,
            'Missing peak memory must surface the muted placeholder.',
        );
        self::assertStringNotContainsString(
            'yii-debug-gauge',
            $html,
            'Missing peak memory must not draw a rail.',
        );
    }

    public function testRenderMethodCellRendersVocabularyColoredText(): void
    {
        self::assertSame(
            '<span class="yii-debug-method yii-debug-verb-get">GET</span>',
            HistoryRowRenderer::renderMethodCell(self::row(['method' => 'GET'])),
            "GET must wear the 'get' verb class.",
        );
        self::assertStringContainsString(
            'yii-debug-verb-put',
            HistoryRowRenderer::renderMethodCell(self::row(['method' => 'PATCH'])),
            "PATCH must share the 'put' verb hue.",
        );
        self::assertStringContainsString(
            'yii-debug-verb-other',
            HistoryRowRenderer::renderMethodCell(self::row(['method' => 'COMMAND'])),
            "COMMAND must fall back to the 'other' verb.",
        );
    }

    public function testRenderMethodCellReturnsEmptyStringForAConsoleRun(): void
    {
        self::assertSame(
            '',
            HistoryRowRenderer::renderMethodCell(self::consoleRow()),
            'Console run holds no HTTP method.',
        );
    }

    public function testRenderMethodCellReturnsEmptyStringForUncapturedMethod(): void
    {
        self::assertSame(
            '',
            HistoryRowRenderer::renderMethodCell(self::row(['method' => ''])),
            'An uncaptured method must render nothing.',
        );
    }

    public function testRenderSqlCountCellEmitsWarningGlyphWhenAboveThreshold(): void
    {
        $row = self::row(
            [
                'tag' => 'flood',
                'sqlCount' => 500,
                'excessiveCallersCount' => 0,
            ],
        );

        $dbPanel = new DbPanel();

        $dbPanel->criticalQueryThreshold = 100;

        $html = HistoryRowRenderer::renderSqlCountCell(
            $row,
            $dbPanel,
        );

        self::assertStringContainsString(
            '⚠',
            $html,
            'Counts above the threshold must surface the warning glyph.',
        );
        self::assertStringContainsString(
            'title="Too many queries. Allowed count is 100"',
            $html,
            'Warning tooltip must name the configured threshold.',
        );
        self::assertStringContainsString(
            'panel=db&amp;tag=flood',
            $html,
            'SQL count must link to the request database panel.',
        );
    }

    public function testRenderSqlCountCellFallsBackToZeroThresholdWhenPanelDefinesNone(): void
    {
        $dbPanel = new class extends DbPanel {
            public function isQueryCountCritical(int $count): bool
            {
                return true;
            }
        };

        $html = HistoryRowRenderer::renderSqlCountCell(
            self::row(['sqlCount' => 7]),
            $dbPanel,
        );

        self::assertStringContainsString(
            'title="Too many queries. Allowed count is 0"',
            $html,
            'Missing threshold must be reported as `0`.',
        );
    }

    public function testRenderSqlCountCellPluralizesExcessiveCallersCount(): void
    {
        $row = self::row(
            [
                'tag' => 'flood',
                'sqlCount' => 10,
                'excessiveCallersCount' => 4,
            ],
        );

        $dbPanel = new DbPanel();

        $dbPanel->criticalQueryThreshold = 100;

        $html = HistoryRowRenderer::renderSqlCountCell(
            $row,
            $dbPanel,
        );

        self::assertStringContainsString(
            '4 callers are making too many calls.',
            $html,
            'Multiple excessive callers must surface the plural tooltip form.',
        );
    }

    public function testRenderSqlCountCellRendersPlainCountWhenBelowThreshold(): void
    {
        $row = self::row(
            [
                'tag' => 'low',
                'sqlCount' => 3,
                'excessiveCallersCount' => 0,
            ],
        );

        $dbPanel = new DbPanel();

        $dbPanel->criticalQueryThreshold = 100;

        $html = HistoryRowRenderer::renderSqlCountCell(
            $row,
            $dbPanel,
        );

        self::assertStringContainsString(
            '>3<',
            $html,
            'Plain SQL count must surface as the bare integer.',
        );
        self::assertStringNotContainsString(
            '⚠',
            $html,
            'Counts below the threshold must NOT carry the warning glyph.',
        );
    }

    public function testRenderSqlCountCellSingularizesSingleExcessiveCaller(): void
    {
        $row = self::row(
            [
                'tag' => 'flood',
                'sqlCount' => 10,
                'excessiveCallersCount' => 1,
            ],
        );

        $dbPanel = new DbPanel();

        $dbPanel->criticalQueryThreshold = 100;

        $html = HistoryRowRenderer::renderSqlCountCell(
            $row,
            $dbPanel,
        );

        self::assertStringContainsString(
            '1 caller is making too many calls.',
            $html,
            'A single excessive caller must surface the singular tooltip form.',
        );
    }

    public function testRenderStatusCellShowsConsoleExitCodesAsSuccessOrDanger(): void
    {
        self::assertSame(
            [
                '<span class="yii-debug-badge yii-debug-status-2xx">0</span>',
                '<span class="yii-debug-badge yii-debug-status-5xx">2</span>',
                '<span class="yii-debug-badge yii-debug-status-none">–</span>',
            ],
            [
                HistoryRowRenderer::renderStatusCell(self::consoleRow(['statusCode' => 0])),
                HistoryRowRenderer::renderStatusCell(self::consoleRow(['statusCode' => 2])),
                HistoryRowRenderer::renderStatusCell(self::row(['method' => 'GET', 'statusCode' => 0])),
            ],
            'Exit code must render as success or danger; HTTP rows keep their badges.',
        );
    }

    public function testRenderSummaryEchoesBucketPills(): void
    {
        $summary = new HistorySummary(
            totalRequests: 5,
            statusBuckets: [
                new HistoryStatusBucket(label: '2xx', count: 4, sampleCode: 200, variant: '2xx'),
                new HistoryStatusBucket(label: '4xx', count: 1, sampleCode: 404, variant: '4xx'),
            ],
        );

        $html = HistoryRowRenderer::renderSummary(
            $summary,
        );

        self::assertStringContainsString(
            'captured requests',
            $html,
            'Multiple requests must use the plural summary label.',
        );
        self::assertStringContainsString(
            'yii-debug-grid-summary-stat-2xx',
            $html,
            "'2xx' pill must carry the '2xx' status class.",
        );
        self::assertStringContainsString(
            'yii-debug-grid-summary-stat-4xx',
            $html,
            "'4xx' pill must carry the '4xx' status class."
        );
        self::assertStringContainsString(
            '2xx',
            $html,
            'Bucket labels must surface.',
        );
        self::assertStringContainsString(
            'Debug%5BstatusCode%5D=200',
            $html,
            "The '2xx' bucket must link to its sample status filter.",
        );
        self::assertStringContainsString(
            'Debug%5BstatusCode%5D=404',
            $html,
            "The '4xx' bucket must link to its sample status filter.",
        );
        self::assertStringContainsString(
            'yii-debug-grid-pagesize',
            $html,
            'History summary must include the shared page-size selector.',
        );
    }

    public function testRenderSummaryReturnsEmptyWhenNoRequestsCaptured(): void
    {
        $summary = new HistorySummary(
            totalRequests: 0,
            statusBuckets: [],
        );

        self::assertSame(
            '',
            HistoryRowRenderer::renderSummary($summary),
            'Empty manifest must skip the header entirely.',
        );
    }

    public function testRenderSummaryUsesSingularLabelForOneRequest(): void
    {
        $summary = new HistorySummary(
            totalRequests: 1,
            statusBuckets: [],
        );

        $html = HistoryRowRenderer::renderSummary(
            $summary,
        );

        self::assertStringContainsString(
            'captured request',
            $html,
            'One request must use the singular summary label.',
        );
        self::assertStringNotContainsString(
            'captured requests',
            $html,
            'One request must not use the plural summary label.',
        );
    }

    public function testRenderTagCellLinksToPanelView(): void
    {
        $html = HistoryRowRenderer::renderTagCell(
            self::row(['tag' => 'abc']),
        );

        self::assertStringContainsString(
            'yii-debug-tag-link',
            $html,
            'Tag link must carry the tag-link CSS class.',
        );
        self::assertStringContainsString(
            'abc',
            $html,
            'Tag value must surface inside the link.',
        );
        self::assertStringContainsString(
            'tag=abc',
            $html,
            'Tag cell must link to the matching request view.',
        );
    }

    public function testRenderTimeCellRendersCompactClockWithFullTooltip(): void
    {
        $row = self::row(
            [
                'time' => 1_700_000_000,
            ],
        );

        $html = HistoryRowRenderer::renderTimeCell(
            $row,
        );

        self::assertStringContainsString(
            'yii-debug-nowrap',
            $html,
            'Time cell must carry the nowrap CSS class.',
        );
        self::assertStringContainsString(
            'title="2023-11-14',
            $html,
            'Time cell must carry the full datetime tooltip.',
        );
    }

    public function testRenderTimeCellShowsNotSetForZeroTimestamp(): void
    {
        $html = HistoryRowRenderer::renderTimeCell(
            self::row(['time' => 0]),
        );

        self::assertStringContainsString(
            '(not set)',
            $html,
            'Zero timestamps must surface the muted placeholder.',
        );
    }

    public function testRenderUrlCellWrapsUrlInTitleSpan(): void
    {
        $html = HistoryRowRenderer::renderUrlCell(
            self::row(['url' => 'http://example.test/path']),
        );

        self::assertStringContainsString(
            'yii-debug-url-cell',
            $html,
            'URL cell must carry the dedicated class.',
        );
        self::assertStringContainsString(
            'http://example.test/path',
            $html,
            'URL value must render inside the cell.',
        );
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->mockWebApplication();

        $module = new Module('debug', null, ['dataPath' => '@runtime/debug']);

        $module->allowedIPs = ['*'];

        Yii::$app->setModule('debug', $module);

        $module->bootstrap(Yii::$app);
    }

    protected function tearDown(): void
    {
        $this->destroyApplication();

        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private static function consoleRow(array $overrides = []): HistoryRow
    {
        return self::row(['method' => 'CONSOLE', 'url' => 'php yii migrate/up', ...$overrides]);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private static function row(array $overrides = []): HistoryRow
    {
        return HistoryRow::fromSummary(
            RequestSummary::fromArray(
                [
                    'tag' => 'tag-1',
                    'url' => 'https://example.test/',
                    'ajax' => false,
                    'method' => 'GET',
                    'ip' => '127.0.0.1',
                    'time' => 1_700_000_000.0,
                    'statusCode' => 200,
                    'sqlCount' => 0,
                    'excessiveCallersCount' => 0,
                    'mailCount' => 0,
                    'mailFiles' => [],
                    'processingTime' => null,
                    'peakMemory' => null,
                    ...$overrides,
                ],
            ),
        );
    }
}
