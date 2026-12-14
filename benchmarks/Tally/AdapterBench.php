<?php

declare(strict_types=1);

namespace yii\debug\benchmarks\Tally;

use Tally\Attribute\{Before, DataProvider};
use Tally\ScratchDirectory;
use yii\debug\benchmarks\Corpus;

require_once dirname(__DIR__) . '/bootstrap.php';

final class AdapterBench
{
    private Corpus|null $corpus = null;

    public function __construct(private readonly ScratchDirectory $scratch) {}

    #[DataProvider('workloads')]
    public function benchAdapter(string $case): void
    {
        ($this->corpus ?? throw new \LogicException('Missing setup.'))->run();
    }

    #[Before]
    public function prepare(string $case): void
    {
        $this->corpus = new Corpus($case, $this->scratch->path());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function workloads(): iterable
    {
        foreach (Corpus::CASES as $case => $_) {
            yield $case => [$case];
        }
    }
}
