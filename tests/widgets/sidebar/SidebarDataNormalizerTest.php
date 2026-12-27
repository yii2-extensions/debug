<?php

declare(strict_types=1);

namespace yii\debug\tests\widgets\sidebar;

use Exception;
use PHPForge\Debug\Storage\ExceptionSnapshot;
use PHPForge\Debug\View\Sidebar\SidebarNavItem;
use PHPForge\Inertia\Debug\InertiaPanel;
use PHPForge\Vite\Debug\VitePanel;
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use Xepozz\InternalMocker\MockerState;
use yii\debug\Module;
use yii\debug\panels\{ConfigPanel, MailPanel, ProviderPanel, QueuePanel, RequestPanel, RouterPanel, RuntimePanel};
use yii\debug\tests\provider\UrlPathProvider;
use yii\debug\tests\support\TestCase;
use yii\debug\widgets\sidebar\SidebarDataNormalizer;

use function array_map;

/**
 * Unit tests for {@see SidebarDataNormalizer} covering panel, manifest, and summary narrowing into the Debug Core
 * sidebar view-model, with every route resolved, through the `fromView()` and `fromIndex()` factories.
 */
#[Group('panel')]
#[Group('sidebar')]
final class SidebarDataNormalizerTest extends TestCase
{
    /**
     * Debug module whose panel registry classifies the panels a test builds, created on first use.
     */
    private Module|null $module = null;

    #[DataProviderExternal(UrlPathProvider::class, 'paths')]
    public function testCapturedUrlDisplayPreservesDiagnostics(string $url, string $expected): void
    {
        $this->mockWebApplication();

        $panel = $this->makePanel(RequestPanel::class);
        $summary = $this->requestSummary('tag-1', ['url' => $url]);

        $original = $summary->jsonSerialize();

        $view = SidebarDataNormalizer::fromView(
            ['request' => $panel],
            ['tag-1' => $summary],
            $panel,
            'tag-1',
            $summary,
        );

        self::assertNotNull(
            $view->snapshot,
            'A captured request must retain its sidebar model.',
        );
        self::assertSame(
            $expected,
            $view->snapshot->path,
            'The displayed path must remain exact.',
        );
        self::assertSame(
            $url,
            $view->snapshot->fullUrl,
            'The full diagnostic URL must remain intact.',
        );
        self::assertSame(
            $original,
            $summary->jsonSerialize(),
            'Presentation must not mutate the request summary.',
        );
    }

    public function testConsoleInvocationUrlIsShownVerbatim(): void
    {
        $this->mockWebApplication();

        $panel = $this->makePanel(RequestPanel::class);
        $summary = $this->requestSummary('tag-1', ['url' => 'php yii migrate/up']);

        $view = SidebarDataNormalizer::fromView(
            ['request' => $panel],
            ['tag-1' => $summary],
            $panel,
            'tag-1',
            $summary,
        );

        $snapshot = $view->snapshot ?? self::fail('The view must carry a snapshot.');

        self::assertSame(
            'php yii migrate/up',
            $snapshot->path,
            'A console invocation has no host portion to strip.',
        );
    }

    public function testEmptyCaptureTagDoesNotAddAHistoryCursor(): void
    {
        $panel = $this->makePanel(RequestPanel::class);
        $summary = $this->requestSummary('tag-1');

        $view = SidebarDataNormalizer::fromView(['request' => $panel], ['tag-1' => $summary], $panel, '', $summary);

        $history = $view->navItems[0] ?? self::fail('The History link must be present.');

        self::assertSame(
            '/index.php?r=debug%2Findex',
            $history->url,
            'An empty capture tag must not add an empty history cursor.',
        );
    }

    public function testFromIndexBuildsNavItemsForNewestTagWhenManifestNonEmpty(): void
    {
        $this->mockWebApplication();

        $panel = new RequestPanel();

        $panel->id = 'request';
        $panel->module = $this->debugModule();

        $view = SidebarDataNormalizer::fromIndex(
            ['request' => $panel],
            ['tag-newest' => $this->requestSummary('tag-newest')],
            '',
        );

        self::assertArrayHasKey(
            1,
            $view->navItems,
            'Panel entries must be appended after the History entry.',
        );

        $panelItem = $view->navItems[1];

        self::assertSame(
            '/index.php?r=debug%2Fview&tag=tag-newest&panel=request',
            $panelItem->url,
            'Index-mode panel link must carry its route, newest tag, and panel ID.',
        );
        self::assertStringContainsString(
            '<svg',
            $panelItem->iconSvg,
            'A panel toolbar icon must be rendered into the navigation item.',
        );
        self::assertSame(
            'Open this panel on the newest request',
            $panelItem->tooltip,
            'Index-mode panel tooltip must invite picking the newest request.',
        );
    }

    public function testFromIndexBuildsNavItemsWithIndexFallbackWhenManifestEmpty(): void
    {
        $this->mockWebApplication();

        $panel = new RequestPanel();

        $panel->id = 'request';
        $panel->module = $this->debugModule();

        $view = SidebarDataNormalizer::fromIndex(
            ['request' => $panel],
            [],
            '',
        );

        self::assertArrayHasKey(
            1,
            $view->navItems,
            'Panel nav entry must follow the History entry even with empty manifest.',
        );

        $panelItem = $view->navItems[1];

        self::assertSame(
            '/index.php?r=debug%2Findex',
            $panelItem->url,
            "Empty manifest must drop panel entries back to the 'index' route.",
        );
        self::assertSame(
            'Pick a request first',
            $panelItem->tooltip,
            "Empty manifest must use the 'pick a request' tooltip.",
        );
    }

    public function testFromIndexDropsSnapshotWhenManifestIsEmpty(): void
    {
        $this->mockWebApplication();

        $view = SidebarDataNormalizer::fromIndex(
            [],
            [],
            '',
        );

        self::assertNull(
            $view->snapshot,
            'Empty manifest must skip the snapshot card.',
        );
    }

    public function testFromIndexGroupsAPanelWithoutModuleUnderExtensions(): void
    {
        $this->mockWebApplication();

        $panel = new RequestPanel();

        $panel->id = 'request';

        $view = SidebarDataNormalizer::fromIndex(
            ['request' => $panel],
            ['tag-newest' => $this->requestSummary('tag-newest')],
        );

        self::assertSame(
            ['Request'],
            array_map(
                static fn(SidebarNavItem $item): string => $item->label,
                $view->navGroups['Extensions'] ?? [],
            ),
            'A panel no registry lists must group under Extensions.',
        );
    }

    public function testFromIndexGroupsExtensionPanelsAfterPrimaryNavigation(): void
    {
        // The Queue built-in is registered only when `yii\queue\Queue` is loadable.
        MockerState::addCondition(
            'yii\debug\service',
            'class_exists',
            ['yii\queue\Queue'],
            true,
        );

        $this->mockWebApplication();

        $request = new RequestPanel();

        $request->id = 'request';

        $request->module = $this->debugModule();

        $inertia = new ProviderPanel();
        $inertia->provider = new InertiaPanel();

        $inertia->id = 'inertia';

        $inertia->module = $this->debugModule();

        $mail = new MailPanel();

        $mail->id = 'mail';

        $mail->module = $this->debugModule();

        $queue = new QueuePanel();

        $queue->id = 'queue';

        $queue->module = $this->debugModule();

        $vite = new ProviderPanel();
        $vite->provider = new VitePanel();

        $vite->id = 'vite';

        $vite->module = $this->debugModule();

        $view = SidebarDataNormalizer::fromIndex(
            [
                'request' => $request,
                'mail' => $mail,
                'queue' => $queue,
                'inertia' => $inertia,
                'vite' => $vite,
            ],
            ['tag-newest' => $this->requestSummary('tag-newest')],
        );

        self::assertSame(
            ['History', 'Request', 'Mail', 'Queue'],
            array_map(static fn(SidebarNavItem $item): string => $item->label, $view->navItems),
            'Built-in Yii diagnostics, Mail and Queue included, must stay in the main navigation.',
        );
        self::assertArrayHasKey(
            'Extensions',
            $view->navGroups,
            'Optional integrations need a labeled group.',
        );
        self::assertSame(
            ['Inertia', 'Vite'],
            array_map(
                static fn(SidebarNavItem $item): string => $item->label,
                $view->navGroups['Extensions'],
            ),
            'Order: exactly the one the module resolved.',
        );
        self::assertSame(
            [
                '/index.php?r=debug%2Fview&tag=tag-newest&panel=inertia',
                '/index.php?r=debug%2Fview&tag=tag-newest&panel=vite',
            ],
            array_map(
                static fn(SidebarNavItem $item): string => $item->url,
                $view->navGroups['Extensions'],
            ),
            'Grouped entries must resolve their URL too.',
        );
    }

    public function testFromIndexHighlightsHistoryNavEntry(): void
    {
        $this->mockWebApplication();

        $view = SidebarDataNormalizer::fromIndex(
            [],
            ['tag-1' => $this->requestSummary()],
            '',
        );

        self::assertNotSame(
            [],
            $view->navItems,
            'History entry must always be present.',
        );
        self::assertSame(
            'History',
            $view->navItems[0]->label,
            'History entry must come first.',
        );
        self::assertTrue(
            $view->navItems[0]->isActive,
            'History nav must be active in index mode.',
        );
    }

    public function testFromIndexMarksSnapshotAsCursor(): void
    {
        $this->mockWebApplication();

        $view = SidebarDataNormalizer::fromIndex(
            [],
            ['tag-1' => $this->requestSummary()],
            'init-tag',
        );

        self::assertNotNull(
            $view->snapshot,
            'Snapshot must surface when manifest has entries.',
        );
        self::assertTrue(
            $view->snapshot->navigation->isCursor,
            'Index mode must mark the snapshot as cursor.',
        );
        self::assertSame(
            'init-tag',
            $view->snapshot->navigation->cursorInitTag,
            "'cursorInit' must surface on the DTO.",
        );
        self::assertSame(
            'Newest request',
            $view->snapshot->title,
            "Index mode must use the 'Newest request' heading.",
        );
        self::assertSame(
            'Newest captured request',
            $view->snapshot->ariaLabel,
            'Index mode must expose the expanded snapshot aria-label.',
        );
        self::assertSame(
            '/index.php?r=debug%2Fview&tag=tag-1',
            $view->snapshot->navigation->newestUrl,
            'A navigator without panels must omit the panel parameter.',
        );
        self::assertSame(
            '/index.php?r=debug%2Fview&tag=tag-1',
            $view->snapshot->navigation->oldestUrl,
            'The single snapshot must be both the newest and oldest destination.',
        );
        self::assertSame(
            '',
            $view->snapshot->navigation->newerUrl,
            'The newest snapshot must not expose a newer destination.',
        );
        self::assertSame(
            '',
            $view->snapshot->navigation->olderUrl,
            'The oldest snapshot must not expose an older destination.',
        );
        self::assertTrue(
            $view->snapshot->navigation->isNewest,
            'A single snapshot must be marked as newest.',
        );
        self::assertTrue(
            $view->snapshot->navigation->isOldest,
            'A single snapshot must be marked as oldest.',
        );
    }

    public function testFromIndexSurfacesNewestTagAsSnapshot(): void
    {
        $this->mockWebApplication();

        $manifest = [
            'tag-newest' => $this->requestSummary('tag-newest', ['url' => 'http://example.test/']),
            'tag-older' => $this->requestSummary(
                'tag-older',
                ['method' => 'POST', 'statusCode' => 201, 'url' => 'http://example.test/x'],
            ),
        ];

        $view = SidebarDataNormalizer::fromIndex(
            [],
            $manifest,
            '',
        );

        self::assertNotNull(
            $view->snapshot,
            'Snapshot must surface.',
        );
        self::assertSame(
            'GET',
            $view->snapshot->method,
            'Snapshot must reflect the newest manifest entry.',
        );
        self::assertSame(
            200,
            $view->snapshot->statusCode,
            'Status must come from the newest entry.',
        );
    }

    public function testFromViewBuildsHistoryUrlWithCursorParam(): void
    {
        $this->mockWebApplication();

        $panel = new RequestPanel();

        $panel->id = 'request';
        $panel->module = $this->debugModule();

        $inactivePanel = new RequestPanel();

        $inactivePanel->id = 'log';
        $inactivePanel->module = $this->debugModule();

        $view = SidebarDataNormalizer::fromView(
            ['request' => $panel, 'log' => $inactivePanel],
            ['tag-1' => $this->requestSummary()],
            $panel,
            'tag-1',
            $this->requestSummary(),
        );

        self::assertArrayHasKey(
            0,
            $view->navItems,
            'History must include at least one navigation item.',
        );
        self::assertSame(
            '/index.php?r=debug%2Findex&cursor=tag-1',
            $view->navItems[0]->url,
            "History entry must carry the active tag as the 'cursor' query parameter.",
        );

        $panelItem = $view->navItems[1] ?? self::fail('Request panel navigation item must surface.');

        self::assertSame(
            '/index.php?r=debug%2Fview&tag=tag-1&panel=request',
            $panelItem->url,
            'View-mode panel link must preserve the active capture and panel.',
        );
        self::assertSame(
            'Request',
            $panelItem->tooltip,
            'View-mode panel tooltip must use the panel name.',
        );
        self::assertTrue(
            $panelItem->isActive,
            'View mode must mark the selected panel as active.',
        );

        $inactiveItem = $view->navItems[2] ?? self::fail('Inactive panel navigation item must surface.');

        self::assertFalse(
            $inactiveItem->isActive,
            'View mode must not mark other panels as active.',
        );
    }

    public function testFromViewKeepsEnabledProviderPanelsForAnIdleCapture(): void
    {
        $this->mockWebApplication();

        $active = new RequestPanel();

        $active->id = 'request';
        $active->module = $this->debugModule();

        $inertia = new ProviderPanel();
        $inertia->provider = new InertiaPanel();

        $inertia->id = 'inertia';
        $inertia->module = $this->debugModule();

        $inertia->hydrate(
            [
                'location' => null,
                'page' => null,
                'requestHeaders' => [],
                'sharedKeys' => [],
                'statusCode' => 200,
            ],
        );

        $view = SidebarDataNormalizer::fromView(
            ['inertia' => $inertia, 'request' => $active],
            ['tag-1' => $this->requestSummary()],
            $active,
            'tag-1',
            $this->requestSummary(),
        );

        $labels = array_map(static fn(SidebarNavItem $item): string => $item->label, $view->navItems);

        self::assertContains(
            'Request',
            $labels,
            'Panels with content must stay listed.',
        );
        self::assertNotContains(
            'Inertia',
            $labels,
            'Provider panels belong to the extension group, not the primary nav.',
        );

        $groupLabels = array_map(
            static fn(SidebarNavItem $item): string => $item->label,
            $view->navGroups['Extensions'] ?? [],
        );

        self::assertContains(
            'Inertia',
            $groupLabels,
            'Idle capture must keep the entry in the extension group.',
        );
    }

    public function testFromViewKeepsListingPanelsAfterSkippingAnIdleOne(): void
    {
        $this->mockWebApplication();

        $active = new RequestPanel();

        $active->id = 'request';

        $active->module = $this->debugModule();

        $idle = new ProviderPanel();
        $idle->provider = new InertiaPanel();

        $idle->id = 'inertia';

        $idle->module = $this->debugModule();

        $view = SidebarDataNormalizer::fromView(
            ['inertia' => $idle, 'request' => $active],
            ['tag-1' => $this->requestSummary()],
            $active,
            'tag-1',
            $this->requestSummary(),
        );

        self::assertSame(
            ['History', 'Request'],
            array_map(static fn(SidebarNavItem $item): string => $item->label, $view->navItems),
            'Idle panel must not stop the nav build.',
        );
        self::assertSame(
            [],
            $view->navGroups,
            'Idle extension must not be grouped.',
        );
    }

    public function testFromViewLeavesTimeEmptyForNonPositiveOrNonNumericTimestamp(): void
    {
        $this->mockWebApplication();

        $panel = new RequestPanel();

        $panel->id = 'request';

        $panel->module = $this->debugModule();

        $view = SidebarDataNormalizer::fromView(
            ['request' => $panel],
            ['tag-1' => $this->requestSummary('tag-1', ['time' => 0.0])],
            $panel,
            'tag-1',
            $this->requestSummary('tag-1', ['time' => 0.0]),
        );

        self::assertNotNull(
            $view->snapshot,
            'Snapshot must surface.',
        );
        self::assertSame(
            '',
            $view->snapshot->time,
            'Non-numeric time must collapse to the empty string.',
        );
    }

    public function testFromViewMapsStatusCodeToSuccessVariant(): void
    {
        $this->mockWebApplication();

        $panel = new RequestPanel();

        $panel->id = 'request';

        $panel->module = $this->debugModule();

        $view = SidebarDataNormalizer::fromView(
            ['request' => $panel],
            ['tag-1' => $this->requestSummary()],
            $panel,
            'tag-1',
            $this->requestSummary('tag-1', ['url' => 'http://example.test/']),
        );

        self::assertNotNull(
            $view->snapshot,
            'Snapshot must surface.',
        );
        self::assertSame(
            '2xx',
            $view->snapshot->statusVariant,
            "Status '200' must map to the '2xx' status class.",
        );
    }

    public function testFromViewMarksSnapshotAsNonCursor(): void
    {
        $this->mockWebApplication();

        $panel = new RequestPanel();

        $panel->id = 'request';

        $panel->module = $this->debugModule();

        $view = SidebarDataNormalizer::fromView(
            ['request' => $panel],
            ['tag-1' => $this->requestSummary()],
            $panel,
            'tag-1',
            $this->requestSummary(),
        );

        self::assertNotNull(
            $view->snapshot,
            'Snapshot must surface.',
        );
        self::assertFalse(
            $view->snapshot->navigation->isCursor,
            'View mode must NOT mark the snapshot as cursor.',
        );
        self::assertSame(
            'Current request',
            $view->snapshot->title,
            "View mode must use the 'Current request' heading.",
        );
        self::assertSame(
            'Current request',
            $view->snapshot->ariaLabel,
            "View mode must use the 'Current request' aria-label.",
        );
    }

    public function testFromViewOmitsTagFromBoundaryUrlsWhenManifestIsEmpty(): void
    {
        $this->mockWebApplication();

        $panel = new RequestPanel();

        $panel->id = 'request';

        $panel->module = $this->debugModule();

        $view = SidebarDataNormalizer::fromView(
            ['request' => $panel],
            [],
            $panel,
            'tag-1',
            $this->requestSummary(),
        );

        $snapshot = $view->snapshot ?? self::fail('View mode must carry the supplied snapshot.');

        self::assertSame(
            '/index.php?r=debug%2Fview&panel=request',
            $snapshot->navigation->newestUrl,
            'An empty manifest must omit the missing newest tag.',
        );
        self::assertSame(
            '/index.php?r=debug%2Fview&panel=request',
            $snapshot->navigation->oldestUrl,
            'An empty manifest must omit the missing oldest tag.',
        );
    }

    public function testFromViewPopulatesPrevAndNextNavigatorsWhenSnapshotIsMiddleOfManifest(): void
    {
        $this->mockWebApplication();

        $panel = new RequestPanel();

        $panel->id = 'request';
        $panel->module = $this->debugModule();

        $manifest = [
            'tag-newest' => $this->requestSummary('tag-newest'),
            'tag-middle' => $this->requestSummary('tag-middle'),
            'tag-oldest' => $this->requestSummary('tag-oldest'),
        ];

        $view = SidebarDataNormalizer::fromView(
            ['request' => $panel],
            $manifest,
            $panel,
            'tag-middle',
            $this->requestSummary('tag-middle'),
        );

        self::assertNotNull(
            $view->snapshot,
            'Snapshot must surface.',
        );
        self::assertTrue(
            $view->snapshot->navigation->hasNewer,
            'Middle-tag snapshot must expose a newer navigator.',
        );
        self::assertTrue(
            $view->snapshot->navigation->hasOlder,
            'Middle-tag snapshot must expose a older navigator.',
        );
        self::assertSame(
            '/index.php?r=debug%2Fview&tag=tag-newest&panel=request',
            $view->snapshot->navigation->newerUrl,
            'Middle-tag snapshot must link to the immediately newer capture.',
        );
        self::assertSame(
            '/index.php?r=debug%2Fview&tag=tag-oldest&panel=request',
            $view->snapshot->navigation->olderUrl,
            'Middle-tag snapshot must link to the immediately older capture.',
        );
        self::assertFalse(
            $view->snapshot->navigation->isNewest,
            'Middle-tag snapshot must not be marked as newest.',
        );
        self::assertFalse(
            $view->snapshot->navigation->isOldest,
            'Middle-tag snapshot must not be marked as oldest.',
        );
    }

    public function testFromViewRendersTimeChipWhenTimestampIsPositive(): void
    {
        $this->mockWebApplication();

        $panel = new RequestPanel();

        $panel->id = 'request';

        $panel->module = $this->debugModule();

        $view = SidebarDataNormalizer::fromView(
            ['request' => $panel],
            ['tag-1' => $this->requestSummary()],
            $panel,
            'tag-1',
            $this->requestSummary('tag-1', ['time' => 1_700_000_000.0]),
        );

        self::assertNotNull(
            $view->snapshot,
            'Snapshot must surface.',
        );
        self::assertNotSame(
            '',
            $view->snapshot->time,
            'Positive numeric time must render as a formatted clock string.',
        );
    }

    public function testFromViewRetainsPanelsWithCaptureErrorsWithoutContent(): void
    {
        $this->mockWebApplication();

        $active = new RequestPanel();

        $active->id = 'request';

        $active->module = $this->debugModule();

        $inertia = new ProviderPanel();
        $inertia->provider = new InertiaPanel();

        $inertia->id = 'inertia';

        $inertia->module = $this->debugModule();

        $inertia->setError(ExceptionSnapshot::fromThrowable(new Exception('capture failed')));

        $view = SidebarDataNormalizer::fromView(
            ['inertia' => $inertia, 'request' => $active],
            ['tag-1' => $this->requestSummary()],
            $active,
            'tag-1',
            $this->requestSummary(),
        );

        $extensionItems = $view->navGroups['Extensions'] ?? [];

        $labels = array_map(static fn(SidebarNavItem $item): string => $item->label, $extensionItems);

        self::assertContains(
            'Inertia',
            $labels,
            'A panel capture error must remain discoverable in the request sidebar.',
        );
    }

    public function testFromViewReturnsFullUrlWhenParseUrlFails(): void
    {
        $this->mockWebApplication();

        $panel = new RequestPanel();

        $panel->id = 'request';

        $panel->module = $this->debugModule();

        $view = SidebarDataNormalizer::fromView(
            ['request' => $panel],
            ['tag-1' => $this->requestSummary('tag-1', ['url' => 'http://:80/'])],
            $panel,
            'tag-1',
            $this->requestSummary('tag-1', ['url' => 'http://:80/']),
        );

        self::assertNotNull(
            $view->snapshot,
            'Snapshot must surface.',
        );
        self::assertSame(
            'http://:80/',
            $view->snapshot->path,
            'Unparseable URL must pass through verbatim.',
        );
    }

    public function testFromViewSkipsPanelsThatTheHeaderOpens(): void
    {
        $this->mockWebApplication();

        $request = new RequestPanel();

        $request->id = 'request';

        $request->module = $this->debugModule();

        $config = new ConfigPanel();

        $config->id = 'config';

        $config->module = $this->debugModule();

        $runtime = new RuntimePanel();

        $runtime->id = 'runtime';

        $runtime->module = $this->debugModule();

        $view = SidebarDataNormalizer::fromView(
            ['config' => $config, 'runtime' => $runtime, 'request' => $request],
            ['tag-1' => $this->requestSummary()],
            $request,
            'tag-1',
            $this->requestSummary(),
        );

        $ids = [];

        foreach ($view->navItems as $item) {
            $ids[] = $item->label;
        }

        self::assertSame(
            ['History', 'Request'],
            $ids,
            'Only the panels without a header chip may be listed.',
        );
    }

    public function testInvisiblePanelsAreSkippedFromIndexAndViewNavigation(): void
    {
        $this->mockWebApplication();

        $request = new RequestPanel();

        $request->id = 'request';

        $request->module = $this->debugModule();

        $router = new RouterPanel();

        $router->id = 'router';

        $router->module = $this->debugModule();

        $router->standalone = false;

        $summary = $this->requestSummary('tag-1');

        $panels = ['request' => $request, 'router' => $router];
        $manifest = ['tag-1' => $summary];

        $index = SidebarDataNormalizer::fromIndex($panels, $manifest);
        $view = SidebarDataNormalizer::fromView($panels, $manifest, $request, 'tag-1', $summary);

        foreach ([$index, $view] as $sidebar) {
            $labels = array_map(static fn(SidebarNavItem $item): string => $item->label, $sidebar->navItems);

            self::assertContains(
                'Request',
                $labels,
                'Visible panels must remain in sidebar navigation.',
            );
            self::assertNotContains(
                'Router',
                $labels,
                'Invisible panels must be omitted from sidebar navigation.',
            );
        }
    }

    public function testSnapshotNavigationPrefersTheActivePanelThenRequestThenTheFirstPanel(): void
    {
        $this->mockWebApplication();

        $module = $this->debugModule();

        $log = $module->panels['log'] ?? self::fail(
            'The Logs panel must be registered.',
        );
        $request = $module->panels['request'] ?? self::fail(
            'The Request panel must be registered.',
        );

        $panels = [
            'log' => $log,
            'request' => $request,
        ];

        $newest = $this->requestSummary('tag-newest');

        $manifest = [
            'tag-newest' => $newest,
            'tag-older' => $this->requestSummary('tag-older'),
        ];

        $index = SidebarDataNormalizer::fromIndex($panels, $manifest);
        $view = SidebarDataNormalizer::fromView($panels, $manifest, $log, 'tag-newest', $newest);
        $fallback = SidebarDataNormalizer::fromIndex(['log' => $log], $manifest);

        self::assertSame(
            '/index.php?r=debug%2Fview&tag=tag-older&panel=request',
            $index->snapshot?->navigation->olderUrl,
            'History must open Request even when Logs is registered first.',
        );
        self::assertSame(
            '/index.php?r=debug%2Fview&tag=tag-older&panel=log',
            $view->snapshot?->navigation->olderUrl,
            'Navigating from Logs must keep the active panel open.',
        );
        self::assertSame(
            '/index.php?r=debug%2Fview&tag=tag-older&panel=log',
            $fallback->snapshot?->navigation->olderUrl,
            'History must use the first panel when Request is absent.',
        );
    }

    public function testStatusVariantMappingForKnownBuckets(): void
    {
        $this->mockWebApplication();

        $panel = new RequestPanel();

        $panel->id = 'request';

        $panel->module = $this->debugModule();

        $codes = [
            100 => 'none',
            200 => '2xx',
            304 => '3xx',
            404 => '4xx',
            500 => '5xx',
        ];

        foreach ($codes as $code => $expected) {
            $view = SidebarDataNormalizer::fromView(
                ['request' => $panel],
                ['tag-1' => $this->requestSummary('tag-1', ['statusCode' => $code])],
                $panel,
                'tag-1',
                $this->requestSummary('tag-1', ['statusCode' => $code]),
            );

            self::assertNotNull(
                $view->snapshot,
                "Snapshot must surface for status code {$code}.",
            );
            self::assertSame(
                $expected,
                $view->snapshot->statusVariant,
                "Status {$code} must map to {$expected} variant.",
            );
        }
    }

    public function testUrlPathStripsSchemeAndHost(): void
    {
        $this->mockWebApplication();

        $panel = new RequestPanel();

        $panel->id = 'request';

        $panel->module = $this->debugModule();

        $view = SidebarDataNormalizer::fromView(
            ['request' => $panel],
            [
                'tag-1' => $this->requestSummary(
                    'tag-1',
                    ['url' => 'http://example.test:8080/foo?bar=1#baz'],
                ),
            ],
            $panel,
            'tag-1',
            $this->requestSummary('tag-1', ['url' => 'http://example.test:8080/foo?bar=1#baz']),
        );

        self::assertNotNull(
            $view->snapshot,
            'Snapshot must surface.',
        );
        self::assertSame(
            '/foo?bar=1#baz',
            $view->snapshot->path,
            "Snapshot path must drop 'scheme/host/port'.",
        );
    }

    /**
     * Returns the debug module the test panels belong to, so its registry tells built-ins from extensions.
     */
    private function debugModule(): Module
    {
        return $this->module ??= new Module('debug');
    }
}
