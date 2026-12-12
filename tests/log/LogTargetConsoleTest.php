<?php

declare(strict_types=1);

namespace yii\debug\tests\log;

use PHPForge\Debug\Storage\RequestSummary;
use PHPUnit\Framework\Attributes\{Group, RequiresFunction};
use RuntimeException;
use Xepozz\InternalMocker\MockerState;
use yii\base\Application;
use yii\console\Application as ConsoleApplication;
use yii\debug\{LogTarget, Module};
use yii\debug\panels\ConsolePanel;
use yii\debug\tests\support\{RunsConsoleCommands, TestCase};

use function array_keys;
use function file_get_contents;
use function glob;
use function is_dir;
use function posix_getpwuid;
use function posix_getuid;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * Unit tests for {@see LogTarget} capturing a console command: the manifest summary, the process owner, the persisted
 * capture, and its presentation in the Web debugger.
 */
#[Group('log-target')]
#[Group('console')]
final class LogTargetConsoleTest extends TestCase
{
    use RunsConsoleCommands;

    private string $dataPath = '';

    #[RequiresFunction('posix_getpwuid')]
    public function testCollectSummaryDescribesTheConsoleCommand(): void
    {
        $module = $this->runCommand(
            [
                'probe/run',
                'alice',
                '--secret=hunter2',
            ],
        );
        $summary = $this->invoke($module->getLogTarget(), 'collectSummary');

        $owner = posix_getpwuid(posix_getuid());

        self::assertInstanceOf(
            RequestSummary::class,
            $summary,
            'Summary must be captured.',
        );
        self::assertSame(
            [
                'php yii probe/run alice --secret=[redacted]',
                'CONSOLE',
                3,
                false,
                $owner === false ? '' : $owner['name'],
            ],
            [
                $summary->url,
                $summary->method,
                $summary->statusCode,
                $summary->ajax,
                $summary->ip,
            ],
            'Summary must describe the command and the process owner.',
        );
    }

    public function testCollectSummaryLeavesTheProcessOwnerEmptyWhenTheUserCannotBeResolved(): void
    {
        MockerState::addCondition(
            'yii\debug',
            'posix_getpwuid',
            [],
            false,
            true,
        );

        $module = $this->runCommand(
            [
                'probe/run',
                'alice',
            ],
        );
        $summary = $this->invoke($module->getLogTarget(), 'collectSummary');

        self::assertInstanceOf(
            RequestSummary::class,
            $summary,
            'Summary must be captured.',
        );
        self::assertSame(
            '',
            $summary->ip,
            'Unresolved user must leave the owner empty.',
        );
    }

    public function testCollectSummaryLeavesTheProcessOwnerEmptyWithoutPosix(): void
    {
        MockerState::addCondition(
            'yii\debug',
            'function_exists',
            ['posix_getpwuid'],
            false,
        );

        $module = $this->runCommand(
            [
                'probe/run',
                'alice',
            ],
        );
        $summary = $this->invoke($module->getLogTarget(), 'collectSummary');

        self::assertInstanceOf(
            RequestSummary::class,
            $summary,
            'Summary must be captured.',
        );
        self::assertSame(
            '',
            $summary->ip,
            "Missing 'posix' extension must leave the owner empty.",
        );
    }

    public function testCollectSummaryReportsExitCodeOneForAnUncaughtException(): void
    {
        $app = self::createConsoleApplication();

        $module = $this->runCommand(['probe/fail'], $app);

        $app
            ->getErrorHandler()
            ->exception = new RuntimeException(
                'Probe failed.',
            );

        $summary = $this->invoke($module->getLogTarget(), 'collectSummary');

        self::assertInstanceOf(
            RequestSummary::class,
            $summary,
            'Summary must be captured.',
        );
        self::assertSame(
            1,
            $summary->statusCode,
            'Uncaught exception must report exit code 1.',
        );
    }

    public function testExportPersistsARejectedCommandWithoutTheSecret(): void
    {
        $module = $this->runCommand(
            [
                'probe/run',
                'alice',
                'hunter2',
                '-s=hunter2',
                '--bogus=1',
            ],
        );

        $logTarget = $module->getLogTarget();

        $logTarget->export();

        $files = glob("{$this->dataPath}/*");

        self::assertIsArray(
            $files,
            'Data path must be listable.',
        );
        self::assertNotSame(
            [],
            $files,
            'Export must write the capture.',
        );

        foreach ($files as $file) {
            $content = file_get_contents($file);

            self::assertIsString(
                $content,
                "Stored file '{$file}' must be readable.",
            );
            self::assertStringNotContainsString(
                'hunter2',
                $content,
                "Stored file '{$file}' must not contain the secret.",
            );
        }

        self::assertSame(
            'php yii probe/run alice [redacted] -s=[redacted] --bogus=1',
            $logTarget->loadManifest()[$logTarget->tag]->url ?? null,
            'Manifest row must carry the redacted command line.',
        );
    }

    public function testExportPersistsTheCommandWithoutTheSecret(): void
    {
        $module = $this->runCommand(
            [
                'probe/run',
                'alice',
                '--secret',
                'hunter2',
                '-s=hunter2',
                'hunter2',
            ],
        );

        $logTarget = $module->getLogTarget();

        $logTarget->export();

        $files = glob("{$this->dataPath}/*");

        self::assertIsArray(
            $files,
            'Data path must be listable.',
        );
        self::assertNotSame(
            [],
            $files,
            'Export must write the capture.',
        );

        foreach ($files as $file) {
            $content = file_get_contents($file);

            self::assertIsString(
                $content,
                "Stored file '{$file}' must be readable.",
            );
            self::assertStringNotContainsString(
                'hunter2',
                $content,
                "Stored file '{$file}' must not contain the secret.",
            );
        }

        $entry = $logTarget->loadManifest()[$logTarget->tag] ?? null;

        self::assertSame(
            [
                'CONSOLE',
                'php yii probe/run alice --secret=[redacted] -s=[redacted] [redacted]',
                3,
            ],
            [
                $entry?->method,
                $entry?->url,
                $entry?->statusCode,
            ],
            'Manifest row must describe the command.',
        );

        $snapshot = $logTarget->loadSnapshot($logTarget->tag);

        self::assertNotNull(
            $snapshot,
            'Capture must be readable.',
        );
        self::assertSame(
            [],
            $snapshot->failures,
            'No panel must fail in a console capture.',
        );
        self::assertNotContains(
            'request',
            array_keys($snapshot->panels),
            'Request panel must not be captured.',
        );
        self::assertContains(
            'console',
            array_keys($snapshot->panels),
            'Console panel must be captured.',
        );
    }

    public function testWebDebuggerPresentsTheConsoleCapture(): void
    {
        $module = $this->runCommand(
            [
                'probe/run',
                'alice',
                '--label=nightly',
            ],
        );

        $logTarget = $module->getLogTarget();

        $logTarget->export();

        $this->mockWebApplication();

        $viewer = new Module('debug', null, ['dataPath' => $this->dataPath]);

        $viewer->logTarget = new LogTarget($viewer);

        self::assertNotNull(
            $viewer->getLogTarget()->loadTagToPanels($logTarget->tag),
            'Capture must load in the Web debugger.',
        );
        self::assertArrayNotHasKey(
            'request',
            $viewer->panels,
            'Request panel must be absent from a console capture.',
        );

        $panel = $viewer->panels['console'] ?? null;

        self::assertInstanceOf(
            ConsolePanel::class,
            $panel,
            'Console panel must be registered as a built-in.',
        );
        self::assertTrue(
            $panel->hasContent(),
            'Console panel must hold the capture.',
        );
        self::assertStringContainsString(
            'php yii probe/run alice --label=nightly',
            $panel->getDetail(),
            'Detail must show the command line.',
        );
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->dataPath = sys_get_temp_dir() . '/debug-console-' . uniqid();
    }

    protected function tearDown(): void
    {
        $files = glob("{$this->dataPath}/*");

        foreach ($files === false ? [] : $files as $file) {
            unlink($file);
        }

        if (is_dir($this->dataPath)) {
            rmdir($this->dataPath);
        }

        parent::tearDown();
    }

    /**
     * Bootstraps the module in a console application, begins the command and runs it as the entry script would.
     *
     * @param list<string> $params Command-line tokens after the program name.
     */
    private function runCommand(array $params, ConsoleApplication|null $app = null): Module
    {
        $app ??= self::createConsoleApplication();

        $module = new Module('debug', $app, ['dataPath' => $this->dataPath]);

        $app->setModule('debug', $module);
        $module->bootstrap($app);
        $app
            ->getRequest()
            ->setParams($params);
        $app->trigger(Application::EVENT_BEFORE_REQUEST);

        self::handleCommandLine($app, $params);

        return $module;
    }
}
