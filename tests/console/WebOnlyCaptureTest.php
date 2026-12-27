<?php

declare(strict_types=1);

namespace yii\debug\tests\console;

use PHPUnit\Framework\Attributes\Group;
use yii\debug\collectors\{AssetCollector, RequestCollector, RuntimeCollector, UserCollector};
use yii\debug\{LogTarget, Module};
use yii\debug\panels\AssetPanel;
use yii\debug\tests\support\stub\Identity;
use yii\debug\tests\support\{Captured, TestCase};
use yii\web\User;

/**
 * Unit tests for the Web-only {@see RequestCollector}, {@see AssetCollector}, {@see RuntimeCollector},
 * {@see UserCollector}, and {@see AssetPanel} inside a console application.
 */
#[Group('console')]
final class WebOnlyCaptureTest extends TestCase
{
    public function testAssetCollectorCapturesNothingForAConsoleRequest(): void
    {
        $this->mockApplication();

        $collector = new AssetCollector();

        $collector->startup();

        self::assertNull(
            Captured::asset($collector),
            'Console request must yield no asset bundles.',
        );
    }

    public function testAssetPanelIsDisabledForAConsoleRequest(): void
    {
        $this->mockApplication();

        $module = new Module('debug');

        $module->logTarget = new LogTarget($module);

        $panel = new AssetPanel();

        $panel->module = $module;

        self::assertFalse(
            $panel->isEnabled(),
            'Console request must disable the panel.',
        );
        self::assertArrayNotHasKey(
            'asset',
            $module->panels,
            'Console module must not register the panel.',
        );
    }

    public function testRequestCollectorCapturesNothingForAConsoleRequest(): void
    {
        $this->mockApplication();

        $collector = new RequestCollector();

        $collector->startup();

        self::assertNull(
            Captured::request($collector),
            'Console request must yield no HTTP request.',
        );
    }

    public function testRuntimeCollectorCapturesNothingForAConsoleRequest(): void
    {
        $this->mockApplication();

        $collector = new RuntimeCollector();

        $collector->startup();

        self::assertNull(
            Captured::runtime($collector),
            'Console request must yield no runtime.',
        );
    }

    public function testUserCollectorCapturesNothingForAConsoleRequest(): void
    {
        $this->mockApplication(
            [
                'components' => [
                    'user' => [
                        'class' => User::class,
                        'identityClass' => Identity::class,
                        'enableSession' => false,
                    ],
                ],
            ],
        );

        $collector = new UserCollector();

        $collector->startup();

        self::assertNull(
            Captured::user($collector),
            'Console request must yield no identity.',
        );
    }
}
