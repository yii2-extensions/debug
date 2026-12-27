<?php

declare(strict_types=1);

namespace yii\debug\tests\module;

use PDO;
use PHPForge\Debug\CollectorInterface;
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use Psr\EventDispatcher\EventDispatcherInterface;
use Yii;
use yii\base\Application;
use yii\console\{Request, UnknownCommandException};
use yii\db\Connection;
use yii\debug\collectors\ConsoleCollector;
use yii\debug\db\DebugPdoStatement;
use yii\debug\Module;
use yii\debug\tests\provider\ModuleConsoleProvider;
use yii\debug\tests\support\stub\dispatcher\SetterComponent;
use yii\debug\tests\support\{Captured, RunsConsoleCommands, TestCase};
use yii\web\ErrorHandler;

use function sys_get_temp_dir;
use function uniqid;

/**
 * Unit tests for {@see Module} in a console application covering the bootstrap wiring, the {@see Module::$skipCommands}
 * gate with the database recording it stops, the state it restores when one application runs several commands, and
 * the absence of routable debugger actions.
 *
 * {@see ModuleConsoleProvider} for test case data providers.
 */
#[Group('module')]
#[Group('console')]
final class ModuleConsoleTest extends TestCase
{
    use RunsConsoleCommands;

    public function testBeforeRequestAttachesConfiguredDispatchers(): void
    {
        $collector = new class implements CollectorInterface, EventDispatcherInterface {
            public function capture(): array|null
            {
                return null;
            }

            public function dispatch(object $event): object
            {
                return $event;
            }

            public function id(): string
            {
                return 'app.example';
            }

            public function shutdown(): void {}

            public function startup(): void {}
        };

        $this->bootModule(
            [
                'collectors' => ['app.example' => $collector],
                'dispatchers' => ['app.example' => 'example'],
            ],
        );

        Yii::$app->set('example', SetterComponent::class);

        $this->beginCommand(['probe/run', 'alice']);

        $component = Yii::$app->get('example');

        self::assertInstanceOf(
            SetterComponent::class,
            $component,
            'Component must resolve.',
        );
        self::assertSame(
            $collector,
            $component->getEventDispatcher(),
            'Captured command must hand the collector to its component.',
        );
    }

    public function testBeforeRequestCapturesACommandLineThatCannotBeParsed(): void
    {
        $module = $this->bootModule();

        $this->beginCommand(['help', '--1x']);

        self::assertTrue(
            $module->getLogTarget()->enabled,
            'Unparsable command must stay captured.',
        );
    }

    public function testBeforeRequestCapturesAgainAfterASkippedCommandInTheSameApplication(): void
    {
        $db = $this->bootModuleWithDatabase();

        $logTarget = self::module()->getLogTarget();

        $this->beginCommand(['queue/listen']);

        self::assertFalse(
            $logTarget->enabled,
            'Skipped command must disable the log target.',
        );

        $this->beginCommand(['probe/run', 'alice']);

        $db->createCommand('SELECT 1')->queryScalar();

        self::assertTrue(
            $logTarget->enabled,
            'A captured command must enable the log target the skipped command disabled.',
        );
        self::assertCount(
            1,
            DebugPdoStatement::$rowCounts,
            'A captured command must record row counts again.',
        );
    }

    /**
     * @param list<string> $params Command-line tokens after the program name.
     */
    #[DataProviderExternal(ModuleConsoleProvider::class, 'skippedRoutes')]
    public function testBeforeRequestDisablesCaptureForSkippedRoutes(array $params): void
    {
        $module = $this->bootModule();

        $logTarget = $module->getLogTarget();

        $tag = $logTarget->tag;

        $this->beginCommand($params);

        self::assertFalse(
            $logTarget->enabled,
            'Skipped command must disable the log target.',
        );
        self::assertSame(
            $tag,
            $logTarget->tag,
            'Skipped command must not begin a capture.',
        );
        self::assertNull(
            Captured::console(self::consoleCollector($module)),
            'Skipped command must start no collector.',
        );
    }

    public function testBeforeRequestDropsTheBufferOfAPreviousCommandBeforeSkipping(): void
    {
        $db = $this->bootModuleWithDatabase();

        $logTarget = self::module()->getLogTarget();

        $this->beginCommand(['probe/run', 'alice']);

        $db->createCommand('SELECT 1')->queryScalar();

        Yii::getLogger()->flush();

        self::assertNotSame(
            [],
            $logTarget->messages,
            'The captured command must buffer its messages.',
        );

        $this->beginCommand(['queue/listen']);

        self::assertSame(
            [],
            $logTarget->messages,
            'A skipped command must not keep the messages of the previous command.',
        );
        self::assertFalse(
            $logTarget->enabled,
            'Skipped command must disable the log target.',
        );
        self::assertSame(
            [],
            DebugPdoStatement::$rowCounts,
            'A skipped command must not keep the row counts of the previous command.',
        );
    }

    public function testBeforeRequestKeepsALogTargetTheApplicationDisabled(): void
    {
        $module = $this->bootModule();

        $logTarget = $module->getLogTarget();

        $logTarget->enabled = false;

        $this->beginCommand(['help']);
        $this->beginCommand(['probe/run', 'alice']);

        self::assertFalse(
            $logTarget->enabled,
            'A captured command must not enable a log target the application disabled.',
        );

        $logTarget->enabled = true;

        $this->beginCommand(['help']);
        $this->beginCommand(['probe/run', 'alice']);

        $logTarget->enabled = false;

        $this->beginCommand(['probe/run', 'alice']);

        self::assertFalse(
            $logTarget->enabled,
            'Restoring after a skip must not enable the log target again for a later command.',
        );
    }

    public function testBeforeRequestKeepsDatabaseRecordingForACapturedRoute(): void
    {
        $db = $this->bootModuleWithDatabase();

        $this->beginCommand(['probe/run', 'alice']);

        $db->createCommand('SELECT 1')->queryScalar();

        self::assertCount(
            1,
            DebugPdoStatement::$rowCounts,
            'Captured command must record the row count of its statement.',
        );
    }

    public function testBeforeRequestSkipsACommandWithoutTheDatabaseCollector(): void
    {
        $module = $this->bootModule(['collectors' => ['db' => ['enabled' => false]]]);

        $this->beginCommand(['help']);

        self::assertFalse(
            $module->getLogTarget()->enabled,
            'Skipped command must disable the log target.',
        );
    }

    public function testBeforeRequestSkipsTheRoutesOfTheModuleUnderItsOwnId(): void
    {
        $module = $this->bootModule([], 'inspector');

        $this->beginCommand(['inspector/index']);

        self::assertFalse(
            $module->getLogTarget()->enabled,
            'Routes under the module ID must be skipped.',
        );
    }

    public function testBeforeRequestStartsCaptureForARouteOutsideTheSkipList(): void
    {
        $module = $this->bootModule();

        $logTarget = $module->getLogTarget();

        $tag = $logTarget->tag;

        $logTarget->messages = [['previous', 4, 'application', 0.0, []]];

        $this->beginCommand(['probe/run', 'alice']);

        self::assertTrue(
            $logTarget->enabled,
            'Captured command must keep the log target enabled.',
        );
        self::assertNotSame(
            $tag,
            $logTarget->tag,
            'Captured command must begin a fresh capture tag.',
        );
        self::assertSame(
            [],
            $logTarget->messages,
            'Captured command must start with an empty message buffer.',
        );
        self::assertNotNull(
            Captured::console(self::consoleCollector($module)),
            'Captured command must start the collectors.',
        );
    }

    public function testBeforeRequestStopsDatabaseRecordingForASkippedRoute(): void
    {
        $db = $this->bootModuleWithDatabase();

        self::assertSame(
            [
                DebugPdoStatement::class,
                [false],
            ],
            $db->pdo?->getAttribute(PDO::ATTR_STATEMENT_CLASS),
            'Bootstrap must hook the connection before the command route is known.',
        );

        DebugPdoStatement::$rowCounts = [7];

        $this->beginCommand(['queue/listen']);

        $db->createCommand('SELECT 1')->queryScalar();

        self::assertSame(
            [],
            DebugPdoStatement::$rowCounts,
            'Skipped command must keep no row count.',
        );

        $late = new Connection(['dsn' => 'sqlite::memory:']);

        $late->open();

        self::assertNotNull(
            $late->pdo,
            'The late connection must be open.',
        );
        self::assertNotSame(
            [
                DebugPdoStatement::class,
                [false],
            ],
            $late->pdo->getAttribute(PDO::ATTR_STATEMENT_CLASS),
            'Connection opened by a skipped command must not be hooked.',
        );
    }

    public function testBootstrapWiresNoWebListener(): void
    {
        $module = $this->bootModule();

        self::assertSame(
            $module->getLogTarget(),
            Yii::$app->getLog()->targets['debug'] ?? null,
            'Console bootstrap must register the log target.',
        );
        self::assertSame(
            [],
            Yii::$app->getUrlManager()->rules,
            'Console bootstrap must add no URL rule.',
        );

        // The Events collector installs a wildcard class-level listener, so only the components' own handlers count.
        $applicationEvents = $this->getInaccessibleProperty(Yii::$app, '_events');
        $errorHandlerEvents = $this->getInaccessibleProperty(Yii::$app->getErrorHandler(), '_events');

        self::assertIsArray(
            $applicationEvents,
            'Application handlers must be readable.',
        );
        self::assertIsArray(
            $errorHandlerEvents,
            'Error handler handlers must be readable.',
        );

        $commandHandlers = $applicationEvents[Application::EVENT_BEFORE_REQUEST] ?? null;

        self::assertIsArray(
            $commandHandlers,
            'Console bootstrap must add a command listener.',
        );
        self::assertCount(
            1,
            $commandHandlers,
            'Console bootstrap must add one command listener.',
        );
        self::assertArrayNotHasKey(
            Application::EVENT_BEFORE_ACTION,
            $applicationEvents,
            'Console bootstrap must add no toolbar listener.',
        );
        self::assertArrayNotHasKey(
            ErrorHandler::EVENT_AFTER_RENDER,
            $errorHandlerEvents,
            'Console bootstrap must add no error-page listener.',
        );
    }

    public function testConfiguredSkipCommandsReplaceTheDefaults(): void
    {
        $module = $this->bootModule(['skipCommands' => ['probe/*']]);

        $this->beginCommand(['probe/run', 'alice']);

        self::assertFalse(
            $module->getLogTarget()->enabled,
            'Configured pattern must skip the command.',
        );

        $module = $this->bootModule(['skipCommands' => ['probe/*']]);

        $this->beginCommand(['help']);

        self::assertTrue(
            $module->getLogTarget()->enabled,
            'Replaced default must no longer skip help.',
        );
    }

    public function testThrowUnknownCommandExceptionForDebuggerRoutes(): void
    {
        $module = $this->bootModule();

        self::assertSame(
            [],
            $module->actionMap,
            'Console module must expose no debugger action.',
        );

        $this->expectException(UnknownCommandException::class);

        Yii::$app->runAction('debug/index');
    }

    /**
     * Sets the command-line tokens and raises the application event that precedes the command.
     *
     * @param list<string> $params Command-line tokens after the program name.
     */
    private function beginCommand(array $params): void
    {
        $request = Yii::$app->get('request');

        self::assertInstanceOf(
            Request::class,
            $request,
            'Console application must expose a console request.',
        );

        $request->setParams($params);

        Yii::$app->trigger(Application::EVENT_BEFORE_REQUEST);
    }

    /**
     * Builds and bootstraps the module in a console application exposing the probe controller.
     *
     * @param array<string, mixed> $config Module configuration.
     * @param array<string, mixed> $appConfig Extra application configuration.
     */
    private function bootModule(array $config = [], string $id = 'debug', array $appConfig = []): Module
    {
        self::createConsoleApplication($appConfig);

        $module = new Module($id, null, ['dataPath' => sys_get_temp_dir() . '/debug-console-' . uniqid(), ...$config]);

        Yii::$app->setModule($id, $module);

        $module->bootstrap(Yii::$app);

        return $module;
    }

    /**
     * Bootstraps the module in a console application with an SQLite connection opened after the module, so the
     * database collector hooks it.
     */
    private function bootModuleWithDatabase(): Connection
    {
        $this->bootModule(
            [],
            'debug',
            [
                'components' => [
                    'db' => [
                        'class' => Connection::class,
                        'dsn' => 'sqlite::memory:',
                    ],
                ],
            ],
        );

        $db = Yii::$app->getDb();

        $db->open();

        return $db;
    }

    private static function consoleCollector(Module $module): ConsoleCollector
    {
        $collector = $module->getCollectorCoordinator()->collector('console');

        self::assertInstanceOf(
            ConsoleCollector::class,
            $collector,
            'Console collector must be registered.',
        );

        return $collector;
    }

    private static function module(): Module
    {
        $module = Yii::$app->getModule('debug');

        self::assertInstanceOf(
            Module::class,
            $module,
            'Debug module must be registered.',
        );

        return $module;
    }
}
