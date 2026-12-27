<?php

declare(strict_types=1);

namespace yii\debug\service;

use Yii;
use yii\base\InvalidConfigException;

use function is_array;
use function is_object;
use function method_exists;

/**
 * Reads the request and the response status of a runtime that may hand over PSR-7 requests.
 */
final class ServerRequestReader
{
    /**
     * Returns the PSR-7 server request bound to the Yii request, or `null` when the request reads the superglobals.
     *
     * Detects the `getPsr7Request()` method instead of a class, so `yii2-extensions/psr-bridge` stays optional. The
     * bridge request throws {@see InvalidConfigException} while no request is bound, as under a classic SAPI.
     *
     * @param object $request Request component of the current application.
     *
     * @return object|null Bound PSR-7 server request, or `null` when none is bound.
     */
    public static function bound(object $request): object|null
    {
        if (!method_exists($request, 'getPsr7Request')) {
            return null;
        }

        try {
            $psr7Request = $request->getPsr7Request();
        } catch (InvalidConfigException) {
            return null;
        }

        return is_object($psr7Request) ? $psr7Request : null;
    }

    /**
     * Returns the status code the client received, or `0` when it is not known.
     *
     * A bound request whose response was never sent ended in the middle, for example through `exit()`: the runtime
     * answered on its own, and only its server or bridge knows with which status.
     *
     * @return int HTTP status code, or `0`, which the debugger shows as unknown.
     */
    public static function responseStatus(): int
    {
        $response = Yii::$app->getResponse();

        return $response->isSent || self::bound(Yii::$app->getRequest()) === null ? $response->getStatusCode() : 0;
    }

    /**
     * Returns the server parameters of the current request.
     *
     * A runtime that hands over PSR-7 requests may leave `$_SERVER` as the start of the worker filled it, so the
     * variable is read only when no request is bound.
     *
     * @param object|null $psr7Request Bound PSR-7 server request, or `null` when PHP fills the superglobals.
     *
     * @return array<array-key, mixed> Server parameters.
     */
    public static function serverParams(object|null $psr7Request): array
    {
        if ($psr7Request === null || !method_exists($psr7Request, 'getServerParams')) {
            return $_SERVER;
        }

        $server = $psr7Request->getServerParams();

        return is_array($server)
            ? $server
            : [];
    }
}
