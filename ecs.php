<?php

declare(strict_types=1);

use PhpCsFixer\Fixer\Whitespace\{HeredocIndentationFixer, NoExtraBlankLinesFixer};
use Symplify\CodingStandard\Fixer\Commenting\RemoveDeadVarThisFixer;

/** @var \Symplify\EasyCodingStandard\Configuration\ECSConfigBuilder $builder */
$builder = require __DIR__ . '/vendor/php-forge/coding-standard/src/ecs-83.php';

return $builder
    ->withPaths(
        [
            __DIR__ . '/benchmarks',
            __DIR__ . '/src',
            __DIR__ . '/tests',
        ],
    )
    ->withSkip(
        [
            __DIR__ . '/src/views',
            HeredocIndentationFixer::class,
            NoExtraBlankLinesFixer::class,
            RemoveDeadVarThisFixer::class => [__DIR__ . '/src/views'],
        ],
    );
