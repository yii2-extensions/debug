<?php

declare(strict_types=1);

namespace yii\debug\tests\support\stub\command;

use yii\base\Action;

/**
 * Standalone action fixture receiving one positional argument through `run()`.
 */
final class TargetAction extends Action
{
    public function run(string $target): int
    {
        return 0;
    }
}
