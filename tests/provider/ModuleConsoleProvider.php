<?php

declare(strict_types=1);

namespace yii\debug\tests\provider;

/**
 * Data provider for {@see \yii\debug\tests\module\ModuleConsoleTest} test cases.
 */
final class ModuleConsoleProvider
{
    /**
     * @return array<string, array{list<string>}>
     */
    public static function skippedRoutes(): array
    {
        return [
            'debugger route' => [['debug/index']],
            'debugger route with leading slash' => [['/debug/index']],
            'debugger root' => [['debug']],
            'default route' => [[]],
            'help' => [['help']],
            'help action' => [['help/index', 'migrate']],
            'help with leading slash' => [['/help']],
            'queue listener' => [['queue/listen', '--verbose']],
            'queue listener with surrounding slashes' => [['/queue/listen/', '--verbose']],
            'queue runner' => [['queue/run']],
            'serve' => [['serve', '--port=8080']],
            'serve action' => [['serve/index']],
        ];
    }
}
