<?php

declare(strict_types=1);

namespace yii\debug\tests\support\stub\dispatcher;

use PHPForge\Debug\CollectorInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Collector that an application component takes as its PSR-14 dispatcher, recording nothing.
 */
final class DispatchingCollector implements CollectorInterface, EventDispatcherInterface
{
    public function capture(): array|null
    {
        return null;
    }

    public function dispatch(object $event): object
    {
        return $event;
    }

    public function id(): string
    {
        return 'app.example';
    }

    public function shutdown(): void {}

    public function startup(): void {}
}
