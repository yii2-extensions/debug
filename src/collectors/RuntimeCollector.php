<?php

declare(strict_types=1);

namespace yii\debug\collectors;

use PHPForge\Debug\Capture\CapturePolicy;
use PHPForge\Debug\Helper\{Coerce, SensitiveDataRedactor};
use PHPForge\Debug\Panel\Runtime\{RuntimeReport, RuntimeSnapshot};
use Yii;
use yii\base\InvalidConfigException;
use yii\debug\{ComponentResolver, Module};
use yii\debug\exception\Message;
use yii\debug\service\ServerRequestReader;
use yii\web\Request;
use yii2\extensions\psrbridge\runtime\{RuntimeInterface, RuntimeLogoInterface};

use function getenv;
use function is_array;
use function is_callable;
use function is_object;
use function is_string;
use function method_exists;
use function str_starts_with;

use const PHP_SAPI;
use const PHP_VERSION;
use const ZEND_THREAD_SAFE;

/**
 * Captures the PHP runtime serving the request for the Runtime panel.
 *
 * PHP itself describes every runtime: the server API, the process, its memory, the opcode cache, and the PHP-FPM pool
 * when `fpm_get_status()` exists. The rest comes from two sources, whose arrays {@see RuntimeReport} describes:
 *
 * - The `runtime` component, when it implements the `RuntimeInterface` of the optional `yii2-extensions/psr-bridge`
 *   package, describes the server, its mode, its logo and the statistics of the worker.
 * - {@see Module::$runtimeFacts} lists callable providers of the application.
 *
 * Of the server variables only `SERVER_SOFTWARE` and `SERVER_PROTOCOL` are stored, and of the environment only the
 * names listed in {@see Module::$runtimeEnvironment}.
 */
class RuntimeCollector extends Collector
{
    /**
     * PHP-FPM pool values kept, with their labels. The other entries of `fpm_get_status()` are left out because
     * `procs` repeats the URI, the query string, and the user of requests other clients sent.
     */
    private const array FPM_POOL = [
        'pool' => 'Pool',
        'process-manager' => 'Process manager',
        'start-since' => 'Running for (seconds)',
        'accepted-conn' => 'Accepted connections',
        'active-processes' => 'Active processes',
        'idle-processes' => 'Idle processes',
        'total-processes' => 'Total processes',
        'max-active-processes' => 'Most active processes',
        'max-children-reached' => 'Process limit reached',
        'listen-queue' => 'Listen queue',
        'max-listen-queue' => 'Longest listen queue',
        'slow-requests' => 'Slow requests',
    ];

    /**
     * Opcode cache state, read once per process because only a restart changes it.
     *
     * @var array{opcache: bool|null, jit: bool|null, preload: bool|null}|null
     */
    private static array|null $opcodeCache = null;

    /**
     * Returns the stable ID pairing this collector with the Runtime panel.
     *
     * @return string Stable collector ID.
     */
    public function id(): string
    {
        return 'runtime';
    }

    /**
     * Describes the runtime of the current process, for a page that shows no captured one.
     *
     * @return RuntimeSnapshot Name, version, and logo of the runtime.
     */
    public static function running(): RuntimeSnapshot
    {
        $report = new RuntimeReport(new CapturePolicy(), time());

        $runtime = self::runtimeComponent();

        if ($runtime !== null) {
            self::addIdentity($report, $runtime);
        }

        return RuntimeSnapshot::capture(
            [
                ...$report->data(false),
                'php' => ['sapi' => PHP_SAPI],
            ],
        );
    }

    /**
     * Snapshots the runtime, the process, and everything its integration contributes.
     *
     * Without a contribution stating the mode, a bound PSR-7 request marks the runtime as a worker.
     *
     * @return RuntimeSnapshot|null Captured runtime payload; `null` when the collector never started or the
     * application handles no web request.
     */
    protected function snapshot(): RuntimeSnapshot|null
    {
        $request = Yii::$app->get('request');

        if (!$this->isStarted() || !$request instanceof Request) {
            return null;
        }

        $policy = $this->module?->createCapturePolicy() ?? new CapturePolicy();

        $report = new RuntimeReport($policy, time());

        if (function_exists('fpm_get_status')) {
            $report->addFacts('fpm_get_status()', self::fpmFacts(...));
        }

        $runtime = self::runtimeComponent();

        if ($runtime !== null) {
            self::addIdentity($report, $runtime);

            // the last argument tells that the facts describe the runtime itself.
            $report->addFacts('runtime->getDetails()', $runtime->getDetails(...), true);
            $report->addWorkerStats('runtime->getWorkerStats()', $runtime->getWorkerStats(...));
        }

        foreach ($this->module->runtimeFacts ?? [] as $key => $definition) {
            $report->addFacts("runtimeFacts[{$key}]", static fn(): mixed => self::factsProvider($definition)());
        }

        $environment = [];

        foreach ($this->module->runtimeEnvironment ?? [] as $name) {
            $value = getenv($name);

            $environment[$name] = match (true) {
                $value === false => null,
                $policy->isSensitiveKey($name) => SensitiveDataRedactor::PLACEHOLDER,
                default => $value,
            };
        }

        $psr7Request = ServerRequestReader::bound($request);

        return RuntimeSnapshot::capture(
            [
                ...$report->data($psr7Request !== null),
                'php' => [
                    'version' => PHP_VERSION,
                    'sapi' => PHP_SAPI,
                    // a `bool` in every version, while the type of `PHP_ZTS` changed in PHP 8.4.
                    'zts' => ZEND_THREAD_SAFE,
                    'pid' => getmypid(),
                    'memoryUsage' => memory_get_usage(),
                    'memoryPeak' => memory_get_peak_usage(),
                    'memoryLimit' => ini_get('memory_limit'),
                    ...self::$opcodeCache ??= self::readOpcodeCache(),
                ],
                'server' => [
                    ...self::server($psr7Request),
                    'secure' => $request->getIsSecureConnection(),
                ],
                'environment' => $environment,
            ],
        );
    }

    /**
     * Adds the name, version, and mode of the server, and its logo when the runtime has one.
     *
     * @param RuntimeReport $report Report to add them to.
     * @param RuntimeInterface $runtime Runtime component of the application.
     */
    private static function addIdentity(RuntimeReport $report, RuntimeInterface $runtime): void
    {
        $report->addFacts(
            'runtime',
            static fn(): array => [
                'name' => $runtime->getName(),
                'version' => $runtime->getVersion(),
                'worker' => $runtime->isWorker(),
            ],
        );

        // releases of the PSR bridge before 0.6.2 lack the interface, for which `instanceof` is `false`.
        if ($runtime instanceof RuntimeLogoInterface) {
            $report->addFacts('runtime->getLogo()', static fn(): array => ['logo' => $runtime->getLogo()]);
        }
    }

    /**
     * Resolves one entry of {@see Module::$runtimeFacts}.
     *
     * @param mixed $definition Callable object, class name, or configuration array.
     *
     * @throws InvalidConfigException when the entry does not resolve to a callable object.
     *
     * @return callable(): mixed Provider to run.
     */
    private static function factsProvider(mixed $definition): callable
    {
        if (is_string($definition) || is_array($definition)) {
            [$class, $properties] = ComponentResolver::classAndProperties($definition);

            $definition = $class === null ? null : Yii::$container->get($class, [], $properties);
        }

        if (is_object($definition) && is_callable($definition)) {
            return $definition;
        }

        throw new InvalidConfigException(
            Message::RUNTIME_FACTS_INVALID->getMessage(),
        );
    }

    /**
     * Describes the PHP-FPM pool and the number of requests the current process handled.
     *
     * @return array{sections: array<string, array<string, int|string>>}|false Runtime facts, or `false` when PHP-FPM
     * returns no status, which the panel reports.
     */
    private static function fpmFacts(): array|false
    {
        $status = fpm_get_status();

        if ($status === false) {
            return $status;
        }

        $pool = [];

        foreach (self::FPM_POOL as $key => $label) {
            $pool[$label] = $status[$key];
        }

        $pid = getmypid();

        foreach ($status['procs'] as $process) {
            if ($process['pid'] === $pid) {
                $pool['Requests handled by this process'] = $process['requests'];
            }
        }

        return ['sections' => ['PHP-FPM pool' => $pool]];
    }

    /**
     * Reads whether the opcode cache, its JIT compiler, and preloading are active.
     *
     * @return array{opcache: bool|null, jit: bool|null, preload: bool|null} State of each feature; `null` when
     * `opcache.restrict_api` hides it from the application.
     */
    private static function readOpcodeCache(): array
    {
        // A restricted API raises a warning besides returning `false`.
        $status = function_exists('opcache_get_status') ? @opcache_get_status(false) : null;

        if (!is_array($status)) {
            $state = Coerce::string(ini_get('opcache.restrict_api')) === '' ? false : null;

            return ['opcache' => $state, 'jit' => $state, 'preload' => $state];
        }

        $jit = $status['jit'] ?? null;

        // With `opcache.file_cache_only` PHP reports the shared memory as disabled, yet scripts are cached on disk.
        return [
            'opcache' => ($status['opcache_enabled'] ?? null) === true || isset($status['file_cache_only']),
            'jit' => is_array($jit) && ($jit['on'] ?? null) === true,
            'preload' => isset($status['preload_statistics']),
        ];
    }

    /**
     * Returns the runtime that the runner of a server registered in the application.
     *
     * Reads a loaded component or a registered object; an unrelated definition under the same ID is never instantiated.
     *
     * @return RuntimeInterface|null Runtime component, or `null` when there is none.
     */
    private static function runtimeComponent(): RuntimeInterface|null
    {
        $app = Yii::$app;

        $runtime = $app->getComponents(false)['runtime'] ?? $app->getComponents()['runtime'] ?? null;

        return $runtime instanceof RuntimeInterface
            ? $runtime
            : null;
    }

    /**
     * Reads the server software and the HTTP version, from the bound PSR-7 request when there is one.
     *
     * @param object|null $psr7Request Bound PSR-7 server request, or `null` when PHP fills the superglobals.
     *
     * @return array{software: string, protocol: string} Server description; `''` for an unknown value.
     */
    private static function server(object|null $psr7Request): array
    {
        $server = ServerRequestReader::serverParams($psr7Request);

        $protocol = Coerce::string($server['SERVER_PROTOCOL'] ?? null);

        if ($psr7Request !== null && method_exists($psr7Request, 'getProtocolVersion')) {
            $protocol = Coerce::string($psr7Request->getProtocolVersion());
        }

        return [
            'software' => Coerce::string($server['SERVER_SOFTWARE'] ?? null),
            'protocol' => $protocol === '' || str_starts_with($protocol, 'HTTP/') ? $protocol : "HTTP/{$protocol}",
        ];
    }
}
