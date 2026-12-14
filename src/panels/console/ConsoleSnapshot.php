<?php

declare(strict_types=1);

namespace yii\debug\panels\console;

use PHPForge\Debug\Capture\CapturePolicy;
use PHPForge\Debug\Storage\{DebugArray, ExceptionSnapshot, HydrationException, Json, PanelSnapshot, Payload};
use SensitiveParameter;
use Throwable;

/**
 * Represents one captured console command: its identity, its redacted input, and how it ended.
 *
 * The capture never holds the process environment, the server variables, or the command output.
 */
final readonly class ConsoleSnapshot implements PanelSnapshot
{
    /**
     * Creates the snapshot from already captured values.
     *
     * @param string $command Name or route of the command that ran.
     * @param string $commandLine Redacted command line, the same text the History grid shows.
     * @param string|null $handler Controller method or class handling the command, or `null` when the capture names
     * none.
     * @param DebugArray $arguments Redacted arguments keyed by name.
     * @param DebugArray $options Redacted options keyed by name.
     * @param int $exitCode Exit code the command returned.
     * @param ExceptionSnapshot|null $exception Exception that ended the command, or `null` when there was none.
     * @param string $workingDirectory Directory the command ran in, or `''` when it could not be read.
     */
    public function __construct(
        public string $command,
        public string $commandLine,
        public string|null $handler,
        private DebugArray $arguments,
        private DebugArray $options,
        public int $exitCode,
        public ExceptionSnapshot|null $exception,
        public string $workingDirectory,
    ) {}

    /**
     * Returns the redacted arguments as display-safe values.
     *
     * @return array<array-key, mixed> Arguments keyed by name.
     */
    public function arguments(): array
    {
        return $this->arguments->values();
    }

    /**
     * Captures the command values in a JSON-safe snapshot.
     *
     * Strings that are not valid UTF-8 are stored as their base64 representation. The exception keeps its class,
     * message, origin, and stack frames, but not the stack-trace text PHP renders, because that text repeats the
     * arguments of every call, such as a secret passed as a positional argument. The message of every exception in
     * the chain is redacted with `$policy` on top of the default redaction.
     *
     * @param string $command Name or route of the command that ran.
     * @param string $commandLine Redacted command line.
     * @param string|null $handler Controller method or class handling the command, or `null` when there is none.
     * @param array<array-key, mixed> $arguments Redacted arguments keyed by name.
     * @param array<array-key, mixed> $options Redacted options keyed by name.
     * @param int $exitCode Exit code the command returned.
     * @param Throwable|null $exception Exception that ended the command, or `null` when there was none.
     * @param string $workingDirectory Directory the command ran in.
     * @param CapturePolicy $policy Policy redacting the sensitive assignments in the exception messages.
     *
     * @return self Snapshot holding the captured values.
     */
    public static function capture(
        string $command,
        string $commandLine,
        string|null $handler,
        #[SensitiveParameter]
        array $arguments,
        #[SensitiveParameter]
        array $options,
        int $exitCode,
        #[SensitiveParameter]
        Throwable|null $exception,
        string $workingDirectory,
        CapturePolicy $policy,
    ): self {
        return new self(
            Json::safeString($command),
            Json::safeString($commandLine),
            $handler === null ? null : Json::safeString($handler),
            DebugArray::capture($arguments),
            DebugArray::capture($options),
            $exitCode,
            $exception === null ? null : self::captureException($exception, $policy),
            Json::safeString($workingDirectory),
        );
    }

    /**
     * Captures an exception and its previous chain without the stack-trace text PHP renders.
     *
     * Each exception of the chain keeps its class, origin and stack frames without arguments; its message is redacted
     * with `$policy`, and its text is its class and that message alone. The Logs panel formats a logged exception from
     * the same representation.
     *
     * @param Throwable $exception Exception to capture.
     * @param CapturePolicy $policy Policy redacting the sensitive assignments in the messages.
     *
     * @return ExceptionSnapshot Exception whose text is its class and redacted message alone.
     */
    public static function captureException(
        #[SensitiveParameter]
        Throwable $exception,
        CapturePolicy $policy,
    ): ExceptionSnapshot {
        return ExceptionSnapshot::fromArray(
            self::withoutTraceText(ExceptionSnapshot::fromThrowable($exception), $policy),
        );
    }

    /**
     * Hydrates the snapshot from decoded JSON data.
     *
     * @param mixed $data Decoded Console panel payload.
     * @param string $path Payload path used in hydration errors.
     *
     * @throws HydrationException when the payload does not match the snapshot schema.
     *
     * @return self Hydrated snapshot.
     */
    public static function fromArray(mixed $data, string $path = '$.panels.console'): self
    {
        $payload = Payload::object($data, $path)
            ->shape(
                [
                    'command',
                    'commandLine',
                    'handler',
                    'arguments',
                    'options',
                    'exitCode',
                    'exception',
                    'workingDirectory',
                ],
            );

        $exception = $payload->raw('exception');

        return new self(
            $payload->string('command'),
            $payload->string('commandLine'),
            $payload->nullableString('handler'),
            $payload->debugArray('arguments'),
            $payload->debugArray('options'),
            $payload->int('exitCode'),
            $exception === null ? null : ExceptionSnapshot::fromArray($exception, "{$path}.exception"),
            $payload->string('workingDirectory'),
        );
    }

    /**
     * Returns the snapshot for JSON serialization; `exception` is `null` when the command threw none.
     *
     * @return array<string, mixed> Serialized snapshot fields.
     */
    public function jsonSerialize(): array
    {
        return [
            'command' => $this->command,
            'commandLine' => $this->commandLine,
            'handler' => $this->handler,
            'arguments' => $this->arguments->jsonSerialize(),
            'options' => $this->options->jsonSerialize(),
            'exitCode' => $this->exitCode,
            'exception' => $this->exception?->jsonSerialize(),
            'workingDirectory' => $this->workingDirectory,
        ];
    }

    /**
     * Returns the redacted options as display-safe values.
     *
     * @return array<array-key, mixed> Options keyed by name.
     */
    public function options(): array
    {
        return $this->options->values();
    }


    /**
     * Serializes an exception snapshot, redacting the message of every exception in the chain and replacing its text
     * by its class and that message.
     *
     * @param ExceptionSnapshot $exception Captured exception.
     * @param CapturePolicy $policy Policy redacting the sensitive assignments in the messages.
     *
     * @return array<string, mixed> Serialized exception chain.
     */
    private static function withoutTraceText(ExceptionSnapshot $exception, CapturePolicy $policy): array
    {
        $message = $policy->redactText($exception->getMessage());
        $previous = $exception->getPrevious();

        return [
            ...$exception->jsonSerialize(),
            'message' => $message,
            'toString' => "{$exception->getClass()}: {$message}",
            'previous' => $previous === null ? null : self::withoutTraceText($previous, $policy),
        ];
    }
}
