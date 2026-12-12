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
     * @return array<string, array{list<string>}>
     */
    public static function rejectedCommands(): array
    {
        return [
            'default action' => [['probe', 'alice', 'hunter2', '--bogus']],
            'route with surrounding slashes' => [['/probe/run/', 'alice', 'hunter2', '--bogus']],
            'unknown alias' => [['probe/run', 'alice', 'hunter2', '-z']],
            'unknown option' => [['probe/run', 'alice', 'hunter2', '--bogus=1']],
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
            'no token' => [[], 'help'],
            'route with options' => [['migrate/up', '--interactive=0'], 'migrate/up'],
            'route with surrounding slashes' => [['/migrate/up/'], 'migrate/up'],
            'slashes only' => [['/'], ''],
        ];
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function unrelatedControllers(): array
    {
        return [
            'controller of another route' => ['other'],
            'no active controller' => [null],
        ];
    }
}
