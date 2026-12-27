<?php

declare(strict_types=1);

namespace yii\debug\tests\service;

use PHPUnit\Framework\Attributes\Group;
use Yii;
use yii\debug\service\ServerRequestReader;
use yii\debug\tests\support\stub\request\{BridgeRequest, ServerRequest};
use yii\debug\tests\support\TestCase;

/**
 * Unit tests for {@see ServerRequestReader} reading the response status under classic and PSR-7 runtimes.
 */
#[Group('service')]
final class ServerRequestReaderTest extends TestCase
{
    public function testResponseStatusIsTheSentOneOfABoundRequest(): void
    {
        $this->mockBoundRequest();

        $response = Yii::$app->getResponse();

        $response->setStatusCode(404);

        $response->isSent = true;

        self::assertSame(
            404,
            ServerRequestReader::responseStatus(),
            'A sent response must keep its status.',
        );
    }

    public function testResponseStatusIsUnknownForABoundRequestThatNeverSentItsResponse(): void
    {
        $this->mockBoundRequest();

        self::assertSame(
            0,
            ServerRequestReader::responseStatus(),
            "The runtime answered on its own, so '200' must not be reported.",
        );
    }

    public function testResponseStatusReadsTheYiiResponseWithoutABoundRequest(): void
    {
        $this->mockWebApplication();

        Yii::$app->getResponse()->setStatusCode(202);

        self::assertSame(
            202,
            ServerRequestReader::responseStatus(),
            'PHP sends the status of the response in classic mode.',
        );
    }

    private function mockBoundRequest(): void
    {
        $this->mockWebApplication(
            [
                'components' => [
                    'request' => [
                        'class' => BridgeRequest::class,
                        'psr7Request' => new ServerRequest(),
                    ],
                ],
            ],
        );
    }
}
