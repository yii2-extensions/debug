<?php

declare(strict_types=1);

namespace yii\debug\tests\support\stub\request;

/**
 * Stand-in for a PSR-7 server request, exposing the accessors of `Psr\Http\Message\ServerRequestInterface` that the
 * Request collector reads.
 *
 * The debugger does not depend on `psr/http-message`, so the double duplicates the accessor signatures instead of
 * implementing the interface.
 */
final readonly class ServerRequest
{
    /**
     * @param array<array-key, mixed> $cookieParams Cookie parameters, as `$_COOKIE` holds them.
     * @param array<array-key, mixed>|object|null $parsedBody Deserialized body parameters.
     * @param array<array-key, mixed> $queryParams Query string parameters.
     * @param array<array-key, mixed> $serverParams Server parameters, as `$_SERVER` holds them.
     * @param array<array-key, mixed> $uploadedFiles Normalized tree of uploaded files.
     */
    public function __construct(
        private array $cookieParams = [],
        private array|object|null $parsedBody = null,
        private array $queryParams = [],
        private array $serverParams = [],
        private array $uploadedFiles = [],
    ) {}

    /**
     * @return array<array-key, mixed>
     */
    public function getCookieParams(): array
    {
        return $this->cookieParams;
    }

    /**
     * @return array<array-key, mixed>|object|null
     */
    public function getParsedBody(): array|object|null
    {
        return $this->parsedBody;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getQueryParams(): array
    {
        return $this->queryParams;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getServerParams(): array
    {
        return $this->serverParams;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getUploadedFiles(): array
    {
        return $this->uploadedFiles;
    }
}
