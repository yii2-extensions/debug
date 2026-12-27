<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\runtime;

/**
 * Stand-in for the runtime logo of the optional `yii2-extensions/psr-bridge` package.
 */
interface RuntimeLogoInterface
{
    public function getLogo(): string;
}
