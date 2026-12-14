<?php

declare(strict_types=1);

namespace yii\debug\tests\collectors;

use Exception;
use PHPForge\Debug\Storage\{DebugArray, ExceptionSnapshot};
use PHPUnit\Framework\Attributes\Group;
use ReflectionMethod;
use yii\base\InvalidConfigException;
use yii\debug\collectors\Collector;
use yii\debug\exception\Message;
use yii\debug\{LogTarget, Module};
use yii\debug\tests\support\stub\LifecycleCollector;
use yii\debug\tests\support\TestCase;
use yii\log\Logger;

/**
 * Unit tests for the {@see \yii\debug\collectors\Collector} base class covering the idempotent lifecycle, the
 * log-message stringification, the text description of a logged exception chain, and the missing-log-target contract.
 */
#[Group('collector')]
final class CollectorTest extends TestCase
{
    public function testFormatThrowableListsSourceFramesAfterTheChain(): void
    {
        $cause = new ExceptionSnapshot('LogicException', 'cause', 0, '/app/cause.php', 3, [], 'LogicException', null);

        $exception = new ExceptionSnapshot(
            'RuntimeException',
            'outer',
            0,
            '/app/outer.php',
            9,
            [
                self::frame('/app/no-line.php', null),
                self::frame(null, 4),
                self::frame('/app/caller.php', 7),
            ],
            'RuntimeException',
            $cause,
        );

        self::assertSame(
            <<<'TEXT'
            RuntimeException: outer in /app/outer.php:9
            Caused by: LogicException: cause in /app/cause.php:3
            Stack trace:
            #2 /app/caller.php:7
            TEXT,
            $this->invokeStatic(Collector::class, 'formatThrowable', [$exception]),
            'Frames without a full source location must be left out, keeping the stack position of the others.',
        );
        self::assertSame(
            'LogicException: cause in /app/cause.php:3',
            $this->invokeStatic(Collector::class, 'formatThrowable', [$cause]),
            'An exception without frames must not announce a stack trace.',
        );
    }

    public function testGetLogMessagesDefaultLevelIsZero(): void
    {
        $levels = (new ReflectionMethod(Collector::class, 'getLogMessages'))->getParameters()[0]
            ?? self::fail('Expected the logger level parameter.');

        self::assertSame(
            0,
            $levels->getDefaultValue(),
            'The default logger level filter must keep every level.',
        );
    }

    public function testGetLogMessagesExportsArrayPayload(): void
    {
        $this->mockWebApplication();

        $module = new Module('debug');
        $logTarget = new LogTarget($module);

        $logTarget->messages = [[['a' => 1], Logger::LEVEL_INFO, 'app', 0.0, []]];

        $collector = new LifecycleCollector();

        $collector->module = $module;

        $messages = $this->invoke(
            $collector,
            'getLogMessages',
            [0],
        );

        self::assertIsArray(
            $messages,
            'Must return an array.',
        );

        $first = $messages[0] ?? self::fail('Expected the exported tuple.');

        self::assertIsArray(
            $first,
            'Filtered entry must be a log tuple.',
        );
        self::assertArrayHasKey(
            0,
            $first,
            'Filtered tuple must contain a payload.',
        );
        self::assertSame(
            <<<'TEXT'
            [
                'a' => 1,
            ]
            TEXT,
            $first[0],
            'Array payload must be exported once at the adapter boundary.',
        );
    }

    public function testGetLogMessagesPreservesLoggerMemory(): void
    {
        $this->mockWebApplication();

        $module = new Module('debug');
        $logTarget = new LogTarget($module);

        $logTarget->messages = [['hello', Logger::LEVEL_INFO, 'app', 0.0, [], 1024]];

        $collector = new LifecycleCollector();

        $collector->module = $module;

        $messages = $this->invoke(
            $collector,
            'getLogMessages',
        );

        self::assertIsArray(
            $messages,
            'Must return an array.',
        );

        $first = $messages[0] ?? self::fail('Expected the filtered tuple.');

        self::assertIsArray(
            $first,
            'Filtered entry must be a log tuple.',
        );
        self::assertSame(
            1024,
            $first[5] ?? null,
            'Logger memory must be read from index five.',
        );
    }

    public function testGetLogMessagesStringifiesThrowableFirstElement(): void
    {
        $this->mockWebApplication();

        $module = new Module('debug');
        $logTarget = new LogTarget($module);

        $logTarget->messages = [[new Exception('boom'), Logger::LEVEL_ERROR, 'app', 0.0, []]];

        $collector = new LifecycleCollector();

        $collector->module = $module;

        $messages = $this->invoke(
            $collector,
            'getLogMessages',
            [0, [], []],
        );

        self::assertIsArray(
            $messages,
            'Filtered messages must form a list of log entries.',
        );
        self::assertCount(
            1,
            $messages,
            'Single throwable message must round-trip into the filtered list.',
        );

        $first = $messages[0] ?? self::fail('Expected the stringified tuple.');

        self::assertIsArray(
            $first,
            'Filtered entry must be a log tuple.',
        );
        self::assertIsString(
            $first[0] ?? null,
            'Throwable first element must be cast to its string form.',
        );
        self::assertStringContainsString(
            'boom',
            $first[0],
            'Stringified throwable must retain its message text.',
        );
        self::assertSame(
            0,
            $first[5] ?? null,
            'Omitted logger memory must normalize to zero.',
        );
    }

    public function testStartupAndShutdownRunTheirHooksOnce(): void
    {
        $collector = new LifecycleCollector();

        $collector->startup();
        $collector->startup();

        self::assertSame(
            1,
            $collector->startCalls,
            'Repeated startup must run the start hook once.',
        );

        $collector->shutdown();
        $collector->shutdown();

        self::assertSame(
            1,
            $collector->stopCalls,
            'Repeated shutdown must run the stop hook once.',
        );
    }

    public function testThrowInvalidConfigExceptionWhenLogTargetIsMissing(): void
    {
        $collector = new LifecycleCollector();

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(
            Message::LOG_TARGET_NOT_INITIALIZED_FOR_READING->getMessage(),
        );

        $this->invoke($collector, 'getLogTarget');
    }

    /**
     * Builds one captured stack frame.
     *
     * @return array{
     *   namespace: string,
     *   short_class: string,
     *   class: string,
     *   type: string,
     *   function: string|null,
     *   file: string|null,
     *   line: int|null,
     *   args: DebugArray,
     * }
     */
    private static function frame(string|null $file, int|null $line): array
    {
        return [
            'namespace' => '',
            'short_class' => '',
            'class' => '',
            'type' => '',
            'function' => 'run',
            'file' => $file,
            'line' => $line,
            'args' => DebugArray::capture([]),
        ];
    }
}
