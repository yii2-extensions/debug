<?php

declare(strict_types=1);

namespace yii\debug\tests\support;

use Throwable;
use yii\console\Application;
use yii\debug\tests\support\stub\command\ProbeController;
use yii\helpers\ArrayHelper;

use function dirname;

/**
 * Creates console applications exposing {@see ProbeController} under `probe` and runs command lines in them.
 */
trait RunsConsoleCommands
{
    /**
     * Creates the console application, which becomes `Yii::$app`.
     *
     * @param array<string, mixed> $config Extra application configuration merged on top of the defaults.
     */
    protected static function createConsoleApplication(array $config = []): Application
    {
        return new Application(
            ArrayHelper::merge(
                [
                    'id' => 'testapp',
                    'basePath' => dirname(__DIR__, 2),
                    'runtimePath' => dirname(__DIR__, 2) . '/runtime',
                    'vendorPath' => dirname(__DIR__, 2) . '/vendor',
                    'controllerMap' => ['probe' => ProbeController::class],
                ],
                $config,
            ),
        );
    }

    /**
     * Handles the command line as the console entry script does, without the error handler that would end the process.
     *
     * @param list<string> $params Command-line tokens after the program name.
     */
    protected static function handleCommandLine(Application $app, array $params): void
    {
        $request = $app->getRequest();

        $request->setParams($params);

        try {
            $app->handleRequest($request);
        } catch (Throwable) {
            // A failing command leaves the state the error handler would report; callers assert on that state.
        }
    }
}
