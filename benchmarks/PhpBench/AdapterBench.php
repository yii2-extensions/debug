<?php

declare(strict_types=1);

namespace yii\debug\benchmarks\PhpBench;

use PhpBench\Attributes\{BeforeMethods, ParamProviders};
use yii\debug\benchmarks\Corpus;

final class AdapterBench
{
    private Corpus|null $corpus = null;

    #[BeforeMethods('prepare')]
    #[ParamProviders('workloads')]
    public function benchAdapter(): void
    {
        ($this->corpus ?? throw new \LogicException('Missing setup.'))->run();
    }

    /**
     * @param array{case: string} $params
     */
    public function prepare(array $params): void
    {
        $this->corpus = new Corpus($params['case']);
    }

    /**
     * @return iterable<string, array{case: string}>
     */
    public function workloads(): iterable
    {
        foreach (Corpus::CASES as $case => $_) {
            yield $case => ['case' => $case];
        }
    }
}
