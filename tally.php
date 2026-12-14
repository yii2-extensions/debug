<?php

declare(strict_types=1);

use Tally\Configuration;

return Configuration::create()
    ->withPaths([__DIR__ . '/benchmarks/Tally'])
    ->withIniEntries([
        'opcache.enable=1',
        'opcache.enable_cli=1',
        'opcache.jit=off',
        'opcache.file_cache=',
        'opcache.file_cache_only=0',
        'opcache.file_update_protection=0',
    ]);
