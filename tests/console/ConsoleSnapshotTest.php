<?php

declare(strict_types=1);

namespace yii\debug\tests\console;

use LogicException;
use PHPForge\Debug\Capture\CapturePolicy;
use PHPForge\Debug\Storage\HydrationException;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use yii\debug\panels\console\ConsoleSnapshot;
use yii\debug\tests\support\TestCase;

use function base64_encode;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * Unit tests for {@see ConsoleSnapshot} capturing, serializing, and hydrating one console run, with its exception
 * messages redacted.
 */
#[Group('console')]
final class ConsoleSnapshotTest extends TestCase
{
    public function testCaptureStoresInvalidUtf8AsBase64(): void
    {
        $binary = "\xff\xfe";

        $snapshot = ConsoleSnapshot::capture(
            $binary,
            $binary,
            $binary,
            [],
            [],
            0,
            null,
            $binary,
            new CapturePolicy(),
        );

        $expected = '(binary: base64 ' . base64_encode($binary) . ')';

        self::assertSame(
            [
                $expected,
                $expected,
                $expected,
                $expected,
            ],
            [
                $snapshot->command,
                $snapshot->commandLine,
                $snapshot->handler,
                $snapshot->workingDirectory,
            ],
            'Every string must be stored as valid UTF-8.',
        );
    }

    public function testExceptionIsStoredWithoutTheStackTraceText(): void
    {
        $payload = ConsoleSnapshot::capture(
            'app:import',
            'yii app:import --token=[redacted]',
            'App\\Command\\ImportCommand',
            [],
            [],
            1,
            self::rejected('hunter2'),
            '/app',
            new CapturePolicy(),
        )->jsonSerialize();

        $exception = ConsoleSnapshot::fromArray($payload)->exception;

        self::assertSame(
            [
                'RuntimeException: Import failed.',
                'LogicException: Root cause.',
            ],
            [
                (string) $exception,
                (string) $exception?->getPrevious(),
            ],
            'Every exception of the chain must keep only its class and message as text.',
        );
        self::assertStringNotContainsString(
            'hunter2',
            json_encode($payload, JSON_THROW_ON_ERROR),
            'A call argument must not be stored.',
        );
    }

    public function testExceptionMessagesAreRedactedWithThePolicy(): void
    {
        $payload = ConsoleSnapshot::capture(
            'app:import',
            'yii app:import',
            'App\\Command\\ImportCommand',
            [],
            [],
            1,
            new RuntimeException(
                'Import failed: project_private_value=abc, password=xyz',
                0,
                new LogicException('Root cause: project_private_value=def'),
            ),
            '/app',
            new CapturePolicy(['project_private_value']),
        )->jsonSerialize();

        $exception = ConsoleSnapshot::fromArray($payload)->exception;

        self::assertSame(
            [
                'Import failed: project_private_value=[redacted], password=[redacted]',
                'RuntimeException: Import failed: project_private_value=[redacted], password=[redacted]',
                'Root cause: project_private_value=[redacted]',
                'LogicException: Root cause: project_private_value=[redacted]',
            ],
            [
                $exception?->getMessage(),
                (string) $exception,
                $exception?->getPrevious()?->getMessage(),
                (string) $exception?->getPrevious(),
            ],
            'Policy and default keys must be redacted at every level of the chain.',
        );

        $json = json_encode($payload, JSON_THROW_ON_ERROR);

        self::assertStringNotContainsString(
            'abc',
            $json,
            'Outer secret must not be stored.',
        );
        self::assertStringNotContainsString(
            'def',
            $json,
            'Previous secret must not be stored.',
        );
    }

    public function testExceptionRoundTripsThroughJson(): void
    {
        $payload = ConsoleSnapshot::capture(
            'app:import',
            'yii app:import',
            'App\\Command\\ImportCommand',
            [],
            [],
            1,
            new RuntimeException('Import failed.', 7),
            '/app',
            new CapturePolicy(),
        )->jsonSerialize();

        $exception = ConsoleSnapshot::fromArray($payload)->exception;

        self::assertSame(
            ['RuntimeException', 'Import failed.', 7],
            [$exception?->getClass(), $exception?->getMessage(), $exception?->getCode()],
            'Exception must survive serialization.',
        );
    }

    public function testFieldsRoundTripThroughJson(): void
    {
        $payload = ConsoleSnapshot::capture(
            'app:import',
            'yii app:import users.csv --token=[redacted]',
            'App\\Command\\ImportCommand',
            [
                'file' => 'users.csv',
                'columns' => [
                    'id',
                    'email',
                ],
            ],
            [
                'token' => '[redacted]',
                'force' => true,
            ],
            0,
            null,
            '/app',
            new CapturePolicy(),
        )->jsonSerialize();

        $snapshot = ConsoleSnapshot::fromArray($payload);

        self::assertArrayHasKey(
            'exception',
            $payload,
            'The exception key must always be stored.',
        );
        self::assertNull(
            $payload['exception'],
            "A command without exception must store 'null'.",
        );
        self::assertSame(
            [
                'app:import',
                'yii app:import users.csv --token=[redacted]',
                'App\\Command\\ImportCommand',
                0,
                null,
                '/app',
            ],
            [
                $snapshot->command,
                $snapshot->commandLine,
                $snapshot->handler,
                $snapshot->exitCode,
                $snapshot->exception,
                $snapshot->workingDirectory,
            ],
            'Scalar fields must survive serialization.',
        );
        self::assertSame(
            [
                'file' => 'users.csv',
                'columns' => [
                    'id',
                    'email',
                ],
            ],
            $snapshot->arguments(),
            'Arguments must survive serialization.',
        );
        self::assertSame(
            ['token' => '[redacted]', 'force' => true],
            $snapshot->options(),
            'Options must survive serialization.',
        );
        self::assertSame(
            $payload,
            $snapshot->jsonSerialize(),
            'Serialization must be stable.',
        );
    }

    public function testNullHandlerIsKept(): void
    {
        $payload = ConsoleSnapshot::capture(
            'app:sync',
            'yii app:sync',
            null,
            [],
            [],
            0,
            null,
            '',
            new CapturePolicy(),
        )->jsonSerialize();
        $snapshot = ConsoleSnapshot::fromArray($payload);

        self::assertNull(
            $snapshot->handler,
            "A capture naming no handler must read as 'null'.",
        );
        self::assertSame(
            $payload,
            $snapshot->jsonSerialize(),
            "A 'null' handler must be stored again as 'null'.",
        );
    }

    public function testThrowHydrationExceptionForMalformedException(): void
    {
        $payload = ConsoleSnapshot::capture(
            'app:sync',
            'yii app:sync',
            'App\\Sync',
            [],
            [],
            0,
            null,
            '',
            new CapturePolicy(),
        )->jsonSerialize();

        $payload['exception'] = 'broken';

        $this->expectException(HydrationException::class);
        $this->expectExceptionMessage(
            "Invalid debug snapshot value at '\$.panels.console.exception': expected an object.",
        );

        ConsoleSnapshot::fromArray($payload);
    }

    public function testThrowHydrationExceptionForMissingField(): void
    {
        $payload = ConsoleSnapshot::capture(
            'app:sync',
            'yii app:sync',
            'App\\Sync',
            [],
            [],
            0,
            null,
            '',
            new CapturePolicy(),
        )->jsonSerialize();

        unset($payload['workingDirectory']);

        $this->expectException(HydrationException::class);
        $this->expectExceptionMessage(
            "Invalid debug snapshot value at '\$.panels.console.workingDirectory': expected a required field.",
        );

        ConsoleSnapshot::fromArray($payload);
    }

    /**
     * Throws from a call receiving the secret as an argument, which PHP writes into the stack-trace text.
     */
    private static function reject(string $secret): never
    {
        throw new RuntimeException(
            $secret === '' ? 'Missing secret.' : 'Import failed.',
            0,
            new LogicException('Root cause.'),
        );
    }

    private static function rejected(string $secret): RuntimeException
    {
        try {
            self::reject($secret);
        } catch (RuntimeException $exception) {
            return $exception;
        }
    }
}
