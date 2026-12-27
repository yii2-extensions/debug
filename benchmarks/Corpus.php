<?php

declare(strict_types=1);

namespace yii\debug\benchmarks;

use Closure;
use PDO;
use RuntimeException;
use Yii;
use yii\base\{ActionEvent, Application, Event};
use yii\console\Application as Console;
use yii\db\Connection;
use yii\debug\actions\IndexAction;
use yii\debug\collectors\QueueCollector;
use yii\debug\db\DebugPdoStatement;
use yii\debug\{LogTarget, Module};
use yii\debug\tests\support\stub\Identity;
use yii\log\Logger;
use yii\symfonymailer\Mailer;
use yii\web\{Application as Web, AssetBundle, Response, View};

use function count;
use function in_array;
use function is_array;

final class Corpus
{
    // Batch small operations to keep the simulator overhead below the change under test.
    public const array CASES = [
        'webOff' => 1,
        'web' => 1,
        'own' => 1,
        'ownOff' => 1,
        'bootstrap' => 1,
        'bootstrapOff' => 1,
        'cliOff' => 1,
        'cli' => 1,
        'skip' => 1,
        'workerOff' => 1,
        'worker' => 1,
        'workerSkip' => 1,
        'asset' => 32,
        'config' => 8,
        'console' => 8,
        'db' => 4,
        'dump' => 4,
        'event' => 64,
        'log' => 4,
        'mail' => 64,
        'profiling' => 4,
        'queue' => 32,
        'request' => 2,
        'router' => 24,
        'user' => 6,
        'runtime' => 8,
        'collect' => 128,
        'export' => 1,
        'pdo' => 128,
        'pdoOff' => 128,
        'pdoSkip' => 128,
        'dbLarge' => 1,
        'dbExtra' => 4,
        'dbShort' => 4,
        'events' => 64,
        'logLarge' => 1,
        'requestLarge' => 1,
        'consoleLarge' => 1,
    ];

    private readonly int $batch;
    /**
     * @var array<string, mixed>
     */
    private array $config;
    /**
     * @var list<array{string, int, string, float, array{}, int}>
     */
    private array $messages = [];
    /**
     * @var Closure(): mixed
     */
    private Closure $operation;
    private readonly string $runtime;
    private LogTarget|null $target = null;
    private string $toolbar = '';

    public function __construct(private readonly string $case, string|null $scratch = null)
    {
        $this->batch = self::CASES[$case] ?? throw new RuntimeException(
            'Unknown case.',
        );

        $this->runtime = $scratch ?? sys_get_temp_dir() . '/yii-debug-bench-' . bin2hex(random_bytes(8));

        if ($scratch === null && !mkdir($this->runtime, 0o700)) {
            throw new RuntimeException(
                'Cannot create benchmark runtime.',
            );
        }

        $_SERVER = [
            'REQUEST_TIME_FLOAT' => 1700000000.0,
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/catalog?page=4&token=sample',
            'SCRIPT_NAME' => '/index.php',
            'SCRIPT_FILENAME' => __FILE__,
            'HTTP_HOST' => 'localhost',
            'REMOTE_ADDR' => '127.0.0.1',
        ];
        $_GET = [
            'page' => '4',
            'token' => 'sample',
        ];
        $_COOKIE = $_POST = $_FILES = $_SESSION = [];

        if ($case === 'requestLarge') {
            $_GET['items'] = range(1, 256);
        }

        DebugPdoStatement::$rowCounts = [];

        $this->config = [
            'id' => 'catalog',
            'basePath' => dirname(__DIR__),
            'vendorPath' => dirname(__DIR__) . '/vendor',
            'runtimePath' => $this->runtime,
            'extensions' => [],
            'components' => [
                'db' => [
                    'class' => Connection::class,
                    'dsn' => 'sqlite::memory:',
                ],
                'log' => ['traceLevel' => 0],
            ],
        ];

        for ($i = 0; $i < ($case === 'logLarge' ? 256 : 8); ++$i) {
            $this->messages[] = [
                'catalog',
                Logger::LEVEL_INFO,
                'shop',
                1.0,
                [],
                100,
            ];
            $this->messages[] = [
                'SELECT 1',
                Logger::LEVEL_PROFILE_BEGIN,
                'yii\db\Command::query',
                2.0,
                [],
                100,
            ];
            $this->messages[] = [
                'SELECT 1',
                Logger::LEVEL_PROFILE_END,
                'yii\db\Command::query',
                2.5,
                [],
                100,
            ];
        }

        $this->messages[] = [
            'item',
            Logger::LEVEL_TRACE,
            'application',
            3.0,
            [],
            100,
        ];
        $this->messages[] = [
            'route',
            Logger::LEVEL_TRACE,
            'yii\web\UrlRule::parseRequest',
            4.0,
            [],
            100,
        ];

        $cli = preg_match('/^(cli|worker|skip|console|pdoSkip)/', $case) === 1;
        $skip = in_array($case, ['skip', 'workerSkip', 'pdoSkip'], true);

        if ($cli) {
            $params = [
                $skip ? 'queue/listen' : 'catalog/list',
                'blue',
                '--token=sample',
            ];

            if ($case === 'consoleLarge') {
                for ($i = 0; $i < 32; ++$i) {
                    $params[] = "--item{$i}=blue";
                }
            }

            $this->config['components']['request'] = ['params' => $params];
        } else {
            $this->config['components'] += [
                'user' => ['identityClass' => Identity::class, 'enableSession' => false],
                'request' => ['enableCookieValidation' => false, 'scriptUrl' => '/index.php'],
                'assetManager' => ['basePath' => $this->runtime, 'baseUrl' => '/assets'],
            ];
        }

        if (!str_ends_with($case, 'Off')) {
            $this->config['modules'] = [
                'debug' => [
                    'class' => Module::class,
                    'historySize' => 1,
                ],
            ];
            $this->config['bootstrap'] = ['debug'];
        }

        $this->operation = $this->prepare($cli);

        if ($case === 'export') {
            // Verify a repeated export so a one-time setup cannot mask an empty buffer.
            $this->run();
        }

        $this->verify(($this->operation)());
    }

    public function run(): void
    {
        for ($i = 0; $i < $this->batch; ++$i) {
            ($this->operation)();
        }
    }

    private function checkSnapshot(): bool
    {
        $target = $this->target;

        if ($target === null) {
            return false;
        }

        $snapshot = $target->loadSnapshot($target->tag);

        $cli = in_array($this->case, ['cli', 'worker'], true);

        return $snapshot !== null && $snapshot->failures === []
            && $snapshot->summary->method === ($cli ? 'CONSOLE' : 'GET')
            && $snapshot->summary->sqlCount === match ($this->case) {
                'export' => 8, 'worker' => 1024, default => 1
            }
        && $snapshot->summary->url === ($cli
            ? 'php yii catalog/list blue --token=[redacted]'
            : 'http://localhost/catalog?page=4&token=%5Bredacted%5D')
        && isset($snapshot->panels[$cli ? 'console' : 'request'])
        && str_contains($this->toolbar, 'yii-debug-toolbar') === ($this->case === 'web');
    }

    private function flow(bool $cli): int
    {
        $app = $cli ? new Console($this->config) : new Web($this->config);

        $app->requestedRoute = 'catalog/list';

        $module = $app->getModule('debug');

        $this->target = $module instanceof Module ? $module->getLogTarget() : null;

        $logger = Yii::getLogger();

        if (str_starts_with($this->case, 'bootstrap')) {
            Event::offAll();

            return 0;
        }

        $app->trigger(Application::EVENT_BEFORE_REQUEST);

        if (str_starts_with($this->case, 'own')) {
            $action = new IndexAction();

            $action->id = 'index';

            $action->setModule($module instanceof Module ? $module : null);

            $app->requestedAction = $action;

            $app->trigger(Application::EVENT_BEFORE_ACTION, new ActionEvent($action));
        } elseif ($app instanceof Web) {
            $app->trigger(Application::EVENT_BEFORE_ACTION, new ActionEvent(new IndexAction()));

            $view = $app->getView();

            ob_start();

            $view->trigger(View::EVENT_END_BODY);

            $this->toolbar = (string) ob_get_clean();

            $app
                ->getResponse()
                ->trigger(Response::EVENT_AFTER_PREPARE);
        }

        Yii::info('catalog', 'shop');

        $sum = 0;
        $queries = str_starts_with($this->case, 'worker') ? 1024 : 1;

        if (!str_starts_with($this->case, 'own')) {
            $command = $app
                ->getDb()
                ->createCommand('SELECT 1');

            for ($i = 0; $i < $queries; ++$i) {
                $sum += (int) $command->queryScalar();
            }
        }

        $logger->flush(true);

        return $sum;
    }

    /**
     * @return Closure(): mixed
     */
    private function prepare(bool $cli): Closure
    {
        $case = $this->case;

        if (preg_match('/^(web|cli|worker|skip|own|bootstrap)/', $case) === 1) {
            return fn(): int => $this->flow($cli);
        }

        $app = $cli ? new Console($this->config) : new Web($this->config);

        $app->trigger(Application::EVENT_BEFORE_REQUEST);

        $app->requestedRoute = 'catalog/list';

        $module = $app->getModule('debug');

        if (str_starts_with($case, 'pdo')) {
            $db = $app->getDb();
            $db->open();

            $pdo = $db->pdo;

            if (!$pdo instanceof PDO) {
                throw new RuntimeException(
                    'SQLite unavailable.',
                );
            }

            $statement = $pdo->prepare('SELECT 1');

            if ($statement === false) {
                throw new RuntimeException(
                    'Cannot prepare SQLite statement.',
                );
            }

            return static function () use ($statement): mixed {
                $statement->execute();

                return $statement->fetchColumn();
            };
        }

        if (!$module instanceof Module) {
            throw new RuntimeException(
                'Module unavailable.',
            );
        }

        $target = $this->target = $module->getLogTarget();

        if ($case === 'collect') {
            return function () use ($target): int {
                $target->messages = [];
                $target->collect($this->messages, false);

                return count($target->messages);
            };
        }

        if ($case === 'export') {
            return function () use ($target, $module): void {
                // Another export of the same request completes its capture instead of taking a new one.
                $target->beginRequest();

                $target->messages = $this->messages;

                $module->getCollectorCoordinator()->startup();
                $target->export();
            };
        }

        $target->collect($this->messages, false);

        if ($case === 'events') {
            return static function () use ($app): void {
                $app->trigger('catalogUpdate');
            };
        }

        $id = preg_replace('/(Large|Extra|Short)$/', '', $case);
        $collector = $id === 'queue'
            ? new QueueCollector()
            : $module->getCollectorCoordinator()->collector((string) $id);

        if ($collector === null) {
            throw new RuntimeException(
                "Missing collector: {$id}",
            );
        }

        if ($id === 'db') {
            $count = $case === 'dbLarge' ? 1024 : 8;

            if (!isset($this->messages[1], $this->messages[2])) {
                throw new RuntimeException(
                    'Missing profile pair.',
                );
            }

            $target->messages = [];


            for ($i = 0; $i < $count; ++$i) {
                $target->messages[] = $this->messages[1];
                $target->messages[] = $this->messages[2];
            }

            DebugPdoStatement::$rowCounts = array_fill(0, $count, 0);

            if ($case === 'dbShort') {
                array_pop(DebugPdoStatement::$rowCounts);
            } elseif ($case === 'dbExtra') {
                DebugPdoStatement::$rowCounts[] = 1;
            }
        } elseif ($id === 'queue') {
            $collector->startup();

            if (!class_exists('yii\\queue\\Queue')) {
                class_alias(\yii\base\Component::class, 'yii\\queue\\Queue');
            }

            Event::trigger('yii\queue\Queue', 'afterPush');
        } elseif ($id === 'mail') {
            $mailer = new Mailer(['useFileTransport' => true]);

            $mailer
                ->compose()
                ->setFrom('a@example.org')
                ->setTo('b@example.org')
                ->setSubject('catalog')
                ->setTextBody('preview')
                ->send();
        } elseif ($id === 'asset') {
            $app->getAssetManager()->bundles = ['shop' => new AssetBundle(['js' => ['shop.js']])];
        } elseif ($id === 'event') {
            $app->trigger('catalogUpdate');
        } elseif ($id === 'user' && $app instanceof Web) {
            $app->getUser()->setIdentity(new Identity(7));
        }

        return $collector->capture(...);
    }

    private function verify(mixed $result): void
    {
        $case = $this->case;
        $target = $this->target;

        $data = is_array($result) ? $result : [];
        $entries = is_array($data['entries'] ?? null) ? $data['entries'] : [];
        $first = is_array($entries[0] ?? null) ? $entries[0] : [];
        $json = json_encode($data, JSON_THROW_ON_ERROR);

        $valid = match ($case) {
            'ownOff', 'bootstrapOff' => $target === null && $result === 0,
            'webOff', 'cliOff', 'workerOff' => $target === null && $result === ($case === 'workerOff' ? 1024 : 1),
            'own', 'skip', 'workerSkip' => $target?->enabled === false && $target->loadManifest() === []
                && $result === match ($case) {
                    'own' => 0, 'skip' => 1, default => 1024
                }
            && ($case === 'own' || DebugPdoStatement::$rowCounts === []),
            'bootstrap' => $target?->enabled === true && isset($target->module->actionMap['index']),
            'web', 'cli', 'worker', 'export' => $this->checkSnapshot(),
            'asset' => ($data['bundles'] ?? null) === [[
                'name' => 'shop', 'sourcePath' => '', 'basePath' => '', 'baseUrl' => '',
                'css' => [], 'js' => ['shop.js'], 'depends' => [],
            ]],
            'config' => str_contains($json, '"value":"' . PHP_VERSION . '"')
                && str_contains($json, '"value":"dev"'),
            'console', 'consoleLarge' => ($data['commandLine'] ?? null) === 'php yii catalog/list blue --token=[redacted]'
                . (
                    $case === 'console'
                    ? ''
                    : implode('', array_map(static fn(int $i): string => " --item{$i}=blue", range(0, 31)))
                ),
            'db', 'dbLarge', 'dbShort', 'dbExtra' => count($entries) === ($case === 'dbLarge' ? 1024 : 8)
                && array_column($entries, 'rows') === match ($case) {
                    'dbShort' => [null, 0, 0, 0, 0, 0, 0, 0],
                    'dbExtra' => array_fill(0, 8, null),
                    default => array_fill(0, count($entries), 0),
                } && ($first['query'] ?? null) === 'SELECT 1',
            'dump' => count($entries) === 1 && str_contains($json, "'item'"),
            'events' => $target !== null && str_contains(json_encode(
                $target->module->getCollectorCoordinator()->collector('event')?->capture(),
                JSON_THROW_ON_ERROR,
            ), '"name":"catalogUpdate"'),
            'event' => array_column($entries, 'name') === ['beforeRequest', 'catalogUpdate'],
            'log', 'logLarge' => count($entries) === ($case === 'log' ? 9 : 257) && ($first['message'] ?? null) === 'catalog',
            'mail' => count($entries) === 1 && ($first['body'] ?? null) === 'preview',
            'profiling' => array_column($entries, 'duration') === array_fill(0, 8, 500.0),
            'queue' => count($entries) === 1 && ($first['eventType'] ?? null) === 'push',
            'request', 'requestLarge' => ($data['statusCode'] ?? null) === 200
                && str_contains($json, '"value":"[redacted]"')
                && str_contains($json, '"key":"items"') === ($case === 'requestLarge'),
            'router' => ($data['route'] ?? null) === 'catalog/list' && ($data['message'] ?? null) === 'route',
            'user' => str_contains($json, '"key":"id","value":{"type":"int","value":7}'),
            'runtime' => str_contains($json, '"key":"sapi","value":{"type":"string","value":"' . PHP_SAPI . '"}'),
            'collect' => $target?->messages === $this->messages && $result === 26,
            // SQLite does not count the rows a statement returns.
            'pdo', 'pdoOff', 'pdoSkip' => in_array($result, [1, '1'], true)
                && DebugPdoStatement::$rowCounts === ($case === 'pdo' ? [null] : []),
            default => false,
        };

        if (!$valid) {
            throw new RuntimeException(
                "Unexpected benchmark result: {$case}",
            );
        }
    }
}
