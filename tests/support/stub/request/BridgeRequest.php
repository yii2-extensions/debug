<?php

declare(strict_types=1);

namespace yii\debug\tests\support\stub\request;

use yii\base\InvalidConfigException;
use yii\web\Request;

/**
 * Stand-in for the `yii2-extensions/psr-bridge` request, which exposes the PSR-7 server request bound to it.
 *
 * Mirrors the bridge contract the collector relies on: {@see getPsr7Request()} throws {@see InvalidConfigException}
 * while no request is bound, as under a classic SAPI.
 */
final class BridgeRequest extends Request
{
    /**
     * Value returned as the bound PSR-7 server request, or `null` while none is bound.
     */
    public mixed $psr7Request = null;

    /**
     * Returns the bound PSR-7 server request.
     *
     * @throws InvalidConfigException when no PSR-7 server request is bound.
     */
    public function getPsr7Request(): mixed
    {
        return $this->psr7Request ?? throw new InvalidConfigException(
            'No PSR-7 server request is bound.',
        );
    }
}
