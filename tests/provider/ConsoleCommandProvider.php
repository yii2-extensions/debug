<?php

declare(strict_types=1);

namespace yii\debug\tests\provider;

/**
 * Data provider for {@see \yii\debug\tests\console\ConsoleCommandTest} test cases.
 */
final class ConsoleCommandProvider
{
    /**
     * @return array<string, array{string}>
     */
    public static function actionsWithoutParameters(): array
    {
        return [
            'inline action without controller' => ['inline'],
            'standalone action without run()' => ['runless'],
        ];
    }

    /**
     * @return array<string, array{list<string>, string|null}>
     */
    public static function routes(): array
    {
        return [
            'end-of-options marker before route' => [['--', 'migrate/up'], 'migrate/up'],
            'invalid option name' => [['migrate/up', '--1x'], null],
            'no token' => [[], ''],
            'route with options' => [['migrate/up', '--interactive=0'], 'migrate/up'],
        ];
    }
}
