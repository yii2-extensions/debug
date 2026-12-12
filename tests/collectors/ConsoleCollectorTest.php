<?php

declare(strict_types=1);

namespace yii\debug\tests\collectors;

use LogicException;
use PHPForge\Debug\Capture\CapturePolicy;
use PHPForge\Debug\Helper\SensitiveDataRedactor;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use yii\debug\collectors\ConsoleCollector;
use yii\debug\Module;
use yii\debug\tests\support\stub\command\ProbeController;
use yii\debug\tests\support\{Captured, RunsConsoleCommands, TestCase};

use function getcwd;

/**
 * Unit tests for {@see ConsoleCollector} covering the console command snapshot, the uncaught exception, the module
 * capture policy applied to both, and the startup and web-request guards.
 */
#[Group('collector')]
#[Group('console')]
final class ConsoleCollectorTest extends TestCase
{
    use RunsConsoleCommands;

    public function testCaptureAppliesTheModuleCapturePolicy(): void
    {
        self::handleCommandLine(
            self::createConsoleApplication(),
            [
                'probe/run',
                'alice',
                '--label=nightly',
            ],
        );

        $module = new Module('debug');

        $module->sensitiveKeys = [
            ...SensitiveDataRedactor::DEFAULT_KEYS,
            'label',
        ];

        $collector = new ConsoleCollector();

        $collector->module = $module;

        $collector->startup();

        self::assertSame(
            'php yii probe/run alice --label=[redacted]',
            Captured::console($collector)?->commandLine,
            'Module sensitive keys must redact the option.',
        );
    }

    public function testCaptureCreatesTheCapturePolicyOnce(): void
    {
        self::handleCommandLine(self::createConsoleApplication(), ['probe/run', 'alice']);

        $module = new class ('debug') extends Module {
            public int $policies = 0;

            public function createCapturePolicy(array $collectorSensitiveKeys = []): CapturePolicy
            {
                $this->policies++;

                return parent::createCapturePolicy($collectorSensitiveKeys);
            }
        };

        $collector = new ConsoleCollector();

        $collector->module = $module;

        $collector->startup();

        Captured::console($collector);

        $created = $module->policies;

        Captured::console($collector);

        self::assertSame(
            $created,
            $module->policies,
            'Capture policy must be created on first use only.',
        );
    }

    public function testCaptureRecordsTheConsoleCommand(): void
    {
        self::handleCommandLine(
            self::createConsoleApplication(),
            [
                'probe/run',
                'alice',
                '--secret=hunter2',
                '--force',
            ],
        );

        $collector = new ConsoleCollector();

        $collector->startup();

        $snapshot = Captured::console($collector);

        self::assertNotNull(
            $snapshot,
            'Started collector must capture the command.',
        );
        self::assertSame(
            [
                'probe/run',
                'php yii probe/run alice --secret=[redacted] --force',
                ProbeController::class . '::actionRun()',
                ['name' => 'alice'],
                [
                    'secret' => '[redacted]',
                    'force' => true,
                ],
                3,
                null,
                getcwd(),
            ],
            [
                $snapshot->command,
                $snapshot->commandLine,
                $snapshot->handler,
                $snapshot->arguments(),
                $snapshot->options(),
                $snapshot->exitCode,
                $snapshot->exception,
                $snapshot->workingDirectory,
            ],
            'Snapshot must describe the command without its secret.',
        );
    }

    public function testCaptureRecordsTheUncaughtException(): void
    {
        $app = self::createConsoleApplication();

        self::handleCommandLine($app, ['probe/fail']);

        $app->getErrorHandler()->exception = new RuntimeException('Probe failed.');

        $collector = new ConsoleCollector();

        $collector->startup();

        $snapshot = Captured::console($collector);

        self::assertSame(
            [
                1,
                RuntimeException::class,
                'Probe failed.',
            ],
            [
                $snapshot?->exitCode,
                $snapshot?->exception?->getClass(),
                $snapshot?->exception?->getMessage(),
            ],
            'Uncaught exception must be captured with exit code 1.',
        );
        self::assertSame(
            'RuntimeException: Probe failed.',
            (string) $snapshot?->exception,
            'Exception text must hold the class and message alone.',
        );
    }

    public function testCaptureRedactsTheUncaughtExceptionWithTheModuleCapturePolicy(): void
    {
        $app = self::createConsoleApplication();

        self::handleCommandLine($app, ['probe/fail']);

        $app->getErrorHandler()->exception = new RuntimeException(
            'Sync failed: project_private_value=abc',
            0,
            new LogicException('Cause: project_private_value=def'),
        );

        $module = new Module('debug');

        $module->sensitiveKeys = [
            ...SensitiveDataRedactor::DEFAULT_KEYS,
            'project_private_value',
        ];

        $collector = new ConsoleCollector();

        $collector->module = $module;

        $collector->startup();

        $exception = Captured::console($collector)?->exception;

        self::assertSame(
            [
                'RuntimeException: Sync failed: project_private_value=[redacted]',
                'LogicException: Cause: project_private_value=[redacted]',
            ],
            [
                (string) $exception,
                (string) $exception?->getPrevious(),
            ],
            'Module sensitive keys must redact every message of the chain.',
        );
    }

    public function testCaptureReturnsNullBeforeStartup(): void
    {
        self::handleCommandLine(self::createConsoleApplication(), ['probe/run', 'alice']);

        self::assertNull(
            Captured::console(new ConsoleCollector()),
            'Idle collector must record nothing.',
        );
    }

    public function testCaptureReturnsNullForAWebRequest(): void
    {
        $this->mockWebApplication();

        $collector = new ConsoleCollector();

        $collector->startup();

        self::assertNull(
            Captured::console($collector),
            'Web request must yield no command.',
        );
    }

    public function testIdPairsWithTheConsolePanel(): void
    {
        self::assertSame(
            'console',
            (new ConsoleCollector())->id(),
            'Collector ID must match the panel ID.',
        );
    }
}
