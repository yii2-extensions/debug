<?php

declare(strict_types=1);

namespace yii\debug\tests\collectors;

use PHPForge\Debug\Panel\Runtime\RuntimeSnapshot;
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group, TestWith};
use RuntimeException;
use stdClass;
use Xepozz\InternalMocker\MockerState;
use Yii;
use yii\debug\collectors\RuntimeCollector;
use yii\debug\{LogTarget, Module};
use yii\debug\tests\provider\RuntimeCollectorProvider;
use yii\debug\tests\support\{Captured, TestCase};
use yii\debug\tests\support\stub\request\{BridgeRequest, ServerRequest};
use yii\debug\tests\support\stub\runtime\{BrandedRuntime, Facts, ServerRuntime};

use function array_slice;
use function base64_encode;
use function json_encode;
use function putenv;

use const JSON_THROW_ON_ERROR;

/**
 * Unit tests for {@see RuntimeCollector} covering what PHP reports, the PHP-FPM status, the contributions of a runtime
 * integration, the environment allowlist, and the lifecycle.
 *
 * {@see RuntimeCollectorProvider} for test case data providers.
 */
#[Group('collector')]
#[Group('runtime')]
final class RuntimeCollectorTest extends TestCase
{
    private const int NOW = 1_787_529_700;

    public function testBoundPsr7RequestDescribesAWorker(): void
    {
        $_SERVER['SERVER_SOFTWARE'] = 'Stale/1.0';
        $_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.0';

        $snapshot = $this->captureBoundRequest(
            new ServerRequest(serverParams: ['SERVER_SOFTWARE' => 'Acme/2.0'], protocolVersion: '2'),
        );

        self::assertTrue(
            $snapshot['worker'] ?? null,
            'A bound request must mark a worker.',
        );
        self::assertSame(
            ['software' => 'Acme/2.0', 'protocol' => 'HTTP/2', 'secure' => false],
            $snapshot['server'] ?? null,
            'The superglobals must not be read.',
        );
    }

    public function testBoundRequestWithoutPsr7AccessorsFallsBackToTheSuperglobals(): void
    {
        $_SERVER['SERVER_SOFTWARE'] = 'Acme/1.0';
        $_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';

        self::assertSame(
            ['software' => 'Acme/1.0', 'protocol' => 'HTTP/1.1', 'secure' => false],
            $this->captureBoundRequest(new stdClass())['server'] ?? null,
            'A missing accessor must not fail the capture.',
        );
    }

    public function testCaptureDescribesTheProcessThroughPhp(): void
    {
        $_SERVER['SERVER_SOFTWARE'] = 'nginx/1.29';
        $_SERVER['SERVER_PROTOCOL'] = 'HTTP/2.0';
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['ACME_TOKEN'] = 'SYNTHETIC_SERVER_SECRET';

        MockerState::addCondition(
            'yii\debug\collectors',
            'getmypid',
            [],
            71,
        );
        MockerState::addCondition(
            'yii\debug\collectors',
            'ini_get',
            ['memory_limit'],
            '128M',
        );
        MockerState::addCondition(
            'yii\debug\collectors',
            'memory_get_peak_usage',
            [],
            300,
        );
        MockerState::addCondition(
            'yii\debug\collectors',
            'memory_get_usage',
            [],
            200,
        );
        MockerState::addCondition(
            'yii\debug\collectors',
            'opcache_get_status',
            [false],
            ['opcache_enabled' => true],
        );

        $this->mockWebApplication();

        $snapshot = $this->capture($this->makeCollector());

        self::assertSame(
            [
                'name' => '',
                'version' => '',
                'logo' => '',
                'worker' => false,
                'stats' => [],
                'sections' => [],
                'own' => [],
                'tables' => [],
                'problems' => [],
                'php' => [
                    'version' => PHP_VERSION,
                    'sapi' => PHP_SAPI,
                    'zts' => ZEND_THREAD_SAFE,
                    'pid' => 71,
                    'memoryUsage' => 200,
                    'memoryPeak' => 300,
                    'memoryLimit' => '128M',
                    'opcache' => true,
                    'jit' => false,
                    'preload' => false,
                ],
                'server' => ['software' => 'nginx/1.29', 'protocol' => 'HTTP/2.0', 'secure' => true],
                'environment' => [],
            ],
            $snapshot,
            'The capture must hold these values and no other server variable.',
        );
    }

    public function testCaptureNeedsNoModule(): void
    {
        unset($_SERVER['SERVER_PROTOCOL'], $_SERVER['SERVER_SOFTWARE']);

        $this->mockWebApplication();

        $collector = new RuntimeCollector();

        $collector->startup();

        self::assertSame(
            [
                'software' => '',
                'protocol' => '',
                'secure' => false,
            ],
            $this->capture($collector)['server'] ?? null,
            'Unknown server values must stay empty.',
        );
    }

    public function testCaptureReturnsNullUnlessStarted(): void
    {
        $this->mockWebApplication();

        self::assertNull(
            Captured::runtime(new RuntimeCollector()),
            'Idle collector must record nothing.',
        );
    }

    public function testEnvironmentHoldsTheAllowedNamesOnly(): void
    {
        putenv('ACME_MODE=http');
        putenv('ACME_PASSWORD=SYNTHETIC_ENV_SECRET');
        putenv('ACME_OTHER=SYNTHETIC_ENV_OTHER');

        try {
            $this->mockWebApplication();

            $collector = $this->makeCollector(
                [
                    'runtimeEnvironment' => ['ACME_MODE', 'ACME_PASSWORD', 'ACME_UNSET', 'ACME_UNSET_PASSWORD'],
                    'sensitiveKeys' => ['acme_password', 'acme_unset_password'],
                ],
            );

            $snapshot = $this->capture($collector);
        } finally {
            putenv('ACME_MODE');
            putenv('ACME_PASSWORD');
            putenv('ACME_OTHER');
        }

        self::assertSame(
            [
                'ACME_MODE' => 'http',
                'ACME_PASSWORD' => '[redacted]',
                'ACME_UNSET' => null,
                'ACME_UNSET_PASSWORD' => null,
            ],
            $snapshot['environment'] ?? null,
            'An allowed name must still pass the capture policy.',
        );
        self::assertStringNotContainsString(
            'SYNTHETIC_ENV',
            json_encode($snapshot, JSON_THROW_ON_ERROR),
            'No other variable may reach the capture.',
        );
    }

    public function testFailingFactsProviderKeepsTheOthers(): void
    {
        $this->mockWebApplication();

        $collector = $this->makeCollector(
            [
                'runtimeFacts' => [
                    static fn(): never => throw new RuntimeException('No answer, pin=1234'),
                    'acme' => Facts::class,
                ],
                'sensitiveKeys' => ['pin'],
            ],
        );

        $snapshot = $this->capture($collector);

        self::assertSame(
            [['source' => 'runtimeFacts[0]', 'message' => 'RuntimeException: No answer, pin=[redacted]']],
            $snapshot['problems'] ?? null,
            'The failure must be visible and redacted with the module policy.',
        );
        self::assertSame(
            'Acme',
            $snapshot['name'] ?? null,
            'The next provider must still run.',
        );
    }

    public function testFpmFailureIsReported(): void
    {
        $this->mockFpm(false);

        self::assertSame(
            [['source' => 'fpm_get_status()', 'message' => '`return` ignored: expected array, got bool.']],
            $this->capture($this->makeCollector())['problems'] ?? null,
            'A missing status must not look like an empty pool.',
        );
    }

    public function testFpmStatusKeepsAggregatesAndTheCurrentProcess(): void
    {
        $process = [
            'state' => 'Running',
            'request-uri' => '/other?token=SYNTHETIC_FPM_SECRET',
            'query-string' => 'token=SYNTHETIC_FPM_SECRET',
            'user' => 'SYNTHETIC_FPM_USER',
        ];

        MockerState::addCondition(
            'yii\debug\collectors',
            'getmypid',
            [],
            72,
        );

        $this->mockFpm(
            [
                'pool' => 'www',
                'process-manager' => 'dynamic',
                'start-time' => 1,
                'start-since' => 2,
                'accepted-conn' => 3,
                'listen-queue' => 4,
                'max-listen-queue' => 5,
                'listen-queue-len' => 6,
                'idle-processes' => 7,
                'active-processes' => 8,
                'total-processes' => 9,
                'max-active-processes' => 10,
                'max-children-reached' => 11,
                'slow-requests' => 12,
                'procs' => [
                    [
                        'pid' => 71,
                        'requests' => 100,
                        ...$process,
                    ],
                    [
                        'pid' => 72,
                        'requests' => 200,
                        ...$process,
                    ],
                    [
                        'pid' => 73,
                        'requests' => 300,
                        ...$process,
                    ],
                ],
            ],
        );

        $snapshot = $this->capture($this->makeCollector());

        self::assertSame(
            [
                'PHP-FPM pool' => [
                    'Pool' => 'www',
                    'Process manager' => 'dynamic',
                    'Running for (seconds)' => 2,
                    'Accepted connections' => 3,
                    'Active processes' => 8,
                    'Idle processes' => 7,
                    'Total processes' => 9,
                    'Most active processes' => 10,
                    'Process limit reached' => 11,
                    'Listen queue' => 4,
                    'Longest listen queue' => 5,
                    'Slow requests' => 12,
                    'Requests handled by this process' => 200,
                ],
            ],
            $snapshot['sections'] ?? null,
            'Only the current process may be described.',
        );
        self::assertStringNotContainsString(
            'SYNTHETIC_FPM',
            json_encode($snapshot, JSON_THROW_ON_ERROR),
            'The request of no process may reach the capture.',
        );
    }

    public function testIdPairsTheCollectorWithThePanel(): void
    {
        self::assertSame(
            'runtime',
            (new RuntimeCollector())->id(),
            "Stable ID must be 'runtime'.",
        );
    }

    #[DataProviderExternal(RuntimeCollectorProvider::class, 'invalidFacts')]
    public function testInvalidFactsDefinitionIsReported(mixed $definition): void
    {
        $this->mockWebApplication();

        self::assertSame(
            [
                [
                    'source' => 'runtimeFacts[acme]',
                    'message' => 'yii\base\InvalidConfigException: Runtime facts provider must be a callable '
                        . 'object, its class name, or its configuration.',
                ],
            ],
            $this->capture($this->makeCollector(['runtimeFacts' => ['acme' => $definition]]))['problems'] ?? null,
            'The problem must name the entry.',
        );
    }

    /**
     * @param mixed $status Result of `opcache_get_status()`.
     * @param array{bool|null, bool|null, bool|null} $expected
     */
    #[DataProviderExternal(RuntimeCollectorProvider::class, 'opcodeCache')]
    public function testOpcodeCacheStateFollowsTheStatus(mixed $status, string $restriction, array $expected): void
    {
        MockerState::addCondition(
            'yii\debug\collectors',
            'opcache_get_status',
            [false],
            $status,
        );
        MockerState::addCondition(
            'yii\debug\collectors',
            'ini_get',
            ['opcache.restrict_api'],
            $restriction,
        );

        $this->assertOpcodeCache($expected);
    }

    public function testOpcodeCacheStateIsReadOncePerProcess(): void
    {
        MockerState::addCondition(
            'yii\debug\collectors',
            'opcache_get_status',
            [false],
            ['opcache_enabled' => true],
        );

        $this->assertOpcodeCache(
            [
                true,
                false,
                false,
            ],
        );

        MockerState::addCondition(
            'yii\debug\collectors',
            'opcache_get_status',
            [false],
            false,
        );

        $this->assertOpcodeCache(
            [
                true,
                false,
                false,
            ],
        );
    }

    public function testOpcodeCacheWithoutTheExtensionIsOff(): void
    {
        MockerState::addCondition(
            'yii\debug\collectors',
            'function_exists',
            ['opcache_get_status'],
            false,
        );
        MockerState::addCondition(
            'yii\debug\collectors',
            'opcache_get_status',
            [false],
            ['opcache_enabled' => true],
        );

        $this->assertOpcodeCache(
            [
                false,
                false,
                false,
            ],
        );
    }

    public function testRunningRuntimeIsNamedByTheComponentElseByPhp(): void
    {
        $this->mockWebApplication();

        self::assertSame(
            [
                'PHP CLI',
                '',
                null,
            ],
            self::identity(RuntimeCollector::running()),
            'PHP must name a runtime without a component.',
        );

        Yii::$app->set('runtime', new BrandedRuntime());

        self::assertSame(
            [
                'Branded',
                '3.1.0',
                'data:image/svg+xml;base64,' . base64_encode(BrandedRuntime::LOGO),
            ],
            self::identity(RuntimeCollector::running()),
            'The component must win.',
        );
    }

    public function testRunningRuntimeWithoutAComponentIsNotAWorker(): void
    {
        $this->mockWebApplication();

        self::assertFalse(
            RuntimeCollector::running()->isWorker(),
            'Only a server integration can describe the process as a worker.',
        );
    }

    public function testRuntimeComponentCreatedFromTheConfigurationIsRead(): void
    {
        $this->mockWebApplication(['components' => ['runtime' => ['class' => ServerRuntime::class]]]);

        Yii::$app->get('runtime');

        self::assertSame(
            'Acme',
            $this->capture($this->makeCollector())['name'] ?? null,
            'A loaded instance must be used.',
        );
    }

    public function testRuntimeComponentDescribesTheServer(): void
    {
        $this->mockWebApplication();

        Yii::$app->set('runtime', new ServerRuntime(details: ['sections' => ['Limits' => ['Maximum' => 500]]]));

        $snapshot = $this->capture($this->makeCollector(['runtimeFacts' => [static fn(): array => ['name' => 'Own']]]));

        self::assertSame(
            [
                'name' => 'Own',
                'version' => '1.2.0',
                'logo' => '',
                'worker' => true,
                'stats' => [
                    'requests' => 42,
                    'startedAt' => self::NOW - 60,
                    'uptime' => 60,
                ],
                'sections' => ['Limits' => ['Maximum' => 500]],
                'own' => ['Limits'],
                'tables' => [],
                'problems' => [],
            ],
            array_slice($snapshot, 0, 9),
            'Providers of the application must win over the component.',
        );
    }

    public function testRuntimeComponentProvidesItsLogo(): void
    {
        $this->mockWebApplication();

        Yii::$app->set('runtime', new BrandedRuntime());

        $snapshot = $this->capture($this->makeCollector());

        self::assertSame(
            [
                'Branded',
                BrandedRuntime::LOGO,
                [],
            ],
            [
                $snapshot['name'] ?? null,
                $snapshot['logo'] ?? null,
                $snapshot['problems'] ?? null,
            ],
            'The logo must be stored with the capture.',
        );
    }

    public function testRuntimeComponentStatesTheClassicModeOfABoundRequest(): void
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

        Yii::$app->set('runtime', new ServerRuntime(worker: false));

        $snapshot = $this->capture($this->makeCollector());

        self::assertSame(
            [
                'Acme',
                '',
                false,
                [],
            ],
            [
                $snapshot['name'] ?? null,
                $snapshot['version'] ?? null,
                $snapshot['worker'] ?? null,
                $snapshot['stats'] ?? null,
            ],
            'The server knows its mode better than the request does.',
        );
    }

    public function testRuntimeComponentThatFailsKeepsWhatIsKnown(): void
    {
        $this->mockWebApplication();

        Yii::$app->set('runtime', new ServerRuntime(details: null));

        $snapshot = $this->capture($this->makeCollector());

        self::assertSame(
            [
                [
                    'source' => 'runtime->getDetails()',
                    'message' => 'RuntimeException: Pool not reachable.',
                ],
            ],
            $snapshot['problems'] ?? null,
            'The problem must name the method.',
        );
        self::assertSame(
            'Acme',
            $snapshot['name'] ?? null,
            'The server must still be named.',
        );
    }

    /**
     * @param array<string, mixed>|string $definition
     */
    #[TestWith([['class' => 'Acme\Missing'], false], 'definition that is not loaded')]
    #[TestWith([stdClass::class, true], 'loaded component of another type')]
    public function testUnrelatedRuntimeComponentIsIgnored(array|string $definition, bool $load): void
    {
        $this->mockWebApplication(['components' => ['runtime' => $definition]]);

        if ($load) {
            Yii::$app->get('runtime');
        }

        $snapshot = $this->capture($this->makeCollector());

        self::assertSame(
            [
                '',
                [],
            ],
            [
                $snapshot['name'] ?? null,
                $snapshot['problems'] ?? null,
            ],
            'The ID may belong to the application.',
        );
    }

    #[DataProviderExternal(RuntimeCollectorProvider::class, 'validFacts')]
    public function testValidFactsDefinitionContributes(mixed $definition): void
    {
        $this->mockWebApplication();

        $snapshot = $this->capture($this->makeCollector(['runtimeFacts' => [$definition]]));

        self::assertSame(
            [
                'Acme',
                [],
            ],
            [
                $snapshot['name'] ?? null,
                $snapshot['problems'] ?? null,
            ],
            'The provider must run.',
        );
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->setInaccessibleStaticProperty(RuntimeCollector::class, 'opcodeCache', null);

        MockerState::addCondition(
            'yii\debug\collectors',
            'time',
            [],
            self::NOW,
        );
    }

    /**
     * @param array{bool|null, bool|null, bool|null} $expected State of OPcache, JIT, and preloading.
     */
    private function assertOpcodeCache(array $expected): void
    {
        $this->mockWebApplication();

        $php = $this->capture($this->makeCollector())['php'] ?? null;

        self::assertIsArray(
            $php,
            'PHP slice must be captured.',
        );
        self::assertSame(
            $expected,
            [
                $php['opcache'] ?? null,
                $php['jit'] ?? null,
                $php['preload'] ?? null,
            ],
            'Order: OPcache, JIT, preloading.',
        );
    }

    /**
     * @return array<array-key, mixed> Payload of the started collector.
     */
    private function capture(RuntimeCollector $collector): array
    {
        return Captured::runtime($collector)?->data() ?? self::fail('Started collector must capture a snapshot.');
    }

    /**
     * @return array<array-key, mixed> Payload captured while the request exposes the given PSR-7 request.
     */
    private function captureBoundRequest(object $psr7Request): array
    {
        $this->mockWebApplication(
            [
                'components' => [
                    'request' => [
                        'class' => BridgeRequest::class,
                        'psr7Request' => $psr7Request,
                    ],
                ],
            ],
        );

        return $this->capture($this->makeCollector());
    }

    /**
     * @return array{string, string, string|null} Name, version, and logo.
     */
    private static function identity(RuntimeSnapshot $runtime): array
    {
        return [$runtime->name(), $runtime->version(), $runtime->logo()];
    }

    /**
     * @param array<string, mixed> $config Debug module configuration.
     */
    private function makeCollector(array $config = []): RuntimeCollector
    {
        $module = new Module('debug', null, $config);

        $module->logTarget = new LogTarget($module);

        $collector = new RuntimeCollector();

        $collector->module = $module;

        $collector->startup();

        return $collector;
    }

    private function mockFpm(mixed $status): void
    {
        MockerState::addCondition(
            'yii\debug\collectors',
            'function_exists',
            ['fpm_get_status'],
            true,
        );
        MockerState::addCondition(
            'yii\debug\collectors',
            'fpm_get_status',
            [],
            $status,
        );

        $this->mockWebApplication();
    }
}
