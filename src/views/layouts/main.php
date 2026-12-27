<?php

declare(strict_types=1);

use UIAwesome\Html\Helper\{Attributes, Encode};
use yii\debug\Module;
use PHPForge\Debug\Helper\Icon;
use PHPForge\Debug\View\Sidebar\SidebarRenderer;
use PHPForge\Debug\View\ViewMessage;
use yii\debug\exception\Message;
use yii\debug\view\ViewMessage as AdapterMessage;
use yii\debug\widgets\shell\ShellContext;
use yii\helpers\{Html, Url};
use yii\web\View;

/**
 * @var string $content Rendered view content for the layout body.
 * @var View $this View component instance.
 */
yii\debug\DebugAsset::register($this);

$shellContext = $this->params['debugShell'] ?? null;

if (!$shellContext instanceof ShellContext) {
    throw new LogicException(Message::SHELL_CONTEXT_REQUIRED->getMessage());
}
?>
<?php $this->beginPage() ?>
<!DOCTYPE html>
<html<?= Attributes::render($shellContext->debugThemeAttributes) ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="none"/>

    <?= Html::csrfMetaTags() ?>
    <title><?= Encode::content($shellContext->title) ?></title>

    <link rel="icon" type="image/svg+xml" href="<?= \yii\debug\Module::getYiiLogo() ?>">

    <?php $this->head() ?>
</head>
<body class="yii-debug">
<?php $this->beginBody() ?>
<?= $this->renderFile(
    Module::VIEW_PATH_ALIAS . '/_shell.php',
    [
        'actionActive' => $shellContext->configActive,
        'actionIcon' => Icon::render('config'),
        'actionLabel' => ViewMessage::CONFIG->value,
        'actionTitle' => $shellContext->configUrl === null
            ? AdapterMessage::CONFIG_ACTION_EMPTY->value
            : AdapterMessage::CONFIG_ACTION_TOOLTIP->value,
        'actionUrl' => $shellContext->configUrl,
        'content' => $content,
        'debugTheme' => $shellContext->resolvedTheme,
        'historyUrl' => Url::to(Module::route('index')),
        'mode' => $shellContext->mode,
        'peakMemory' => $shellContext->peakMemory,
        'phpIcon' => Icon::render('php-alt'),
        'phpInfoActive' => $shellContext->phpInfoActive,
        'phpInfoUrl' => $shellContext->phpInfoUrl,
        'phpVersion' => $shellContext->phpVersion,
        'runtimeActive' => $shellContext->runtimeActive,
        'runtimeIcon' => Icon::render('server'),
        'runtimeLogo' => $shellContext->runtime?->logo(),
        'runtimeName' => $shellContext->runtime?->name(),
        'runtimeUrl' => $shellContext->runtimeUrl,
        'runtimeVersion' => $shellContext->runtime?->version(),
        'sidebar' => $shellContext->sidebar !== null ? SidebarRenderer::render($shellContext->sidebar) : '',
        'themeIconMoon' => $shellContext->themeIconMoon,
        'themeIconSun' => $shellContext->themeIconSun,
        'useShell' => $shellContext->useShell,
        'yiiIcon' => Icon::render('yii'),
        'yiiVersion' => $shellContext->yiiVersion,
    ],
) ?>
<?php $this->endBody() ?>
</body>
</html>
<?php $this->endPage();
