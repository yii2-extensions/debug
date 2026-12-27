<?php

declare(strict_types=1);

namespace yii\debug\tests\provider;

use stdClass;
use yii\debug\tests\support\stub\runtime\Facts;

/**
 * Data provider for {@see \yii\debug\tests\collectors\RuntimeCollectorTest} test cases.
 */
final class RuntimeCollectorProvider
{
    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidFacts(): iterable
    {
        yield 'callable array' => [
            [
                new Facts(),
                '__invoke',
            ],
        ];
        yield 'class without __invoke()' => [stdClass::class];
        yield 'function name' => ['phpversion'];
        yield 'missing class' => ['Acme\Missing'];
        yield 'number' => [7];
        yield 'object without __invoke()' => [new stdClass()];
    }

    /**
     * @return iterable<string, array{mixed, string, array{bool|null, bool|null, bool|null}}>
     */
    public static function opcodeCache(): iterable
    {
        yield 'disabled' => [
            false,
            '',
            [
                false,
                false,
                false,
            ],
        ];
        yield 'enabled' => [
            [
                'opcache_enabled' => true,
                'jit' => ['on' => false],
            ],
            '',
            [
                true,
                false,
                false,
            ],
        ];
        yield 'everything on' => [
            [
                'opcache_enabled' => true,
                'jit' => ['on' => true],
                'preload_statistics' => ['functions' => []],
            ],
            '',
            [
                true,
                true,
                true,
            ],
        ];
        yield 'file cache only' => [
            [
                'opcache_enabled' => false,
                'file_cache_only' => true,
            ],
            '',
            [
                true,
                false,
                false,
            ],
        ];
        yield 'restricted' => [
            false,
            '/srv/admin',
            [
                null,
                null,
                null,
            ],
        ];
        yield 'without JIT' => [
            ['opcache_enabled' => false],
            '/srv/admin',
            [
                false,
                false,
                false,
            ],
        ];
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function validFacts(): iterable
    {
        yield 'class name' => [Facts::class];
        yield 'closure' => [static fn(): array => ['name' => 'Acme']];
        yield 'configuration array' => [
            [
                'class' => Facts::class,
                'name' => 'Acme',
            ],
        ];
        yield 'callable object' => [new Facts()];
    }
}
