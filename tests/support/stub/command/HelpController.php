<?php

declare(strict_types=1);

namespace yii\debug\tests\support\stub\command;

use yii\console\Controller;

/**
 * Console controller fixture standing in for the built-in help command, so a command run with `--help` prints nothing.
 */
final class HelpController extends Controller
{
    public function actionIndex(string $command = ''): int
    {
        return 0;
    }
}
