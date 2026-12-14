<?php

declare(strict_types=1);

use Tally\Attribute\DurationTolerance;
use Tally\Configuration;

return Configuration::create()
    ->withPaths([__DIR__ . '/benchmarks/Tally'])
    // The cases take from microseconds to tens of milliseconds, so a fixed share misreads the quick ones: a case below
    // 1 ms may differ by 0.5 ms, one from 1 ms by 10 % and one from 10 ms by 5 %, each at least what the range below
    // allows. Memory may differ by 30 %.
    ->withTolerance(
        new DurationTolerance(
            tolerances: [0 => 0.5, 1 => 0.1, 10 => 0.05],
            instructionsPerMillisecond: 5_800_000,
            cyclesPerMillisecond: 7_400_000,
            memory: 0.3,
        ),
    )
    ->withIniEntries([
        'opcache.enable=1',
        'opcache.enable_cli=1',
        'opcache.jit=off',
        'opcache.file_cache=',
        'opcache.file_cache_only=0',
        'opcache.file_update_protection=0',
    ]);
