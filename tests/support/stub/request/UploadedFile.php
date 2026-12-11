<?php

declare(strict_types=1);

namespace yii\debug\tests\support\stub\request;

use LogicException;

/**
 * Stand-in for a PSR-7 uploaded file, exposing the accessors of `Psr\Http\Message\UploadedFileInterface`.
 *
 * {@see getStream()} throws, so a capture that opens an upload stream fails the test.
 */
final readonly class UploadedFile
{
    public function __construct(
        private string|null $clientFilename,
        private string|null $clientMediaType,
        private int $error,
        private int|null $size,
    ) {}

    public function getClientFilename(): string|null
    {
        return $this->clientFilename;
    }

    public function getClientMediaType(): string|null
    {
        return $this->clientMediaType;
    }

    public function getError(): int
    {
        return $this->error;
    }

    public function getSize(): int|null
    {
        return $this->size;
    }

    /**
     * Rejects stream access: the Request collector describes uploads without reading them.
     *
     * @throws LogicException always.
     */
    public function getStream(): never
    {
        throw new LogicException(
            'The upload stream must not be opened.',
        );
    }
}
