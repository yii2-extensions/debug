<?php

declare(strict_types=1);

namespace yii\debug\collectors;

use PHPForge\Debug\Capture\CapturePolicy;
use PHPForge\Debug\Panel\Request\{RequestMessage, RequestSnapshot};
use Yii;
use yii\base\{InlineAction, InvalidConfigException};
use yii\helpers\ArrayHelper;
use yii\web\{Request, Session};

use function array_key_exists;
use function count;
use function in_array;
use function is_array;
use function is_object;
use function is_string;
use function method_exists;

/**
 * Captures the HTTP request and response state for the Request panel.
 *
 * A long-lived worker does not refill the PHP superglobals or `headers_list()` for each request. When the Yii request
 * exposes a bound PSR-7 server request through `getPsr7Request()`, as the `yii2-extensions/psr-bridge` request does
 * under RoadRunner or FrankenPHP worker mode, the collector reads the request variables from that request and the
 * response headers from the Yii response instead.
 */
class RequestCollector extends Collector
{
    /**
     * @var array<int, string> Variable names whose values should be replaced with `$censorString` in the captured
     * snapshot.
     */
    public array $censoredVariableNames = [];
    /**
     * Replacement value emitted for variables listed in {@see $censoredVariableNames}.
     */
    public string $censorString = '****';
    /**
     * @var array<int, string> PHP predefined variables that the collector may surface.
     *
     * Each variable is read from `$GLOBALS`; a missing or empty one is captured as `[]`. With a bound PSR-7 server
     * request, `_COOKIE`, `_FILES`, `_GET`, `_POST` and `_SERVER` come from that request: its cookie, uploaded-file,
     * query, parsed-body and server parameters. `_FILES` keeps the `$_FILES` layout without `tmp_name` and
     * `full_path`, and a parsed body that is not an array yields an empty `_POST`.
     */
    public array $displayVars = [
        '_COOKIE',
        '_FILES',
        '_GET',
        '_POST',
        '_SERVER',
        '_SESSION',
    ];

    /**
     * Capture policy applied to the persisted payload, created on first use.
     */
    private CapturePolicy|null $capturePolicy = null;

    /**
     * Returns the stable ID pairing this collector with the Request panel.
     *
     * @return string Stable collector ID.
     */
    public function id(): string
    {
        return 'request';
    }

    /**
     * Replaces the values of any {@see $censoredVariableNames} entries with {@see $censorString}, returning the
     * sanitized top-level data.
     *
     * Also masks `requestBody.Raw` whenever a `requestBody.*` key is censored, so the verbatim payload does not leak
     * the censored field by accident.
     *
     * @param array<string, mixed> $data Captured request payload.
     *
     * @return array<string, mixed> Sanitized payload with masked values.
     */
    protected function censorArray(array $data): array
    {
        foreach ($this->censoredVariableNames as $var) {
            $key = ltrim($var, '_');

            if (ArrayHelper::getValue($data, $key) !== null) {
                ArrayHelper::setValue($data, $key, $this->censorString);

                if (str_starts_with($key, 'requestBody')) {
                    ArrayHelper::setValue($data, 'requestBody.Raw', $this->censorString);
                }
            }
        }

        return self::normalizeTopLevelData($data);
    }

    /**
     * Returns the active flash messages without deleting them or touching the deletion counters.
     *
     * Reads an active session. With a bound PSR-7 server request, the bridge closes the session while it converts the
     * response, before the capture runs; the flash messages are then read from the `$_SESSION` values the closed
     * session keeps until the next request resets them.
     *
     * @return array<int|string, mixed> Flash messages keyed by their session flash name.
     */
    protected function getFlashes(): array
    {
        $session = Yii::$app->get('session', false);

        if (!$session instanceof Session) {
            return [];
        }

        if ($session->getIsActive()) {
            $counters = $session->get($session->flashParam, []);
        } elseif (self::psr7Request(Yii::$app->getRequest()) !== null) {
            $counters = $_SESSION[$session->flashParam] ?? [];
        } else {
            return [];
        }

        if (!is_array($counters)) {
            return [];
        }

        $sessionData = $_SESSION ?? [];
        $flashes = [];

        foreach (array_keys($counters) as $key) {
            if (array_key_exists($key, $sessionData)) {
                $flashes[$key] = $sessionData[$key];
            }
        }

        return $flashes;
    }

    /**
     * Aggregates a raw response-header list into a name → value map, merging duplicates into arrays and masking entries
     * whose name appears in {@see $censoredVariableNames}.
     *
     * @param array<int, string> $rawHeaders Header lines in `Name: value` form, as returned by `headers_list()`; bare
     * strings without a colon are kept verbatim at int-keyed slots.
     *
     * @return array<int|string, array<int, string>|string> Aggregated header map with masked values.
     */
    protected function normalizeResponseHeaders(array $rawHeaders): array
    {
        $responseHeaders = [];
        $hasCensorList = $this->censoredVariableNames !== [];

        foreach ($rawHeaders as $header) {
            if (($pos = strpos($header, ':')) !== false) {
                $name = substr($header, 0, $pos);

                if ($hasCensorList && in_array($name, $this->censoredVariableNames, true)) {
                    $value = $this->censorString;
                } else {
                    $value = trim(substr($header, $pos + 1));
                }

                if (isset($responseHeaders[$name])) {
                    if (!is_array($responseHeaders[$name])) {
                        $responseHeaders[$name] = [$responseHeaders[$name], $value];
                    } else {
                        $responseHeaders[$name][] = $value;
                    }
                } else {
                    $responseHeaders[$name] = $value;
                }
            } else {
                $responseHeaders[] = $header;
            }
        }

        return $responseHeaders;
    }

    /**
     * Snapshots the request/response state: action, route, headers, body, status code, flash messages, and the
     * configured request variables.
     *
     * Header names listed in {@see $censoredVariableNames} are emitted with {@see $censorString} instead of their real
     * value; the same masking is applied to top-level keys in the captured payload via {@see censorArray()}.
     *
     * @return RequestSnapshot|null Captured request payload; `null` when the collector never started or the
     * application handles no web request.
     */
    protected function snapshot(): RequestSnapshot|null
    {
        if (!$this->isStarted() || !Yii::$app->get('request') instanceof Request) {
            return null;
        }

        $request = Yii::$app->getRequest();

        $psr7Request = self::psr7Request($request);

        $headers = $request->getHeaders();

        $requestHeaders = [];

        $hasCensorList = $this->censoredVariableNames !== [];

        foreach ($headers as $name => $value) {
            if ($hasCensorList && in_array($name, $this->censoredVariableNames, true)) {
                $value = $this->censorString;
            }

            if (is_array($value) && count($value) === 1) {
                $requestHeaders[$name] = current($value);
            } else {
                $requestHeaders[$name] = $value;
            }
        }

        $responseHeaders = $this->normalizeResponseHeaders(
            $psr7Request === null ? headers_list() : self::responseHeaderLines(),
        );

        $requestedAction = Yii::$app->requestedAction;

        if ($requestedAction === null) {
            $action = null;
        } elseif ($requestedAction instanceof InlineAction && $requestedAction->controller !== null) {
            $action = $requestedAction->controller::class . '::' . $requestedAction->actionMethod . '()';
        } else {
            $action = $requestedAction::class . '::run()';
        }

        $rawBody = $request->getRawBody();
        $requestBody = $rawBody === '' ? [] : $this->capturePolicy()->redactBody($rawBody, $request->getBodyParams());

        $data = [
            'action' => $action,
            'actionParams' => Yii::$app->requestedParams,
            'flashes' => $this->getFlashes(),
            'general' => [
                'isAjax' => $request->getIsAjax(),
                'isFlash' => $request->getIsFlash(),
                'isPjax' => $request->getIsPjax(),
                'isSecureConnection' => $request->getIsSecureConnection(),
                'method' => $request->getMethod(),
            ],
            'requestBody' => $requestBody === [] ? [] : [
                RequestMessage::CONTENT_TYPE->value => $request->getContentType(),
                RequestMessage::DECODED->value => $requestBody['decoded'],
                'Raw' => $requestBody['raw'],
            ],
            'requestHeaders' => $requestHeaders,
            'responseHeaders' => $responseHeaders,
            'route' => $requestedAction !== null ? $requestedAction->getUniqueId() : Yii::$app->requestedRoute,
            'statusCode' => Yii::$app->getResponse()->getStatusCode(),
        ];

        foreach ($this->displayVars as $name) {
            $data[trim($name, '_')] = self::normalizeGlobalValue(
                $psr7Request === null ? $GLOBALS[$name] ?? null : self::psr7Variable($psr7Request, $name),
            );
        }

        return RequestSnapshot::capture($this->applyConfiguredCensors($this->capturePolicy()->redact($data)));
    }

    /**
     * Reapplies explicitly configured markers after the mandatory default policy has sanitized the payload.
     *
     * @param array<string, mixed> $data Default-sanitized request payload.
     *
     * @return array<string, mixed> Sanitized payload retaining the configured censor marker.
     */
    private function applyConfiguredCensors(array $data): array
    {
        $data = $this->censorArray($data);

        foreach (['requestHeaders', 'responseHeaders'] as $section) {
            if (!is_array($data[$section] ?? null)) {
                continue;
            }

            foreach ($this->censoredVariableNames as $name) {
                if (array_key_exists($name, $data[$section])) {
                    $data[$section][$name] = $this->censorString;
                }
            }
        }

        return $data;
    }

    /**
     * Returns the shared default policy used for all persistent request data.
     *
     * @return CapturePolicy Policy deciding which values are persisted and which are redacted.
     */
    private function capturePolicy(): CapturePolicy
    {
        return $this->capturePolicy ??= $this->module?->createCapturePolicy() ?? new CapturePolicy();
    }

    /**
     * Collapses every "empty" superglobal value (`null`, `false`, `''`, `[]`, `0`, `'0'`) to `[]`, so the renderer
     * always sees an iterable shape.
     *
     * @param mixed $value Raw superglobal value.
     *
     * @return mixed Value unchanged, or `[]` when it is considered empty.
     */
    private static function normalizeGlobalValue(mixed $value): mixed
    {
        if ($value === null || $value === false || $value === '' || $value === [] || $value === 0 || $value === '0') {
            return [];
        }

        return $value;
    }

    /**
     * Narrows the captured payload to string-keyed entries only, dropping any int-keyed leftovers introduced by
     * {@see ArrayHelper::setValue()} edge cases.
     *
     * @param array<int|string, mixed> $data Captured payload.
     *
     * @return array<string, mixed> Payload restricted to string keys.
     */
    private static function normalizeTopLevelData(array $data): array
    {
        $normalized = [];

        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }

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
    private static function psr7Request(object $request): object|null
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
     * Reads one predefined variable from the bound PSR-7 server request.
     *
     * A variable the request does not provide, such as `_SESSION`, is read from `$GLOBALS`.
     *
     * @param object $psr7Request Bound PSR-7 server request.
     * @param string $name Predefined variable name, such as `_GET`.
     *
     * @return mixed Variable value; `null` when it does not exist.
     */
    private static function psr7Variable(object $psr7Request, string $name): mixed
    {
        if ($name === '_COOKIE' && method_exists($psr7Request, 'getCookieParams')) {
            return $psr7Request->getCookieParams();
        }

        if ($name === '_FILES' && method_exists($psr7Request, 'getUploadedFiles')) {
            return self::uploadedFiles($psr7Request->getUploadedFiles());
        }

        if ($name === '_GET' && method_exists($psr7Request, 'getQueryParams')) {
            return $psr7Request->getQueryParams();
        }

        if ($name === '_POST' && method_exists($psr7Request, 'getParsedBody')) {
            $parsedBody = $psr7Request->getParsedBody();

            return is_array($parsedBody) ? $parsedBody : [];
        }

        if ($name === '_SERVER' && method_exists($psr7Request, 'getServerParams')) {
            return $psr7Request->getServerParams();
        }

        return $GLOBALS[$name] ?? null;
    }

    /**
     * Returns the headers of the Yii response as `Name: value` lines, named as {@see \yii\web\Response} sends them.
     *
     * Cookies, which the bridge emits as `Set-Cookie` headers, and headers PHP adds itself are not part of the list.
     *
     * @return list<string> Header lines in `Name: value` form.
     */
    private static function responseHeaderLines(): array
    {
        $lines = [];

        foreach (Yii::$app->getResponse()->getHeaders() as $name => $values) {
            $name = str_replace(' ', '-', ucwords(str_replace('-', ' ', $name)));

            foreach ($values as $value) {
                $lines[] = "{$name}: {$value}";
            }
        }

        return $lines;
    }

    /**
     * Describes a PSR-7 uploaded-file tree in the `$_FILES` layout, without opening an upload stream.
     *
     * Each field yields `name`, `type`, `error` and `size`; for a nested field such as `docs[]` or `form[avatar]`,
     * each key holds the nested tree of that attribute, as PHP builds `$_FILES`. PSR-7 exposes the temporary path only
     * through the stream and has no full client path, so `tmp_name` and `full_path` are omitted.
     *
     * @param mixed $uploadedFiles PSR-7 uploaded-file tree.
     *
     * @return array<array-key, array<string, mixed>> Upload description keyed by field name.
     */
    private static function uploadedFiles(mixed $uploadedFiles): array
    {
        $files = [];

        foreach (is_array($uploadedFiles) ? $uploadedFiles : [] as $field => $file) {
            foreach (['name', 'type', 'error', 'size'] as $attribute) {
                $files[$field][$attribute] = self::uploadedFileValue($file, $attribute);
            }
        }

        return $files;
    }

    /**
     * Returns one attribute of a PSR-7 uploaded file, or the tree of that attribute for a nested array of files.
     *
     * @param mixed $file Uploaded file, or a nested array of uploaded files.
     * @param string $attribute `$_FILES` attribute: `name`, `type`, `error` or `size`.
     *
     * @return mixed Attribute value, or a nested array of values; `null` when the file does not provide it.
     */
    private static function uploadedFileValue(mixed $file, string $attribute): mixed
    {
        if (is_array($file)) {
            $values = [];

            foreach ($file as $key => $nested) {
                $values[$key] = self::uploadedFileValue($nested, $attribute);
            }

            return $values;
        }

        if (!is_object($file)) {
            return null;
        }

        return match ($attribute) {
            'name' => method_exists($file, 'getClientFilename') ? $file->getClientFilename() : null,
            'type' => method_exists($file, 'getClientMediaType') ? $file->getClientMediaType() : null,
            'error' => method_exists($file, 'getError') ? $file->getError() : null,
            default => method_exists($file, 'getSize') ? $file->getSize() : null,
        };
    }
}
