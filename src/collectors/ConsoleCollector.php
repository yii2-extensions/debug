<?php

declare(strict_types=1);

namespace yii\debug\collectors;

use PHPForge\Debug\Capture\CapturePolicy;
use PHPForge\Debug\Helper\Coerce;
use Yii;
use yii\console\Request;
use yii\debug\ConsoleCommand;
use PHPForge\Debug\Panel\Console\{ConsoleMessage, ConsoleSnapshot};

use function getcwd;

/**
 * Captures the console command the application ran for the Console panel.
 *
 * Records the command line, arguments and options as {@see ConsoleCommand} reads them, so their sensitive values are
 * redacted with the module capture policy. The uncaught exception is stored without the stack-trace text PHP renders,
 * which repeats the arguments of every call, and the module capture policy redacts the message of every exception in
 * its chain. The process environment, `$_SERVER` and the command output are never captured.
 */
class ConsoleCollector extends Collector
{
    /**
     * Capture policy applied to the persisted payload, created on first use.
     */
    private CapturePolicy|null $capturePolicy = null;

    /**
     * Returns the stable ID pairing this collector with the Console panel.
     *
     * @return string Stable collector ID.
     */
    public function id(): string
    {
        return ConsoleMessage::ID->value;
    }

    /**
     * Snapshots the command, its handler, arguments, options, exit code, uncaught exception and working directory.
     *
     * @return ConsoleSnapshot|null Captured command; `null` when the collector never started or the application
     * handles no console request.
     */
    protected function snapshot(): ConsoleSnapshot|null
    {
        $request = Yii::$app->get('request');

        if (!$this->isStarted() || !$request instanceof Request) {
            return null;
        }

        $policy = $this->capturePolicy();

        $command = ConsoleCommand::read($request, $policy);

        return ConsoleSnapshot::capture(
            $command->command,
            $command->commandLine,
            $command->handler,
            $command->arguments,
            $command->options,
            $command->exitCode,
            $command->exception,
            Coerce::string(getcwd()),
            $policy,
        );
    }

    /**
     * Returns the shared default policy used for the persisted command values.
     *
     * @return CapturePolicy Policy deciding which values are persisted and which are redacted.
     */
    private function capturePolicy(): CapturePolicy
    {
        return $this->capturePolicy ??= $this->module?->createCapturePolicy() ?? new CapturePolicy();
    }
}
