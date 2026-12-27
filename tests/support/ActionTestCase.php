<?php

declare(strict_types=1);

namespace yii\debug\tests\support;

use UIAwesome\Html\Helper\Encode;
use Yii;
use yii\db\Connection;
use yii\debug\actions\Action as DebugAction;
use yii\debug\Module;
use yii\web\AssetManager;

use function mkdir;
use function unlink;

/**
 * Shared application fixtures and lifecycle dispatch for standalone debugger action tests.
 */
abstract class ActionTestCase extends TestCase
{
    /**
     * Asserts that the action answered an error with a page of the debugger.
     *
     * @phpstan-assert string $html
     */
    protected function assertErrorPage(int $status, string $message, mixed $html): void
    {
        self::assertIsString(
            $html,
            'The error must be rendered.',
        );
        self::assertSame(
            $status,
            Yii::$app->getResponse()->getStatusCode(),
            'The status must classify the error.',
        );
        self::assertStringContainsString(
            '<div class="yii-debug-empty-state">',
            $html,
            'The notice must use the shared card.',
        );
        self::assertStringContainsString(
            Encode::content($message),
            $html,
            'The page must say what failed.',
        );
        self::assertStringContainsString(
            '<aside class="yii-debug-sidebar">',
            $html,
            'The page must keep the menu of the debugger.',
        );
        self::assertStringContainsString(
            'Open History',
            $html,
            'The page must lead back to History.',
        );
    }

    protected function bootDebugModule(bool $collectorless = false): Module
    {
        $this->mockWebApplication(
            [
                'components' => [
                    'assetManager' => [
                        'class' => AssetManager::class,
                        'basePath' => dirname(__DIR__, 2) . '/runtime/assets',
                        'baseUrl' => '/assets',
                    ],
                    'db' => ['class' => Connection::class, 'dsn' => 'sqlite::memory:'],
                ],
            ],
        );

        @mkdir(Yii::getAlias('@runtime/assets'), 0o777, true);

        $module = $collectorless
            ? new class ('debug') extends Module {
                protected function coreCollectors(): array
                {
                    return [];
                }
            }
        : new Module('debug');

        $module->allowedIPs = ['*'];

        // a subclass would look for the layout next to its own file.
        $module->setLayoutPath(dirname(__DIR__, 2) . '/src/views/layouts');

        Yii::$app->setModule(
            'debug',
            $module,
        );

        $module->bootstrap(Yii::$app);

        // Purge any residue from prior tests so each run starts with an empty manifest.
        $this->purgeCaptures();

        @mkdir(Yii::getAlias($module->dataPath), 0o777, true);

        return $module;
    }

    /**
     * Dispatches a wired standalone action through its full run lifecycle.
     *
     * @param array<string, mixed> $params Route parameters bound to the action.
     */
    protected function runDebugAction(DebugAction $action, Module $module, array $params = []): mixed
    {
        $action->setModule($module);

        Yii::$app->requestedAction = $action;
        Yii::$app->requestedRoute = $action->getUniqueId();

        return $action->runWithParams($params);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        // captures live on disk, so a broken one would reach the next test that reads the default data path.
        $this->purgeCaptures();
    }

    /**
     * Deletes the captures and the manifest stored in the default data path.
     */
    private function purgeCaptures(): void
    {
        $files = glob(dirname(__DIR__, 2) . '/runtime/debug/*.json');

        foreach ($files === false ? [] : $files as $file) {
            @unlink($file);
        }
    }
}
