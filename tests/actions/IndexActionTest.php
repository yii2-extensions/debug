<?php

declare(strict_types=1);

namespace yii\debug\tests\actions;

use PHPForge\Debug\Panel\Config\ConfigSnapshot;
use PHPUnit\Framework\Attributes\{Group, TestWith};
use ReflectionMethod;
use Yii;
use yii\debug\actions\IndexAction;
use yii\debug\exception\Message;
use yii\debug\tests\support\ActionTestCase;
use yii\debug\widgets\shell\ShellContext;

use function array_key_first;
use function date_default_timezone_get;

/**
 * Unit tests for {@see IndexAction} covering history rendering with a cursor, captured shell metadata, the comparison
 * form for two captures, the status column with its filter, the empty History of an empty store, and the rejection of
 * non-scalar filter values.
 */
#[Group('actions')]
final class IndexActionTest extends ActionTestCase
{
    public function testActionIndexIgnoresAFilterScopeThatIsNotAList(): void
    {
        $module = $this->bootDebugModule();

        $this->writeDebugSnapshot($module, 'tag-index-scope', []);

        $_GET['Debug'] = 'plain';

        $html = $this->runDebugAction(new IndexAction('index'), $module);

        self::assertIsString(
            $html,
            'Index action must return rendered HTML.',
        );
        self::assertStringContainsString(
            'tag-index-scope',
            $html,
            'A scope that holds no filter list must leave the grid unfiltered.',
        );
    }

    public function testActionIndexLabelsTheTimeColumnWithTheZoneOfTheFormatter(): void
    {
        $module = $this->bootDebugModule();

        Yii::$app->formatter->timeZone = 'Asia/Tokyo';

        $this->writeDebugSnapshot($module, 'tag-history-zone', [], ['time' => 1700000000.0]);

        $zone = date_default_timezone_get();

        // the zone of PHP must differ from the zone of the formatter on every host.
        date_default_timezone_set('UTC');

        try {
            $html = $this->runDebugAction(new IndexAction('index'), $module);
        } finally {
            date_default_timezone_set($zone);
        }

        self::assertIsString(
            $html,
            'Index action must return rendered HTML.',
        );
        self::assertStringContainsString(
            'Time (Asia/Tokyo)',
            $html,
            'The heading must name the zone of the formatter.',
        );
        self::assertStringContainsString(
            '2023-11-15 07:13:20',
            $html,
            'The row must show the time in that zone.',
        );
    }

    public function testActionIndexMarksConsoleRunsInTheirOwnColumn(): void
    {
        $module = $this->bootDebugModule();

        $this->writeDebugSnapshot(
            $module,
            'tag-history-console',
            [],
            [
                'method' => 'CONSOLE',
                'url' => 'php yii probe/run',
                'statusCode' => 0,
            ],
        );
        $this->writeDebugSnapshot(
            $module,
            'tag-history-web',
            [],
            [
                'method' => 'GET',
                'statusCode' => 200,
            ],
        );

        $html = $this->runDebugAction(new IndexAction('index'), $module);

        self::assertIsString(
            $html,
            'Index action must return rendered HTML.',
        );
        self::assertStringContainsString(
            '<td class="yii-debug-col-num"></td>'
            . '<td class="yii-debug-col-status yii-debug-col-num">'
            . '<span class="yii-debug-badge yii-debug-status-2xx">0</span></td>'
            . '<td class="yii-debug-col-num">No</td>'
            . '<td class="yii-debug-col-num"><span class="yii-debug-badge yii-debug-badge-info">Yes</span></td>',
            $html,
            'Console row must leave Method empty and wear the Console badge.',
        );
        self::assertStringContainsString(
            '<td class="yii-debug-col-num"><span class="yii-debug-method yii-debug-verb-get">GET</span></td>'
            . '<td class="yii-debug-col-status yii-debug-col-num">'
            . '<span class="yii-debug-badge yii-debug-status-2xx">200</span></td>'
            . '<td class="yii-debug-col-num">No</td>'
            . '<td class="yii-debug-col-num">No</td>',
            $html,
            'Web row must keep its verb and read No under Console.',
        );
        self::assertStringContainsString(
            '<td class="yii-debug-col-num" style="padding-inline: 3px;">'
            . '<select name="Debug[method]" aria-label="Filter by Method">' . "\n"
            . '<option value=""></option>' . "\n"
            . '<option value="get">GET</option>' . "\n"
            . '<option value="post">POST</option>' . "\n"
            . '<option value="delete">DELETE</option>' . "\n"
            . '<option value="put">PUT</option>' . "\n"
            . '<option value="head">HEAD</option>' . "\n"
            . '</select></td>',
            $html,
            'Method filter must list HTTP verbs only.',
        );
        self::assertStringContainsString(
            '<td class="yii-debug-col-num" style="padding-inline: 3px;">'
            . '<select name="Debug[ajax]" aria-label="Filter by AJAX">' . "\n"
            . '<option value=""></option>' . "\n"
            . '<option value="0">No</option>' . "\n"
            . '<option value="1">Yes</option>' . "\n"
            . '</select></td>'
            . '<td class="yii-debug-col-num" style="padding-inline: 3px;">'
            . '<select name="Debug[console]" aria-label="Filter by Console">' . "\n"
            . '<option value=""></option>' . "\n"
            . '<option value="0">No</option>' . "\n"
            . '<option value="1">Yes</option>' . "\n"
            . '</select></td>',
            $html,
            'Console filter must follow the AJAX filter in the same style.',
        );
        self::assertStringContainsString(
            'data-key="1"',
            $html,
            'History rows must be keyed by position, newest first.',
        );
    }

    public function testActionIndexPropagatesCursorFromQueryParam(): void
    {
        $module = $this->bootDebugModule();

        $this->writeDebugSnapshot(
            $module,
            'tag-index-cursor',
            [],
        );

        $_GET['cursor'] = 'tag-index-cursor';

        $html = $this->runDebugAction(
            new IndexAction('index'),
            $module,
        );

        self::assertNotSame(
            '',
            $html,
            'Index must still render when a cursor query param is present.',
        );
    }

    public function testActionIndexRendersAnEmptyHistoryWhenNothingIsCaptured(): void
    {
        $module = $this->bootDebugModule();

        $html = $this->runDebugAction(new IndexAction('index'), $module);

        self::assertIsString(
            $html,
            'Index action must return rendered HTML.',
        );
        self::assertStringContainsString(
            'name="Debug[tag]"',
            $html,
            'An empty store must still render the History filters.',
        );
        self::assertStringContainsString(
            'No results found.',
            $html,
            'An empty store must render an empty grid.',
        );
        self::assertSame(
            200,
            Yii::$app->getResponse()->getStatusCode(),
            'An empty store is not an error.',
        );
    }

    public function testActionIndexRendersComparisonFormWhenManifestHasTwoCaptures(): void
    {
        $module = $this->bootDebugModule();

        $this->writeDebugSnapshot(
            $module,
            'tag-index-older',
            [],
        );
        $this->writeDebugSnapshot(
            $module,
            'tag-index-newest',
            [],
        );

        $html = $this->runDebugAction(
            new IndexAction('index'),
            $module,
        );

        self::assertIsString(
            $html,
            'Index action must return rendered HTML.',
        );
        self::assertStringContainsString(
            'id="yii-debug-history-compare-title"',
            $html,
            'Two captures must expose the comparison form on the history page.',
        );
    }

    public function testActionIndexRendersStatusColumnWithFilterAndBadges(): void
    {
        $module = $this->bootDebugModule();

        $this->writeDebugSnapshot(
            $module,
            'tag-history-success',
            [],
            ['statusCode' => 200],
        );
        $this->writeDebugSnapshot(
            $module,
            'tag-history-error',
            [],
            ['statusCode' => 500],
        );

        $html = $this->runDebugAction(new IndexAction('index'), $module);

        self::assertIsString(
            $html,
            'Index action must return rendered HTML.',
        );
        self::assertStringContainsString(
            '<td class="yii-debug-col-status yii-debug-col-num">'
            . '<span class="yii-debug-badge yii-debug-status-2xx">200</span></td>',
            $html,
            'A 2xx row must render the success badge.',
        );
        self::assertStringContainsString(
            '<td class="yii-debug-col-status yii-debug-col-num">'
            . '<span class="yii-debug-badge yii-debug-status-5xx">500</span></td>',
            $html,
            'A 5xx row must render the server-error badge.',
        );

        Yii::$app->getRequest()->setQueryParams(['Debug' => ['statusCode' => '500']]);

        $html = $this->runDebugAction(new IndexAction('index'), $module);

        self::assertIsString(
            $html,
            'Filtered index action must return rendered HTML.',
        );
        self::assertStringContainsString(
            '<th style="width: 86px; padding-inline: 6px; text-align: center;" scope="col">'
            . '<a href="/index.php?r=debug%2Findex&amp;Debug%5BstatusCode%5D=500&amp;sort=method" '
            . 'data-sort="method">Method</a></th>'
            . '<th class="yii-debug-col-status" style="text-align: center;" scope="col">'
            . '<a href="/index.php?r=debug%2Findex&amp;Debug%5BstatusCode%5D=500&amp;sort=statusCode" '
            . 'data-sort="statusCode">Status</a></th>'
            . '<th style="width: 60px; padding-inline: 6px; text-align: center;" scope="col">AJAX</th>'
            . '<th style="width: 66px; padding-inline: 6px; text-align: center;" scope="col">Console</th>',
            $html,
            'Centered Method, Status, AJAX, and Console headers must follow one another.',
        );
        self::assertStringContainsString(
            '<td class="yii-debug-col-status yii-debug-col-num"><input type="text" name="Debug[statusCode]" value="500" '
            . 'aria-label="Filter by Status"></td>',
            $html,
            'Status filter input must keep the submitted value.',
        );
        self::assertStringContainsString(
            'Debug%5BstatusCode%5D=200',
            $html,
            'The summary must retain the successful-response filter link.',
        );
        self::assertStringContainsString(
            'Debug%5BstatusCode%5D=500',
            $html,
            'The summary must retain the server-error filter link.',
        );
        self::assertStringContainsString(
            'data-yii-debug-tag="tag-history-error"',
            $html,
            'Status filtering must retain the matching history row.',
        );
        self::assertStringNotContainsString(
            'data-yii-debug-tag="tag-history-success"',
            $html,
            'Status filtering must exclude nonmatching history rows.',
        );
        self::assertStringContainsString(
            'yii-debug-active-filter-pill',
            $html,
            'The selected status must remain removable through the active-filter banner.',
        );
    }

    public function testActionIndexRendersWhenManifestIsPopulated(): void
    {
        $module = $this->bootDebugModule();

        $this->writeDebugSnapshot(
            $module,
            'tag-index',
            [
                'config' => ConfigSnapshot::capture(
                    [
                        'application' => ['yii' => 'captured-index-yii'],
                        'php' => ['version' => 'captured-index-php'],
                    ],
                ),
            ],
        );

        $html = $this->runDebugAction(
            new IndexAction('index'),
            $module,
        );

        self::assertNotSame(
            '',
            $html,
            'Rendered index must not be empty.',
        );

        $shell = Yii::$app->view->params['debugShell'] ?? null;

        self::assertInstanceOf(
            ShellContext::class,
            $shell,
            'Index must install the typed shell context.',
        );
        self::assertSame(
            'captured-index-php',
            $shell->phpVersion,
            'Index must load the latest entry before building its shell.',
        );
    }

    /**
     * @param class-string $class Library class exposing the stable entry point.
     * @param 'protected'|'public' $visibility Access required by consumers or subclasses.
     */
    #[TestWith([IndexAction::class, 'run', 'public'])]
    public function testExtensionEntryPointsRetainVisibility(string $class, string $method, string $visibility): void
    {
        $entry = new ReflectionMethod($class, $method);

        self::assertTrue(
            $visibility === 'public' ? $entry->isPublic() : $entry->isProtected(),
            "{$class}::{$method} must retain {$visibility} access for consuming applications.",
        );
    }

    /**
     * @param array<string, mixed> $filters Filter values submitted under the History form name.
     */
    #[TestWith([['tag' => ['x']]])]
    #[TestWith([['console' => ['1']]])]
    public function testShowsErrorPageForANonScalarFilterValue(array $filters): void
    {
        $module = $this->bootDebugModule();

        $this->writeDebugSnapshot($module, 'tag-index-filter', []);

        $_GET['Debug'] = $filters;

        $html = $this->runDebugAction(new IndexAction('index'), $module);

        $this->assertErrorPage(
            400,
            Message::HISTORY_FILTER_INVALID->getMessage((string) array_key_first($filters)),
            $html,
        );
    }
}
