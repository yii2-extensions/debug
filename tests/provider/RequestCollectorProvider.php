<?php

declare(strict_types=1);

namespace yii\debug\tests\provider;

use stdClass;
use yii\debug\tests\collectors\RequestCollectorTest;
use yii\debug\tests\support\stub\request\BridgeRequest;

/**
 * Data provider for {@see RequestCollectorTest} test cases.
 */
final class RequestCollectorProvider
{
    /**
     * @return iterable<string, array{0: object|null}>
     */
    public static function nonArrayParsedBodies(): iterable
    {
        $object = new stdClass();

        $object->f = 'post-marker';

        yield 'absent body' => [null];
        yield 'object body' => [$object];
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function unboundRequests(): iterable
    {
        yield 'Yii request' => [[]];
        yield 'bridge request without a bound request' => [['class' => BridgeRequest::class]];
        yield 'bridge request returning a non-object' => [
            [
                'class' => BridgeRequest::class,
                'psr7Request' => 'not-a-request',
            ],
        ];
    }
}
