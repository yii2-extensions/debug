<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\runtime;

/**
 * Stand-in for the runtime description of the optional `yii2-extensions/psr-bridge` package.
 */
interface RuntimeInterface
{
    /**
     * @return array<string, mixed> Sections and tables that only the server knows.
     */
    public function getDetails(): array;

    public function getName(): string;

    public function getVersion(): string|null;

    /**
     * @return array<string, mixed> Statistics of the worker.
     */
    public function getWorkerStats(): array;

    public function isWorker(): bool;
}
