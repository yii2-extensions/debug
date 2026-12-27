<?php

declare(strict_types=1);

namespace yii\debug\tests\support\stub\runtime;

use RuntimeException;
use yii2\extensions\psrbridge\runtime\RuntimeInterface;

/**
 * Runtime description as the runner of a server registers it in the application.
 */
final class ServerRuntime implements RuntimeInterface
{
    /**
     * @param bool $worker Whether the server keeps the process between requests.
     * @param array<string, mixed>|null $details Details to report, or `null` to fail as an unreachable server does.
     */
    public function __construct(private readonly bool $worker = true, private readonly array|null $details = []) {}

    public function getDetails(): array
    {
        return $this->details ?? throw new RuntimeException('Pool not reachable.');
    }

    public function getName(): string
    {
        return 'Acme';
    }

    public function getVersion(): string|null
    {
        return $this->worker ? '1.2.0' : null;
    }

    public function getWorkerStats(): array
    {
        return ['requests' => 42, 'startedAt' => 1_787_529_640];
    }

    public function isWorker(): bool
    {
        return $this->worker;
    }
}
