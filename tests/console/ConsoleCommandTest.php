<?php

declare(strict_types=1);

namespace yii\debug\tests\console;

use PHPForge\Debug\Capture\CapturePolicy;
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use RuntimeException;
use yii\base\InlineAction;
use yii\console\{Application, Request};
use yii\debug\ConsoleCommand;
use yii\debug\tests\provider\ConsoleCommandProvider;
use yii\debug\tests\support\stub\command\{HelpController, ProbeController, RunlessAction, TargetAction};
use yii\debug\tests\support\{RunsConsoleCommands, TestCase};

/**
 * Unit tests for {@see ConsoleCommand} covering the rebuilt command line, redaction of options, aliases and positional
 * arguments, also for commands rejected before their action runs or handed to help, the handler, the exit code, and
 * route resolution.
 *
 * {@see ConsoleCommandProvider} for test case data providers.
 */
#[Group('console')]
final class ConsoleCommandTest extends TestCase
{
    use RunsConsoleCommands;

    public function testReadAppliesTheCapturePolicyToCamelCaseOptionNames(): void
    {
        // A case-sensitive pattern matches only the property name Yii derives, so the check cannot rely on case folding.
        $command = $this->runCommand(
            [
                'probe/run',
                'alice',
                '--tenant-key=abc',
            ],
            new CapturePolicy([], CapturePolicy::DEFAULT_MAX_BODY_BYTES, [], ['~^tenantKey$~']),
        );

        self::assertSame(
            'php yii probe/run alice --tenant-key=[redacted]',
            $command->commandLine,
            'Kebab option must be redacted through its camelCase name.',
        );
        self::assertSame(
            ['tenant-key' => '[redacted]'],
            $command->options,
            'Options must stay keyed by the typed name.',
        );
    }

    public function testReadAppliesTheCapturePolicyToTypedOptionNames(): void
    {
        $command = $this->runCommand(
            [
                'probe/run',
                'alice',
                '--api-token=abc',
            ],
        );

        self::assertSame(
            'php yii probe/run alice --api-token=[redacted]',
            $command->commandLine,
            'Kebab option matching a sensitive pattern must be redacted.',
        );
    }

    public function testReadCollectsVariadicArgumentsUnderTheParameterName(): void
    {
        $command = $this->runCommand(
            [
                'probe/push',
                'origin',
                'first',
                'second',
            ],
        );

        self::assertSame(
            [
                'target' => 'origin',
                'token' => [
                    '[redacted]',
                    '[redacted]',
                ],
            ],
            $command->arguments,
            'Variadic values must be listed under the sensitive parameter name.',
        );
        self::assertSame(
            'php yii probe/push origin [redacted] [redacted]',
            $command->commandLine,
            'Variadic values must be redacted on the command line.',
        );
    }

    public function testReadDescribesTheActionThatRan(): void
    {
        $command = $this->runCommand(
            [
                'probe/run',
                'alice',
                '--label=nightly',
                '--force',
            ],
        );

        self::assertSame(
            'probe/run',
            $command->command,
            'Command must name the action route.',
        );
        self::assertSame(
            ProbeController::class . '::actionRun()',
            $command->handler,
            'Handler must name the controller method.',
        );
        self::assertSame(
            ['name' => 'alice'],
            $command->arguments,
            'Arguments must be keyed by parameter name.',
        );
        self::assertSame(
            [
                'label' => 'nightly',
                'force' => true,
            ],
            $command->options,
            "Option without value must be 'true'.",
        );
        self::assertSame(
            'php yii probe/run alice --label=nightly --force',
            $command->commandLine,
            'Command line must keep the token order.',
        );
        self::assertSame(
            3,
            $command->exitCode,
            'Exit code must come from the response.',
        );
        self::assertNull(
            $command->exception,
            "No uncaught exception must yield 'null'.",
        );
    }

    #[DataProviderExternal(ConsoleCommandProvider::class, 'actionsWithoutParameters')]
    public function testReadKeepsArgumentsByPositionWithoutAReadableSignature(string $action): void
    {
        $app = self::createConsoleApplication();

        if ($action === 'runless') {
            $app->requestedAction = new RunlessAction('runless');
        } else {
            // Yii types the controller of an inline action as required, so the case is built by detaching it.
            $inline = new InlineAction('inline', new ProbeController('probe', $app), 'actionRun');

            $inline->controller = null;

            $app->requestedAction = $inline;
        }

        $command = $this->readCommand($app, ['tool', 'value']);

        self::assertSame(
            [0 => 'value'],
            $command->arguments,
            'Arguments must keep their positions without a readable signature.',
        );
        self::assertSame(
            $app->requestedAction::class . '::run()',
            $command->handler,
            "Handler must fall back to the action class 'run()'.",
        );
    }

    public function testReadKeepsArgumentsNoParameterReceivesByPosition(): void
    {
        $command = $this->runCommand(
            [
                'probe/run',
                'alice',
                'hunter2',
                'extra',
            ],
        );

        self::assertSame(
            [
                'name' => 'alice',
                'password' => '[redacted]',
                2 => 'extra',
            ],
            $command->arguments,
            'Surplus argument must keep its position.',
        );
    }

    public function testReadKeepsArgumentsOfAnUnknownRouteByPosition(): void
    {
        $command = $this->runCommand(
            [
                'missing/route',
                'one',
                'password=two',
            ],
        );

        self::assertSame(
            'missing/route',
            $command->command,
            'Unresolved command must fall back to the requested route.',
        );
        self::assertNull(
            $command->handler,
            "No action must yield 'null'.",
        );
        self::assertSame(
            [
                0 => 'one',
                1 => 'password=[redacted]',
            ],
            $command->arguments,
            'Arguments must keep their positions and redact assignments.',
        );
    }

    public function testReadNamesStandaloneActionHandlers(): void
    {
        $app = self::createConsoleApplication();

        $app->requestedAction = new TargetAction('deploy');

        $command = $this->readCommand($app, ['deploy', 'production']);

        self::assertSame(
            TargetAction::class . '::run()',
            $command->handler,
            'Handler must name the standalone action class.',
        );
        self::assertSame(
            ['target' => 'production'],
            $command->arguments,
            "Arguments must be keyed by the 'run()' parameter names.",
        );
        self::assertSame(
            'deploy',
            $command->command,
            'Command must name the action route.',
        );
    }

    public function testReadOmitsTheVariadicParameterWithoutValues(): void
    {
        $command = $this->runCommand(
            [
                'probe/push',
                'origin',
            ],
        );

        self::assertSame(
            ['target' => 'origin'],
            $command->arguments,
            'Variadic parameter without values must stay absent.',
        );
    }

    public function testReadRedactsAliasesOfACommandTheControllerRejects(): void
    {
        $command = $this->runCommand(
            [
                'probe/run',
                'alice',
                '-s=hunter2',
                '--bogus=1',
            ],
        );

        self::assertSame(
            'php yii probe/run alice -s=[redacted] --bogus=1',
            $command->commandLine,
            'Alias value must be redacted through its option.',
        );
        self::assertSame(
            [
                'secret' => '[redacted]',
                'bogus' => '1',
            ],
            $command->options,
            'Alias must be keyed by the option it stands for.',
        );
        self::assertSame(
            ['probe/run', null],
            [$command->command, $command->handler],
            'Rejected command must name the route and no handler.',
        );
    }

    public function testReadRedactsAliasesThroughTheOptionTheyStandFor(): void
    {
        $command = $this->runCommand(
            [
                'probe/run',
                'alice',
                '-s=hunter2',
                '-l=nightly',
                '-f',
            ]
        );

        self::assertSame(
            'php yii probe/run alice -s=[redacted] -l=nightly -f',
            $command->commandLine,
            'Alias value must be redacted through its option.',
        );
        self::assertSame(
            [
                'secret' => '[redacted]',
                'label' => 'nightly',
                'force' => true,
            ],
            $command->options,
            'Aliases must be keyed by the option they stand for.',
        );
    }

    public function testReadRedactsAliasesUnknownToTheControllerByTheirOwnName(): void
    {
        $command = $this->runCommand(
            [
                'missing/route',
                '-token=abc',
            ],
        );

        self::assertSame(
            ['token' => '[redacted]'],
            $command->options,
            'Unmapped alias must be checked under its own name.',
        );
    }

    public function testReadRedactsOptionValuesPassedAfterTheName(): void
    {
        $command = $this->runCommand(
            [
                'probe/run',
                'alice',
                '--secret',
                'hunter2',
            ]
        );

        self::assertSame(
            'php yii probe/run alice --secret=[redacted]',
            $command->commandLine,
            "Separated value must be written as '--name=value' and redacted.",
        );
        self::assertSame(
            ['secret' => '[redacted]'],
            $command->options,
            'Separated value must be redacted in the options.',
        );
    }

    /**
     * @param list<string> $params Command-line tokens after the program name.
     */
    #[DataProviderExternal(ConsoleCommandProvider::class, 'rejectedCommands')]
    public function testReadRedactsPositionalArgumentsOfACommandTheControllerRejects(array $params): void
    {
        $command = $this->runCommand($params);

        self::assertSame(
            [
                'name' => 'alice',
                'password' => '[redacted]',
            ],
            $command->arguments,
            'Arguments must be keyed by the parameters of the routed action.',
        );
        self::assertNull(
            $command->handler,
            "Action that never ran must yield 'null'.",
        );
    }

    public function testReadRedactsPositionalArgumentsReceivedBySensitiveParameters(): void
    {
        $command = $this->runCommand(['probe/run', 'alice', 'hunter2', '--label=password=xyz']);

        self::assertSame(
            [
                'name' => 'alice',
                'password' => '[redacted]',
            ],
            $command->arguments,
            'Sensitive parameter must redact its argument.',
        );
        self::assertSame(
            ['label' => 'password=[redacted]'],
            $command->options,
            'Assignment fragments must be redacted in option values.',
        );
        self::assertSame(
            'php yii probe/run alice [redacted] --label=password=[redacted]',
            $command->commandLine,
            'Command line must carry no secret.',
        );
    }

    public function testReadRedactsTheParametersOfACommandHandedToHelp(): void
    {
        $command = $this->runCommand(
            [
                'probe/run',
                'alice',
                'hunter2',
                '-s=hunter2',
                '--help',
            ],
            null,
            ['controllerMap' => ['help' => HelpController::class]],
        );

        self::assertSame(
            'php yii probe/run alice [redacted] -s=[redacted] --help',
            $command->commandLine,
            'Command line must carry no secret.',
        );
        self::assertSame(
            [
                'name' => 'alice',
                'password' => '[redacted]',
            ],
            $command->arguments,
            'Arguments must be keyed by the parameters of the routed action.',
        );
        self::assertSame(
            [
                'secret' => '[redacted]',
                'help' => true,
            ],
            $command->options,
            'Alias must be keyed by the option of the routed controller.',
        );
        self::assertSame(
            ['help/index', HelpController::class . '::actionIndex()'],
            [$command->command, $command->handler],
            'Command and handler must name the help action that ran.',
        );
    }

    public function testReadReportsExitCodeOneForAnUncaughtException(): void
    {
        $exception = new RuntimeException('Probe failed.');

        $app = self::createConsoleApplication();

        $app->getResponse()->exitStatus = 7;
        $app->getErrorHandler()->exception = $exception;

        $command = $this->readCommand($app, ['probe/fail']);

        self::assertSame(
            1,
            $command->exitCode,
            'Uncaught exception must override the response status.',
        );
        self::assertSame(
            $exception,
            $command->exception,
            'Uncaught exception must be exposed.',
        );
    }

    public function testReadReturnsTheProgramAloneWithoutRoute(): void
    {
        $command = $this->readCommand(self::createConsoleApplication(), []);

        self::assertSame(
            'php yii',
            $command->commandLine,
            'Command line without route must be the program alone.',
        );
        self::assertSame(
            '',
            $command->command,
            'Command without route must be empty.',
        );
    }

    public function testReadUsesTheActionRouteWhenTheDefaultActionRan(): void
    {
        $command = $this->runCommand(
            [
                'probe',
                'alice',
            ],
        );

        self::assertSame(
            'probe/run',
            $command->command,
            'Command must name the resolved action route.',
        );
        self::assertSame(
            'php yii probe alice',
            $command->commandLine,
            'Command line must keep the requested route.',
        );
    }

    #[DataProviderExternal(ConsoleCommandProvider::class, 'unrelatedControllers')]
    public function testReadUsesTheActionThatRanWhenTheActiveControllerServesAnotherRoute(string|null $controller): void
    {
        $app = self::createConsoleApplication();

        // A nested command that throws leaves its own controller active instead of the one of the requested route.
        $app->controller = $controller === null ? null : new ProbeController($controller, $app);

        $app->requestedAction = new InlineAction('run', new ProbeController('probe', $app), 'actionRun');

        $command = $this->readCommand($app, ['probe/run', 'alice', 'hunter2']);

        self::assertSame(
            [
                'name' => 'alice',
                'password' => '[redacted]',
            ],
            $command->arguments,
            'Arguments must be keyed by the parameters of the action that ran.',
        );
    }

    public function testReadYieldsAnEmptyCommandWhenTheCommandLineCannotBeParsed(): void
    {
        $command = $this->runCommand(
            [
                'probe/run',
                '--1x=hunter2',
            ],
        );

        self::assertSame(
            'php yii',
            $command->commandLine,
            'Unparsable command line must not be copied.',
        );
        self::assertSame(
            [],
            $command->options,
            'Unparsable command line must yield no options.',
        );
        self::assertSame(
            '',
            $command->command,
            'Unparsable command line must yield no route.',
        );
    }

    /**
     * @param list<string> $params Command-line tokens after the program name.
     */
    #[DataProviderExternal(ConsoleCommandProvider::class, 'routes')]
    public function testRouteReturnsTheDispatchedRoute(array $params, string|null $expected): void
    {
        self::createConsoleApplication();

        $request = new Request();

        $request->setParams($params);

        self::assertSame(
            $expected,
            ConsoleCommand::route($request),
            'Route must match the route the application dispatches.',
        );
    }

    /**
     * Reads the command of the application for the given command-line tokens without running it.
     *
     * @param list<string> $params Command-line tokens after the program name.
     */
    private function readCommand(Application $app, array $params): ConsoleCommand
    {
        $request = $app->getRequest();

        $request->setParams($params);

        return ConsoleCommand::read($request, new CapturePolicy());
    }

    /**
     * Runs the command-line tokens in a console application exposing {@see ProbeController}, then reads them.
     *
     * @param list<string> $params Command-line tokens after the program name.
     * @param array<string, mixed> $config Extra application configuration.
     */
    private function runCommand(array $params, CapturePolicy|null $policy = null, array $config = []): ConsoleCommand
    {
        $app = self::createConsoleApplication($config);

        self::handleCommandLine($app, $params);

        return ConsoleCommand::read($app->getRequest(), $policy ?? new CapturePolicy());
    }
}
