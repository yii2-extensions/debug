<?php

declare(strict_types=1);

namespace yii\debug\tests\service;

use PHPForge\Debug\Panel\Config\ConfigSnapshot;
use PHPForge\Debug\Panel\Runtime\RuntimeSnapshot;
use PHPForge\Debug\Storage\{ExceptionSnapshot, RequestSummary};
use PHPForge\Debug\View\Sidebar\SidebarView;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Yii;
use yii\debug\actions\{IndexAction, PhpInfoAction, ViewAction};
use yii\debug\Module;
use yii\debug\panels\RuntimePanel;
use yii\debug\service\ShellContextFactory;
use yii\debug\tests\support\ActionTestCase;
use yii\debug\tests\support\stub\runtime\BrandedRuntime;
use yii\debug\widgets\shell\ShellContext;

use function base64_encode;
use function substr_count;

/**
 * Unit tests for {@see ShellContextFactory} choosing the runtime named in the page header and the
 * pages its chips open.
 */
#[Group('runtime')]
#[Group('service')]
final class ShellContextFactoryTest extends ActionTestCase
{
    public function testBareShellNamesNoRuntime(): void
    {
        self::assertNull(
            (new ShellContextFactory($this->bootDebugModule()))->bare('light')->runtime,
            'A bare page has no header.',
        );
    }

    public function testBareShellMarksNoChipAsCurrent(): void
    {
        $shell = (new ShellContextFactory($this->bootDebugModule()))->bare('light');

        self::assertFalse(
            $shell->runtimeActive,
            'A bare page does not show the Runtime panel.',
        );
        self::assertFalse(
            $shell->phpInfoActive,
            'A bare page does not show the PHP configuration.',
        );
        self::assertFalse(
            $shell->configActive,
            'A bare page does not show the Configuration panel.',
        );
    }

    public function testCapturedFailureKeepsThePanelReachable(): void
    {
        $module = $this->bootDebugModule();

        $this->runtimePanel($module)->setError(ExceptionSnapshot::fromThrowable(new RuntimeException('Not captured.')));

        self::assertSame(
            ['PHP CLI', '/index.php?r=debug%2Fview&tag=tag&panel=runtime', false],
            $this->runtimeChip($module, 'GET'),
            'The chip is the only way to the failure.',
        );
    }

    public function testCapturedRuntimeWinsOverTheRunningOneAndLinksItsPanel(): void
    {
        $module = $this->bootDebugModule();

        Yii::$app->set('runtime', new BrandedRuntime());

        $this->hydratePanel($this->runtimePanel($module), RuntimeSnapshot::capture(['name' => 'Captured']));

        self::assertSame(
            ['Captured', '/index.php?r=debug%2Fview&tag=tag&panel=runtime', false],
            $this->runtimeChip($module, 'GET'),
            'A stored request must name the runtime that served it.',
        );
    }

    public function testConsoleCaptureNamesPhpCli(): void
    {
        $module = $this->bootDebugModule();

        Yii::$app->set('runtime', new BrandedRuntime());

        self::assertSame(
            ['PHP CLI', null, false],
            $this->runtimeChip($module, 'CONSOLE'),
            'The Web server did not run the command.',
        );
    }

    public function testHeaderRendersTheLogoAsAnImageOnEveryPage(): void
    {
        $module = $this->bootDebugModule();

        Yii::$app->set('runtime', new BrandedRuntime());

        $logo = '<img src="data:image/svg+xml;base64,' . base64_encode(BrandedRuntime::LOGO) . '">';

        $history = $this->runDebugAction(new IndexAction('index'), $module);
        $phpInfo = $this->runDebugAction(new PhpInfoAction('php-info'), $module);

        self::assertIsString(
            $history,
            'History must render to markup.',
        );
        self::assertIsString(
            $phpInfo,
            'PHP Info must render to markup.',
        );
        self::assertStringContainsString(
            $logo,
            $history,
            'History must show the logo.',
        );
        self::assertStringContainsString(
            $logo,
            $phpInfo,
            'PHP Info must show the logo.',
        );
        self::assertStringNotContainsString(
            '<script>alert(1)',
            $history . $phpInfo,
            'The markup of the logo must never be inlined.',
        );
    }

    public function testHeaderRendersTheServerIconWithoutALogo(): void
    {
        $html = $this->runDebugAction(new IndexAction('index'), $this->bootDebugModule());

        self::assertIsString(
            $html,
            'History must render to markup.',
        );
        self::assertMatchesRegularExpression(
            '~yii-debug-brand-chip-runtime"><span[^>]+>\s*<svg.+?</svg>\s*</span><span[^>]+>PHP CLI</span></span>~s',
            $html,
            'The chip must hold the icon and the name only.',
        );
    }

    public function testOpenConfigurationPanelMarksItsChipOnly(): void
    {
        $module = $this->bootDebugModule();

        $this->writeDebugSnapshot($module, 'tag-config', ['config' => ConfigSnapshot::capture([])]);

        $html = $this->runDebugAction(
            new ViewAction('view'),
            $module,
            ['tag' => 'tag-config', 'panel' => 'config'],
        );

        self::assertIsString(
            $html,
            'The panel must render to markup.',
        );
        self::assertStringContainsString(
            '<a class="yii-debug-brand-chip is-active yii-debug-brand-chip-config"',
            $html,
            'The chip must be marked.',
        );
        self::assertSame(
            1,
            substr_count($html, 'aria-current="page"'),
            'Only the chip may be current.',
        );
    }

    public function testOpenRuntimePanelMarksTheChipAndNoMenuEntry(): void
    {
        $module = $this->bootDebugModule();

        $this->writeDebugSnapshot($module, 'tag-runtime', ['runtime' => RuntimeSnapshot::capture(['name' => 'Acme'])]);

        $html = $this->runDebugAction(
            new ViewAction('view'),
            $module,
            [
                'tag' => 'tag-runtime',
                'panel' => 'runtime',
            ],
        );

        self::assertIsString(
            $html,
            'The panel must render to markup.',
        );
        self::assertStringContainsString(
            '<a class="yii-debug-brand-chip is-active yii-debug-brand-chip-runtime"',
            $html,
            'The chip must be marked.',
        );
        self::assertSame(
            1,
            substr_count($html, 'aria-current="page"'),
            'Only the chip may be current.',
        );
        self::assertStringNotContainsString(
            'yii-debug-nav-link-label">Runtime<',
            $html,
            'The menu must not list the panel.',
        );
    }

    public function testPhpChipOpensThePhpConfigurationFromEveryPage(): void
    {
        $module = $this->bootDebugModule();

        $history = $this->runDebugAction(new IndexAction('index'), $module);
        $phpInfo = $this->runDebugAction(new PhpInfoAction('php-info'), $module);

        self::assertIsString(
            $history,
            'History must render to markup.',
        );
        self::assertIsString(
            $phpInfo,
            'PHP Info must render to markup.',
        );
        self::assertStringContainsString(
            '<a class="yii-debug-brand-chip yii-debug-brand-chip-php" href="/index.php?r=debug%2Fphp-info"',
            $history,
            'History must link the page.',
        );
        self::assertStringContainsString(
            '<a class="yii-debug-brand-chip is-active yii-debug-brand-chip-yii"',
            $history,
            'History must mark the Yii chip.',
        );
        self::assertStringContainsString(
            '<a class="yii-debug-brand-chip is-active yii-debug-brand-chip-php" href="/index.php?r=debug%2Fphp-info"',
            $phpInfo,
            'The open page must mark its chip.',
        );
    }

    public function testRequestCapturedWithoutARuntimeNamesTheRunningOne(): void
    {
        $module = $this->bootDebugModule();

        Yii::$app->set('runtime', new BrandedRuntime());

        self::assertSame(
            [
                'Branded',
                null,
                false,
            ],
            $this->runtimeChip($module, 'GET'),
            'The running server is the best guess.',
        );
    }

    /**
     * @return array{string|null, string|null, bool} Name, link, and active state for a stored capture of the method.
     */
    private function runtimeChip(Module $module, string $method): array
    {
        $summary = RequestSummary::create('tag')->withRequest('dummy', $method, '127.0.0.1', 1_700_000_000.0);

        $shell = (new ShellContextFactory($module))
            ->forSnapshot(
                ShellContext::MODE_VIEW,
                'light',
                ['tag' => $summary],
                'tag',
                $summary,
                new SidebarView(null, []),
            );

        return [
            $shell->runtime?->name(),
            $shell->runtimeUrl,
            $shell->runtimeActive,
        ];
    }

    private function runtimePanel(Module $module): RuntimePanel
    {
        $panel = $module->panels['runtime'] ?? null;

        self::assertInstanceOf(
            RuntimePanel::class,
            $panel,
            'Runtime panel must be wired.',
        );

        $panel->tag = 'tag';

        return $panel;
    }
}
