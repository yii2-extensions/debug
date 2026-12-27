<?php

declare(strict_types=1);

namespace yii\debug\tests\provider;

/**
 * Data provider for {@see \yii\debug\tests\actions\ErrorPageTest} test cases.
 */
final class ErrorPageProvider
{
    /**
     * @return array<string, array{string, array<string, mixed>, int, string, string}>
     */
    public static function rejectedRequests(): array
    {
        return [
            'compare with an unknown tag' => [
                'compare',
                [
                    'baseline' => 'gone',
                    'target' => 'gone',
                ],
                404,
                'Capture not found',
                "Unable to find debug data tagged with 'gone'.",
            ],
            'compare without two captures' => [
                'compare',
                [],
                404,
                'Not Found',
                'At least two captured requests are required for comparison.',
            ],
            'download of an unknown mail' => [
                'download-mail',
                ['file' => 'gone.eml'],
                404,
                'Not Found',
                'Mail file not found',
            ],
            'download without a file' => [
                'download-mail',
                [],
                400,
                'Bad Request',
                'Missing required parameters: file',
            ],
            'explain of an unknown query' => [
                'db-explain',
                [
                    'seq' => '9',
                    'tag' => 'kept',
                ],
                404,
                'Not Found',
                'Captured query not found.',
            ],
            'explain with a malformed sequence' => [
                'db-explain',
                [
                    'seq' => 'x',
                    'tag' => 'kept',
                ],
                400,
                'Bad Request',
                'The tag and the sequence number of a captured query are required.',
            ],
            'explain with an unknown tag' => [
                'db-explain',
                [
                    'seq' => '1',
                    'tag' => 'gone',
                ],
                404,
                'Capture not found',
                "Unable to find debug data tagged with 'gone'.",
            ],
            'history with a malformed filter' => [
                'index',
                ['Debug' => ['method' => ['GET']]],
                400,
                'Bad Request',
                "History filter 'method' must be a scalar value.",
            ],
            'job of an unknown capture' => [
                'queue-job',
                [
                    'seq' => '1',
                    'tag' => 'gone',
                ],
                404,
                'Capture not found',
                "Unable to find debug data tagged with 'gone'.",
            ],
            'job with a malformed sequence' => [
                'queue-job',
                [
                    'seq' => 'x',
                    'tag' => 'kept',
                ],
                400,
                'Bad Request',
                'Queue job sequence must be a non-negative integer.',
            ],
            'view of an unknown tag' => [
                'view',
                ['tag' => '<b>gone</b>'],
                404,
                'Capture not found',
                "Unable to find debug data tagged with '<b>gone</b>'.",
            ],
            'view with a list as panel' => [
                'view',
                [
                    'panel' => ['log'],
                    'tag' => 'kept',
                ],
                400,
                'Bad Request',
                'Invalid data received for parameter "panel".',
            ],
        ];
    }
}
