<?php

declare(strict_types=1);

namespace yii\debug\collectors;

use Closure;
use PHPForge\Debug\Capture\CapturePolicy;
use PHPForge\Debug\CollectorInterface;
use PHPForge\Debug\Panel\Log\LogContext;
use PHPForge\Debug\Storage\{ExceptionSnapshot, PanelSnapshot};
use PHPForge\Debug\Panel\Console\ConsoleSnapshot;
use Stringable;
use Throwable;
use yii\base\InvalidConfigException;
use yii\debug\exception\Message;
use yii\debug\{LogTarget, Module};
use yii\helpers\VarDumper;
use yii\log\PsrMessage;

use function array_push;
use function implode;
use function is_int;
use function is_string;

/**
 * Base class for the Yii2 debug collectors.
 *
 * Owns the idempotent startup/shutdown lifecycle, the debug-module context, and the single encoding step that turns
 * the typed snapshot returned by {@see snapshot()} into the persisted payload; subclasses hook event subscription into
 * {@see start()} / {@see stop()} and read accumulated log messages through {@see getLogMessages()}.
 *
 * @phpstan-import-type LogTuple from \PHPForge\Debug\Panel\Log\LogSnapshot
 */
abstract class Collector implements CollectorInterface
{
    /**
     * Debug module supplying the log target and sibling collectors, assigned by the module on registration.
     */
    public Module|null $module = null;

    /**
     * Whether the collector has been started.
     */
    private bool $started = false;

    /**
     * Builds the typed snapshot for the current request.
     *
     * @return PanelSnapshot|null Typed payload, or `null` when the collector recorded nothing.
     */
    abstract protected function snapshot(): PanelSnapshot|null;

    /**
     * Encodes the typed snapshot built by the subclass into the payload persisted for the panel.
     *
     * @return array<string, mixed>|null Encoded panel payload; `null` when the collector recorded nothing.
     */
    final public function capture(): array|null
    {
        return $this->snapshot()?->jsonSerialize();
    }

    /**
     * Installs low-level instrumentation as soon as the module registers the collector, before the panels are built.
     *
     * {@see Module::initCollectors()} calls this hook while the debugger is still bootstrapping, so a subclass whose
     * data would otherwise miss the debugger's own bootstrap work (queries issued by a panel constructor, for
     * instance) can hook the framework here instead of waiting for {@see start()}. Implementations must be idempotent
     * and must not depend on the log target, which is wired later.
     *
     * The default implementation does nothing.
     */
    public function instrument(): void {}

    /**
     * Deactivates the collector once, releasing any subscription created by {@see start()}.
     */
    final public function shutdown(): void
    {
        if (!$this->started) {
            return;
        }

        $this->started = false;

        $this->stop();
    }

    /**
     * Activates the collector once at the start of the request lifecycle.
     */
    final public function startup(): void
    {
        if ($this->started) {
            return;
        }

        $this->started = true;

        $this->start();
    }

    /**
     * Returns the accumulated log messages, optionally filtered by level, category, and exclusion lists.
     *
     * A {@see PsrMessage} payload also yields its PSR-3 context at tuple index `6`, normalized and redacted through the
     * module capture policy. A `category` value identical to the tuple category is dropped because it already names the
     * row, as {@see \yii\log\PsrLogger} copies it there; any other `category` value stays in the context. Every other
     * payload yields `[]`.
     *
     * The default formatter keeps a string payload as written. A {@see Throwable} payload, which the Yii error handler
     * logs for an uncaught exception, is described as the Console panel stores an exception: the class and the message,
     * redacted through the module capture policy, of every exception in the chain, each with its origin, and the stack
     * frames as source locations, never the stack-trace text PHP renders with the call arguments.
     *
     * @param int $levels Bitmask of `yii\log\Logger::LEVEL_*` values; `0` keeps every level.
     * @param list<string> $categories Category patterns to include; empty keeps every category.
     * @param list<string> $except Category patterns to exclude.
     * @param Closure(mixed): string|null $formatter Custom payload formatter; defaults to the description above.
     *
     * @throws InvalidConfigException when the debug module log target is not initialized.
     *
     * @return list<LogTuple> Canonical string-based log messages in capture order.
     */
    protected function getLogMessages(
        int $levels = 0,
        array $categories = [],
        array $except = [],
        Closure|null $formatter = null,
    ): array {
        $target = $this->getLogTarget();

        $filteredMessages = LogTarget::filterMessages($target->messages, $levels, $categories, $except);

        $messages = [];

        $policy = $target->module->createCapturePolicy();

        $formatter ??= static fn(mixed $payload): string => self::formatLogMessage($payload, $policy);

        foreach ($filteredMessages as $message) {
            $payload = $message[0];

            $context = [];

            if ($payload instanceof PsrMessage) {
                $context = $payload->getContext();

                $context = LogContext::normalize(
                    $context,
                    $policy,
                    ($context['category'] ?? null) === $message[2] ? ['category'] : [],
                );
            }

            $messages[] = [
                $formatter($payload),
                $message[1],
                $message[2],
                $message[3],
                $message[4],
                $message[5] ?? 0,
                $context,
            ];
        }

        return $messages;
    }

    /**
     * Returns the initialized log target of the owning debug module.
     *
     * @throws InvalidConfigException when the debug module log target is not initialized.
     *
     * @return LogTarget Initialized log target.
     */
    protected function getLogTarget(): LogTarget
    {
        $logTarget = $this->module?->logTarget;

        if (!$logTarget instanceof LogTarget) {
            throw new InvalidConfigException(
                Message::LOG_TARGET_NOT_INITIALIZED_FOR_READING->getMessage(),
            );
        }

        return $logTarget;
    }

    /**
     * Returns whether the collector is active for the current request.
     *
     * @return bool `true` while the collector is active for the request; `false` otherwise.
     */
    protected function isStarted(): bool
    {
        return $this->started;
    }

    /**
     * Hook invoked once when the collector activates; subclasses subscribe to framework events here.
     */
    protected function start(): void {}

    /**
     * Hook invoked once when the collector deactivates; subclasses detach subscriptions and clear state here.
     */
    protected function stop(): void {}

    /**
     * Describes one exception of a chain by its class, its message and its origin.
     *
     * @param ExceptionSnapshot $exception Captured exception.
     *
     * @return string `Class: message in file:line`.
     */
    private static function describeThrowable(ExceptionSnapshot $exception): string
    {
        $origin = "{$exception->getFile()}:{$exception->getLine()}";

        return "{$exception->getClass()}: {$exception->getMessage()} in {$origin}";
    }

    /**
     * Converts a Yii log payload to the string consumed by shared snapshots and HTML renderers.
     *
     * @param mixed $message Raw log payload: a string, a {@see Throwable}, a {@see Stringable}, or any other value.
     * @param CapturePolicy $policy Policy redacting the messages of a {@see Throwable} payload.
     *
     * @return string Message text, exported when the payload is not stringable.
     */
    private static function formatLogMessage(mixed $message, CapturePolicy $policy): string
    {
        if (is_string($message)) {
            return $message;
        }

        if ($message instanceof Throwable) {
            return self::formatThrowable(ConsoleSnapshot::captureException($message, $policy));
        }

        return $message instanceof Stringable ? (string) $message : VarDumper::export($message);
    }

    /**
     * Describes a captured exception chain as text: one line per exception, outermost first, then the source locations
     * of the outermost exception's stack frames.
     *
     * Frames without a source location, such as calls made by PHP itself, are left out; the remaining frames keep their
     * position in the stack.
     *
     * @param ExceptionSnapshot $exception Captured exception with redacted messages.
     *
     * @return string Exception description.
     */
    private static function formatThrowable(ExceptionSnapshot $exception): string
    {
        $lines = [self::describeThrowable($exception)];

        for ($cause = $exception->getPrevious(); $cause !== null; $cause = $cause->getPrevious()) {
            $lines[] = 'Caused by: ' . self::describeThrowable($cause);
        }

        $frames = [];

        foreach ($exception->getTrace() as $index => $frame) {
            $file = $frame['file'] ?? null;
            $line = $frame['line'] ?? null;

            if (is_string($file) && is_int($line)) {
                $frames[] = "#{$index} {$file}:{$line}";
            }
        }

        if ($frames !== []) {
            array_push($lines, 'Stack trace:', ...$frames);
        }

        return implode("\n", $lines);
    }
}
