<?php

declare(strict_types=1);

use PHPForge\Inertia\Page as CorePage;
use PHPForge\Vite\Configuration\{DevelopmentConfiguration, ProductionConfiguration};
use PHPForge\Vite\Vite as CoreVite;
use yii\inertia\{Page as AdapterPage, Vite};
use yii2\extensions\psrbridge\runtime\{RuntimeInterface, RuntimeLogoInterface};

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols
// ensure we get report on all possible php errors
error_reporting(-1);

defined('YII_ENABLE_ERROR_HANDLER') || define('YII_ENABLE_ERROR_HANDLER', false);
defined('YII_DEBUG') || define('YII_DEBUG', true);

$_SERVER['SCRIPT_NAME'] = '/' . __DIR__;
$_SERVER['SCRIPT_FILENAME'] = __FILE__;

$rootPath = dirname(__DIR__, 2);

$vendor = "{$rootPath}/vendor";

if (is_dir($vendor)) {
    $vendorRoot = $vendor; // this extension has its own vendor folder
} else {
    $vendorRoot = dirname($rootPath, 1); // this extension is part of a project vendor folder
}

require_once($vendorRoot . '/autoload.php');
require_once($vendorRoot . '/yiisoft/yii2/Yii.php');

Yii::setAlias('@yii/debug/tests', dirname(__DIR__));
Yii::setAlias('@yii/debug', "{$rootPath}/src");

// Stand-ins for the optional `php-forge/vite` package. Tests exercise the production FQCN and canonical Yii
// constructor configuration without adding Vite as a runtime dependency of the debugger.
if (class_exists(DevelopmentConfiguration::class) === false) {
    require_once __DIR__ . '/stub/vite/DevelopmentConfiguration.php';
}

if (class_exists(ProductionConfiguration::class) === false) {
    require_once __DIR__ . '/stub/vite/ProductionConfiguration.php';
}

if (class_exists(CoreVite::class) === false) {
    require_once __DIR__ . '/stub/vite/Vite.php';
}

// Stand-in for the runtime description of the optional `yii2-extensions/psr-bridge` package.
if (interface_exists(RuntimeInterface::class) === false) {
    require_once __DIR__ . '/stub/psrbridge/RuntimeInterface.php';
}

if (interface_exists(RuntimeLogoInterface::class) === false) {
    require_once __DIR__ . '/stub/psrbridge/RuntimeLogoInterface.php';
}

// Stand-ins for page and Vite classes of earlier `yii2-extensions/inertia` releases; the InertiaPanel and AssetPanel
// tests exercise those class names without depending on that line.
if (class_exists(CorePage::class) === false) {
    require_once __DIR__ . '/stub/inertia/CorePage.php';
}

if (class_exists(AdapterPage::class) === false) {
    require_once __DIR__ . '/stub/inertia/Page.php';
}

if (class_exists(Vite::class) === false) {
    require_once __DIR__ . '/stub/inertia/Vite.php';
}
