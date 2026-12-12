<?php

declare(strict_types=1);

namespace yii\debug\tests\support\stub\command;

use RuntimeException;
use yii\console\Controller;

/**
 * Console controller fixture exposing plain, sensitive, aliased and flag options, the help option, and positional and
 * variadic actions.
 */
final class ProbeController extends Controller
{
    public string $apiToken = '';
    public $defaultAction = 'run';
    public bool $force = false;
    public string $label = '';
    public string $secret = '';
    public string $tenantKey = '';

    public function actionFail(): int
    {
        throw new RuntimeException('Probe failed.');
    }

    public function actionPush(string $target, string ...$token): int
    {
        return 0;
    }

    public function actionRun(string $name, string $password = ''): int
    {
        return 3;
    }

    /**
     * @return array<string, string>
     */
    public function optionAliases(): array
    {
        return [
            'f' => 'force',
            'h' => 'help',
            'l' => 'label',
            's' => 'secret',
        ];
    }

    /**
     * @return list<string>
     */
    public function options($actionID): array
    {
        return [
            'apiToken',
            'force',
            'help',
            'label',
            'secret',
            'tenantKey',
        ];
    }
}
