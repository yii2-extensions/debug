<?php

declare(strict_types=1);

namespace yii\debug\tests\support\stub\runtime;

/**
 * Runtime facts provider registered by class name or configuration array.
 */
final class Facts
{
    /**
     * Runtime name reported by the provider.
     */
    public string $name = 'Acme';

    /**
     * @return array{name: string}
     */
    public function __invoke(): array
    {
        return ['name' => $this->name];
    }
}
