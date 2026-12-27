<?php

declare(strict_types=1);

namespace yii\debug\widgets\shell;

use PHPForge\Debug\Panel\Runtime\RuntimeSnapshot;
use PHPForge\Debug\View\Sidebar\SidebarView;

/**
 * Typed view-model for the debugger shell (brand bar + sidebar + main wrapper).
 *
 * The `$mode` discriminator picks the panel, history, or bare layout. The controller supplies fully normalized header
 * and sidebar data so the layout only renders this object.
 */
final readonly class ShellContext
{
    /**
     * Mode that echoes raw content into `<body>` without the brand bar or sidebar.
     */
    public const string MODE_BARE = 'bare';
    /**
     * Mode of the history grid, where the sidebar navigator acts as a cursor over the captured requests.
     */
    public const string MODE_INDEX = 'index';
    /**
     * Mode of a panel view, where the sidebar highlights the active panel of the inspected request.
     */
    public const string MODE_VIEW = 'view';

    /**
     * Collects the prepared content and presentation state for a debugger page.
     */
    public function __construct(
        /**
         * Shell mode ('view' / 'index' / 'bare').
         */
        public string $mode,
        /**
         * `true` when the shell layout (brand bar + sidebar) should render; `false` for 'bare' which echoes raw content
         * into `<body>`.
         */
        public bool $useShell,
        /**
         * Document `<title>` already escaped.
         */
        public string $title,
        /**
         * Document attributes applied to `<html>`, including the language and resolved light/dark theme.
         *
         * @var array<string, string>
         */
        public array $debugThemeAttributes,
        /**
         * Resolved theme ('dark' / 'light') fed to the shell header for the toggle button.
         */
        public string $resolvedTheme,
        /**
         * Pre-rendered sun glyph for the theme-toggle button.
         */
        public string $themeIconSun,
        /**
         * Pre-rendered moon glyph for the theme-toggle button.
         */
        public string $themeIconMoon,
        /**
         * Yii framework version label shown in the brand bar.
         */
        public string $yiiVersion,
        /**
         * PHP version label shown in the brand bar.
         */
        public string $phpVersion,
        /**
         * Formatted peak memory ('X.XX MB'); `null` when no captured summary is present.
         */
        public string|null $peakMemory,
        /**
         * Configuration-chip URL on the brand bar; `null` when no manifest entry is available (chip renders disabled).
         */
        public string|null $configUrl,
        /**
         * Sidebar view-model, or `null` for bare pages.
         */
        public SidebarView|null $sidebar,
        /**
         * Runtime named in the brand bar, or `null` for bare pages.
         */
        public RuntimeSnapshot|null $runtime = null,
        /**
         * Runtime panel of the capture, opened by the runtime chip; `null` renders the chip as plain text.
         */
        public string|null $runtimeUrl = null,
        /**
         * Whether the page shows the Runtime panel, which marks the runtime chip as current.
         */
        public bool $runtimeActive = false,
        /**
         * PHP configuration page, opened by the PHP chip; `null` renders the chip as plain text.
         */
        public string|null $phpInfoUrl = null,
        /**
         * Whether the page shows the PHP configuration, which marks the PHP chip as current.
         */
        public bool $phpInfoActive = false,
        /**
         * Whether the page shows the Configuration panel, which marks the Configuration chip as current.
         */
        public bool $configActive = false,
    ) {}
}
