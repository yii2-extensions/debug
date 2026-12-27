<?php

declare(strict_types=1);

namespace yii\debug\tests\support\stub\runtime;

use yii2\extensions\psrbridge\runtime\{RuntimeInterface, RuntimeLogoInterface};

/**
 * Runtime description of a server that has a logo.
 */
final class BrandedRuntime implements RuntimeInterface, RuntimeLogoInterface
{
    /**
     * Hostile markup, which must never reach a page as markup.
     */
    public const string LOGO = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';

    public function getDetails(): array
    {
        return [];
    }

    public function getLogo(): string
    {
        return self::LOGO;
    }

    public function getName(): string
    {
        return 'Branded';
    }

    public function getVersion(): string
    {
        return '3.1.0';
    }

    public function getWorkerStats(): array
    {
        return [];
    }

    public function isWorker(): bool
    {
        return false;
    }
}
