<?php

declare(strict_types=1);

namespace yii\debug\service;

use PHPForge\Debug\Helper\{Format, Icon, Vocabulary};
use PHPForge\Debug\Panel\Runtime\RuntimeSnapshot;
use PHPForge\Debug\Storage\RequestSummary;
use PHPForge\Debug\View\Sidebar\SidebarView;
use Yii;
use yii\debug\actions\PhpInfoAction;
use yii\debug\collectors\RuntimeCollector;
use yii\debug\Module;
use yii\debug\panels\{ConfigPanel, RuntimePanel};
use yii\debug\widgets\shell\ShellContext;
use yii\helpers\Url;

use function array_key_first;

/**
 * Builds the page shell of the debugger actions: the bare shell installed before an action runs, and the full shell
 * with brand bar and sidebar of the history, panel, and standalone pages.
 */
class ShellContextFactory
{
    /**
     * Binds debugger page-shell creation to the debug module.
     *
     * @param Module $module Debug module read for the page title and the Configuration panel at call time.
     */
    public function __construct(protected readonly Module $module) {}

    /**
     * Returns the shell that echoes raw content without the brand bar or sidebar.
     *
     * @param string $theme Resolved light/dark theme.
     *
     * @return ShellContext Bare shell.
     */
    public function bare(string $theme): ShellContext
    {
        return new ShellContext(
            mode: ShellContext::MODE_BARE,
            useShell: false,
            title: $this->module->htmlTitle(),
            debugThemeAttributes: self::themeAttributes($theme),
            resolvedTheme: $theme,
            themeIconSun: '',
            themeIconMoon: '',
            yiiVersion: '',
            phpVersion: '',
            peakMemory: null,
            configUrl: null,
            sidebar: null,
        );
    }

    /**
     * Returns the shell of an index, view, or standalone page.
     *
     * The brand bar reads the Yii and PHP versions the Configuration panel captured, falling back to the running ones,
     * names the runtime of the same capture and links its Runtime panel, links the PHP version to the PHP
     * configuration page, and links the Configuration chip to the focused capture, or to the newest one when no capture is focused.
     *
     * @param string $mode One of the {@see ShellContext} mode constants.
     * @param string $theme Resolved light/dark theme.
     * @param array<string, RequestSummary> $manifest Manifest entries indexed by tag, newest first.
     * @param string|null $activeTag Tag focused by the page, or `null` on the index.
     * @param RequestSummary|null $summary Summary of the focused entry, or `null` on the index.
     * @param SidebarView $sidebar Prepared sidebar payload.
     *
     * @return ShellContext Shell for the requested page.
     */
    public function forSnapshot(
        string $mode,
        string $theme,
        array $manifest,
        string|null $activeTag,
        RequestSummary|null $summary,
        SidebarView $sidebar,
    ): ShellContext {
        $configPanel = $this->module->panels['config'] ?? null;

        $yiiVersion = $configPanel instanceof ConfigPanel ? $configPanel->getYiiVersion() : null;
        $phpVersion = $configPanel instanceof ConfigPanel ? $configPanel->getPhpVersion() : null;

        $runtimePanel = $this->capturedRuntimePanel();

        $configTag = $activeTag ?? array_key_first($manifest);
        $peakMemory = $summary?->peakMemory;

        return new ShellContext(
            mode: $mode,
            useShell: true,
            title: $this->module->htmlTitle(),
            debugThemeAttributes: self::themeAttributes($theme),
            resolvedTheme: $theme,
            themeIconSun: Icon::render('sun'),
            themeIconMoon: Icon::render('moon'),
            yiiVersion: $yiiVersion ?? Yii::getVersion(),
            phpVersion: $phpVersion ?? PHP_VERSION,
            peakMemory: $peakMemory !== null ? Format::bytesToMb($peakMemory) : null,
            configUrl: $configTag === null
                ? null
                : Url::to(Module::route('view', ['panel' => 'config', 'tag' => $configTag])),
            sidebar: $sidebar,
            runtime: $runtimePanel?->getRuntime() ?? self::uncapturedRuntime($manifest[$configTag ?? ''] ?? null),
            runtimeUrl: $runtimePanel?->getUrl(),
            // only the panel an action is rendering has a render context.
            runtimeActive: $runtimePanel?->getRenderContext() !== null,
            configActive: $configPanel instanceof ConfigPanel && $configPanel->getRenderContext() !== null,
            phpInfoUrl: Url::to(Module::route('php-info')),
            phpInfoActive: Yii::$app->requestedAction instanceof PhpInfoAction,
        );
    }

    /**
     * Returns the Runtime panel when the loaded capture has something to show in it: its data, or its failure.
     *
     * @return RuntimePanel|null Panel to open from the header, or `null` when it would be empty.
     */
    private function capturedRuntimePanel(): RuntimePanel|null
    {
        $panel = $this->module->panels['runtime'] ?? null;

        return $panel instanceof RuntimePanel && ($panel->getRuntime() !== null || $panel->hasError())
            ? $panel
            : null;
    }

    /**
     * Returns the `<html>` attributes carrying the document language and the resolved theme.
     *
     * @param string $theme Resolved light/dark theme.
     *
     * @return array<string, string> Document attributes.
     */
    private static function themeAttributes(string $theme): array
    {
        return ['lang' => 'en', 'data-yii-debug-theme' => $theme];
    }

    /**
     * Names the runtime of a capture that holds no runtime data.
     *
     * @param RequestSummary|null $summary Summary of the loaded capture, or `null` when none was stored.
     *
     * @return RuntimeSnapshot PHP CLI for a console command, else the runtime of this process.
     */
    private static function uncapturedRuntime(RequestSummary|null $summary): RuntimeSnapshot
    {
        return $summary?->method === Vocabulary::CONSOLE_METHOD
            ? RuntimeSnapshot::capture(['php' => ['sapi' => 'cli']])
            : RuntimeCollector::running();
    }
}
