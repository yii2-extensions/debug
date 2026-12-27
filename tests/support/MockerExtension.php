<?php

declare(strict_types=1);

namespace yii\debug\tests\support;

use PHPUnit\Event\Test\{PreparationStarted, PreparationStartedSubscriber};
use PHPUnit\Event\TestRunner\{ExecutionStarted, ExecutionStartedSubscriber};
use PHPUnit\Runner\Extension\{Extension, Facade, ParameterCollection};
use PHPUnit\TextUI\Configuration\Configuration;
use ReflectionClass;
use Xepozz\InternalMocker\{Mocker, MockerState};

/**
 * PHPUnit extension that swaps PHP built-in functions inside production namespaces.
 */
final class MockerExtension implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerSubscribers(
            new class implements ExecutionStartedSubscriber {
                public function notify(ExecutionStarted $event): void
                {
                    MockerExtension::load();
                }
            },
            new class implements PreparationStartedSubscriber {
                public function notify(PreparationStarted $event): void
                {
                    MockerState::resetState();
                    MockerExtension::resetDefaults();
                }
            },
        );
    }

    public static function load(): void
    {
        $mocks = [
            ['namespace' => 'yii\debug\models\router', 'name' => 'preg_replace'],
            ['namespace' => 'yii\debug\panels\request', 'name' => 'preg_split'],
            ['namespace' => 'yii\debug\models\router', 'name' => 'is_iterable'],
            ['namespace' => 'yii\debug\models\router', 'name' => 'is_string'],
            ['namespace' => 'yii\debug\models\router', 'name' => 'count'],
            ['namespace' => 'yii\debug', 'name' => 'class_exists'],
            ['namespace' => 'yii\debug', 'name' => 'function_exists'],
            ['namespace' => 'yii\debug', 'name' => 'microtime'],
            ['namespace' => 'yii\debug', 'name' => 'posix_getpwuid'],
            ['namespace' => 'yii\debug\service', 'name' => 'microtime'],
            ['namespace' => 'yii\debug\service', 'name' => 'class_exists'],
            ['namespace' => 'yii\debug\actions', 'name' => 'function_exists'],
            ['namespace' => 'yii\debug\actions', 'name' => 'sleep'],
            ['namespace' => 'yii\debug\collectors', 'name' => 'debug_backtrace'],
            ['namespace' => 'yii\debug\collectors', 'name' => 'chmod'],
            ['namespace' => 'yii\debug\collectors', 'name' => 'error_log'],
            ['namespace' => 'yii\debug\collectors', 'name' => 'file_put_contents'],
            ['namespace' => 'yii\debug\collectors', 'name' => 'fpm_get_status'],
            ['namespace' => 'yii\debug\collectors', 'name' => 'function_exists'],
            ['namespace' => 'yii\debug\collectors', 'name' => 'getmypid'],
            ['namespace' => 'yii\debug\collectors', 'name' => 'glob'],
            ['namespace' => 'yii\debug\collectors', 'name' => 'headers_list'],
            ['namespace' => 'yii\debug\collectors', 'name' => 'ini_get'],
            ['namespace' => 'yii\debug\collectors', 'name' => 'memory_get_peak_usage'],
            ['namespace' => 'yii\debug\collectors', 'name' => 'memory_get_usage'],
            ['namespace' => 'yii\debug\collectors', 'name' => 'opcache_get_status'],
            ['namespace' => 'yii\debug\collectors', 'name' => 'time'],
            ['namespace' => 'yii\debug\collectors', 'name' => 'unlink'],
            ['namespace' => 'PHPForge\Debug\Storage', 'name' => 'file_put_contents'],
            ['namespace' => 'PHPForge\Debug\Storage', 'name' => 'fopen'],
            ['namespace' => 'PHPForge\Debug\Storage', 'name' => 'rename'],
            ['namespace' => 'PHPForge\Debug\Storage', 'name' => 'tempnam'],
        ];

        (new Mocker(stubPath: __DIR__ . '/mocker-stubs.php'))->load($mocks);

        MockerState::saveState();
    }

    /**
     * Clears `MockerState::$defaults` via reflection — `MockerState::resetState()` only resets `$state`, leaving
     * defaults registered with `addCondition(..., $default: true)` sticky across tests.
     */
    public static function resetDefaults(): void
    {
        $defaults = (new ReflectionClass(MockerState::class))->getProperty('defaults');

        $defaults->setValue(null, []);
    }
}
