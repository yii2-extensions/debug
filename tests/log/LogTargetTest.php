<?php

declare(strict_types=1);

namespace yii\debug\tests\log;

use PHPForge\Debug\Panel\Config\ConfigSnapshot;
use PHPForge\Debug\Panel\Log\LogSnapshot;
use PHPForge\Debug\Panel\Timeline\TimelineSnapshot;
use PHPForge\Debug\Storage\{DebugSnapshot, ExceptionSnapshot, PanelSnapshot, RequestSummary};
use PHPForge\Debug\View\History\HistoryRow;
use PHPUnit\Framework\Attributes\{Group, RequiresOperatingSystemFamily, TestWith};
use ReflectionMethod;
use RuntimeException;
use Xepozz\InternalMocker\MockerState;
use Yii;
use yii\base\{Application, Exception, InvalidConfigException};
use yii\db\Connection;
use yii\debug\collectors\{LogCollector, MailCollector};
use yii\debug\{LogTarget, Module, Panel};
use yii\debug\panels\{ConfigPanel, JsonPanel, LogPanel};
use PHPForge\Debug\Panel\Console\ConsoleColumn;
use yii\debug\storage\SnapshotStore;
use yii\debug\tests\support\stub\cache\CacheCollector;
use yii\debug\tests\support\stub\CustomCollector;
use yii\debug\tests\support\stub\dispatcher\DispatchingCollector;
use yii\debug\tests\support\stub\inertia\CompatibleManager;
use yii\debug\tests\support\stub\request\{BridgeRequest, ServerRequest};
use yii\debug\tests\support\TestCase;
use yii\log\Logger;
use yii\symfonymailer\Mailer;

use function count;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function is_array;
use function is_dir;
use function memory_get_usage;
use function mkdir;
use function reset;
use function rmdir;
use function str_repeat;
use function sys_get_temp_dir;
use function time;
use function touch;
use function uniqid;
use function unlink;

/**
 * Tests the typed JSON capture, manifest, failure-isolation, and panel-hydration boundaries.
 *
 * @phpstan-import-type LogMessage from Logger
 */
#[Group('log-target')]
final class LogTargetTest extends TestCase
{
    public function testBeginRequestIsolatesTagAndMessageStateAcrossWorkerCycles(): void
    {
        $target = new LogTarget(new Module('debug'));

        $initialTag = $target->tag;

        $target->messages = [
            self::message('previous request'),
        ];

        $target->beginRequest();

        $firstRequestTag = $target->tag;

        self::assertNotSame(
            $initialTag,
            $firstRequestTag,
            'A new request must receive a fresh tag.',
        );
        self::assertSame(
            [],
            $target->messages,
            'A new request must not inherit the previous message buffer.',
        );

        $target->messages = [
            self::message('first request'),
        ];

        $target->beginRequest();

        $secondRequestTag = $target->tag;

        self::assertNotSame(
            $firstRequestTag,
            $secondRequestTag,
            'Every worker request must rotate the tag.',
        );
        self::assertSame(
            [],
            $target->messages,
            'Every worker request must reset collected messages.',
        );

        foreach ([$initialTag, $firstRequestTag, $secondRequestTag] as $tag) {
            self::assertMatchesRegularExpression(
                '/\A[0-9a-f]{32}\z/',
                $tag,
                'Every request tag must be a 128-bit lowercase hexadecimal identifier.',
            );
        }
    }

    public function testBeginRequestMeasuresABoundRequestWithoutTimeFromItsCapture(): void
    {
        $module = $this->bootstrapBoundRequest([]);

        $before = microtime(true);

        $module->getLogTarget()->beginRequest();

        self::assertGreaterThanOrEqual(
            $before,
            $module->getLogTarget()->getRequestStart(),
            'The start must be the capture of this request, not the creation of the log target.',
        );
        self::assertLessThanOrEqual(
            microtime(true),
            $module->getLogTarget()->getRequestStart(),
            'The start must not follow the capture.',
        );
    }

    public function testBeginRequestMeasuresARepeatedRunFromItsCapture(): void
    {
        $processStart = microtime(true) - 300.0;

        $_SERVER['REQUEST_TIME_FLOAT'] = $processStart;

        $target = new LogTarget(new Module('debug'));

        $target->beginRequest();

        self::assertSame(
            $processStart,
            $target->getRequestStart(),
            'The first run starts with the process.',
        );

        $before = microtime(true);

        $target->beginRequest();

        self::assertGreaterThanOrEqual(
            $before,
            $target->getRequestStart(),
            'A later run of the same application must not start with the process.',
        );
    }

    public function testCollectAppendsMessagesAcrossBatches(): void
    {
        $target = new LogTarget(new Module('debug'));

        $first = self::message('first');
        $second = self::message('second');

        $target->collect([$first], false);
        $target->collect([$second], false);

        self::assertSame(
            [$first, $second],
            $target->messages,
            'Collecting another batch must retain messages captured previously.',
        );
    }

    public function testCollectAppendsStringKeyedMessageBatchesByValue(): void
    {
        $target = new LogTarget(new Module('debug'));

        $first = self::message('first');
        $second = self::message('second');

        $target->collect(['alpha' => $first, 'beta' => $second], false);

        self::assertSame(
            [$first, $second],
            $target->messages,
            'String-keyed batches must append by value without key collisions.',
        );
    }

    public function testCollectCompletesTheCaptureWithMessagesOfALaterFinalFlush(): void
    {
        $db = $this->makeSqliteApplication();

        $module = $this->bootstrapIsolatedModule();

        $target = $module->getLogTarget();

        Yii::$app->trigger(Application::EVENT_BEFORE_REQUEST);
        Yii::$app->mailer->compose()
            ->setFrom('app@example.com')
            ->setTo('ada@example.com')
            ->setSubject('First')
            ->setTextBody('text')
            ->send();

        $db->createCommand("SELECT 'first'")->queryScalar();

        Yii::getLogger()->flush(true);

        $first = $target->loadSnapshot($target->tag);

        // the session of the application writes its row in a shutdown function, after the error handler flushed.
        $db->createCommand("SELECT 'late'")->queryScalar();

        Yii::debug('late dump');
        Yii::getLogger()->flush(true);

        $completed = $target->loadSnapshot($target->tag);

        self::assertNotNull(
            $first,
            'The first final flush must write the capture.',
        );
        self::assertNotNull(
            $completed,
            'The completed capture must stay readable.',
        );
        self::assertSame(
            [1, 2],
            [$first->summary->sqlCount, $completed->summary->sqlCount],
            'The summary must count the queries of both flushes.',
        );
        self::assertSame(
            [
                "SELECT 'first'",
                "SELECT 'late'",
            ],
            array_column(self::entries($completed, 'db'), 'query'),
            'Database must list the queries of both flushes.',
        );
        self::assertGreaterThan(
            count(self::entries($first, 'log')),
            count(self::entries($completed, 'log')),
            'Logs must keep the earlier messages and add the later ones.',
        );
        self::assertCount(
            count(self::entries($first, 'profiling')) + 1,
            self::entries($completed, 'profiling'),
            'Profiling must list the spans of both flushes.',
        );
        self::assertCount(
            1,
            self::entries($completed, 'dump'),
            'Dump must list a value dumped after the first flush.',
        );
        self::assertGreaterThan(
            $first->summary->processingTime,
            $completed->summary->processingTime,
            'The duration must reach the last flush.',
        );
        self::assertSame(
            [
                $first->panels['mail'] ?? null,
                $first->panels['event'] ?? null,
                $first->summary->mailFiles,
                $first->summary->time,
            ],
            [
                $completed->panels['mail'] ?? null,
                $completed->panels['event'] ?? null,
                $completed->summary->mailFiles,
                $completed->summary->time,
            ],
            'Panels that do not read the log must keep what the first flush captured.',
        );
        self::assertCount(
            1,
            $completed->summary->mailFiles,
            'The sent message must stay referenced.',
        );
    }

    public function testCollectIgnoresALaterFinalFlushWithoutMessages(): void
    {
        [$target, $cache, $counter] = $this->startWorkerRequest();

        try {
            $cache->record('get', 'current', 'hit');
            $target->collect([self::message('current')], true);

            $snapshot = $target->loadSnapshot($target->tag);

            $target->collect([], true);

            self::assertEquals(
                $snapshot,
                $target->loadSnapshot($target->tag),
                'The capture must keep the data of the request.',
            );
            self::assertSame(
                1,
                $counter->shutdownCount,
                'The collectors must not run again.',
            );
        } finally {
            $this->cleanupWorker($target);
        }
    }

    public function testCollectIgnoresWhatAWorkerLogsAfterTheRequestWasFinalized(): void
    {
        $module = $this->bootstrapBoundRequest([], sys_get_temp_dir() . '/debug-bound-' . uniqid());

        $target = $module->getLogTarget();

        Yii::$app->trigger(Application::EVENT_BEFORE_REQUEST);

        $target->collect([self::message('request')], true);

        $snapshot = $target->loadSnapshot($target->tag);

        self::assertNotNull(
            $snapshot,
            'The finalization must write the capture.',
        );

        $target->collect([self::message('worker')], true);

        self::assertEquals(
            $snapshot,
            $target->loadSnapshot($target->tag),
            'The capture must hold the request only.',
        );
        self::assertSame(
            [
                [],
                null,
            ],
            [
                $target->messages,
                $this->getInaccessibleProperty($target, 'capturedMessages'),
            ],
            'Nothing may stay in the memory of the worker.',
        );

        Yii::$app->trigger(Application::EVENT_BEFORE_REQUEST);

        $target->collect([self::message('next')], true);

        self::assertNotNull(
            $target->loadSnapshot($target->tag),
            'The next request must be captured.',
        );
    }

    public function testCollectKeepsTheFailureOfAnotherCollectorWhenTheCaptureIsCompleted(): void
    {
        $collector = new CustomCollector();

        $collector->failCapture = true;

        Yii::$app->getRequest()->setUrl('dummy');

        $target = new LogTarget(
            $this->newModuleWithIsolatedDataPath(['collectors' => ['app.example' => $collector]]),
        );

        $target->collect([self::message('first')], true);

        $collector->failCapture = false;

        $target->collect([self::message('late')], true);

        self::assertArrayHasKey(
            'app.example',
            $target->loadSnapshot($target->tag)->failures ?? [],
            'The failure the first capture recorded must stay in the completed one.',
        );
    }

    public function testCollectKeepsTheMailFilesOfTheWrittenCaptureWhenItsCompletionFails(): void
    {
        $this->makeSqliteApplication();

        $module = $this->bootstrapIsolatedModule();

        $target = $module->getLogTarget();

        Yii::$app->trigger(Application::EVENT_BEFORE_REQUEST);

        Yii::$app->mailer->compose()
            ->setFrom('app@example.com')
            ->setTo('ada@example.com')
            ->setSubject('First')
            ->setTextBody('text')
            ->send();
        Yii::getLogger()->flush(true);

        $file = $target->loadSnapshot($target->tag)?->summary->mailFiles[0] ?? '';

        unlink("{$module->dataPath}/index.lock");
        mkdir("{$module->dataPath}/index.lock");

        try {
            $target->collect([self::message('late')], true);

            self::fail(
                'An invalid lock path must make snapshot persistence fail.',
            );
        } catch (InvalidConfigException) {
            self::assertFileExists(
                "{$module->dataPath}/mail/{$file}",
                'The written capture still refers to the message.',
            );
        } finally {
            rmdir("{$module->dataPath}/index.lock");
        }
    }

    public function testCollectReleasesThePanelsOfTheWrittenCapture(): void
    {
        Yii::$app->getRequest()->setUrl('dummy');

        $collector = new CustomCollector();

        $target = new LogTarget($this->newModuleWithIsolatedDataPath(['collectors' => [$collector]]));

        $before = memory_get_usage();

        $collector->value = str_repeat('x', 8_000_000);

        $target->collect([self::message('request')], true);

        $collector->value = null;

        // the mocked file functions record what they were asked to write.
        MockerState::resetState();

        self::assertLessThan(
            4_000_000,
            memory_get_usage() - $before,
            'The payload of 8 MB must live in the storage only.',
        );
    }

    public function testCollectReportsAPanelThatFailsWhenTheCaptureIsCompleted(): void
    {
        $failing = new class extends LogCollector {
            public bool $fails = false;

            protected function snapshot(): LogSnapshot|null
            {
                return $this->fails ? throw new RuntimeException('Late failure.') : parent::snapshot();
            }
        };

        Yii::$app->getRequest()->setUrl('dummy');

        $module = $this->newModuleWithIsolatedDataPath(['collectors' => ['log' => $failing]]);

        $target = new LogTarget($module);

        $target->collect([self::message('first')], true);

        $failing->fails = true;

        $target->collect([self::message('late')], true);

        $snapshot = $target->loadSnapshot($target->tag);

        self::assertArrayHasKey(
            'log',
            $snapshot->failures ?? [],
            'The failure of the later capture must be stored.',
        );
        self::assertArrayHasKey(
            'request',
            $snapshot->panels ?? [],
            'The other panels must keep their data.',
        );
    }

    public function testCollectStoresACustomProfilingPayloadWithoutDurationAndMemory(): void
    {
        $collector = new CustomCollector();

        $collector->collectorId = 'profiling';

        Yii::$app->getRequest()->setUrl('dummy');

        $target = new LogTarget(
            $this->newModuleWithIsolatedDataPath(['collectors' => ['profiling' => $collector]]),
        );

        $target->collect([self::message('request')], true);

        $snapshot = $target->loadSnapshot($target->tag);

        self::assertNotNull(
            $snapshot,
            'The capture must be readable.',
        );
        self::assertSame(
            $collector->capture(),
            $snapshot->panels['profiling'] ?? null,
            'The payload must be stored as the collector returned it.',
        );
        self::assertSame(
            [
                null,
                null,
            ],
            [
                $snapshot->summary->processingTime,
                $snapshot->summary->peakMemory,
            ],
            'The summary must state neither value.',
        );
    }

    public function testCollectSummaryCapturesRequestTime(): void
    {
        Yii::$app
            ->getRequest()
            ->setUrl('dummy');

        $module = new Module('debug');

        $module->bootstrap(Yii::$app);

        $summary = $this->invoke(
            new LogTarget($module),
            'collectSummary',
        );

        self::assertInstanceOf(
            RequestSummary::class,
            $summary,
            'The summary must be a RequestSummary instance.',
        );
        self::assertArrayHasKey(
            'REQUEST_TIME_FLOAT',
            $_SERVER,
            'The summary must read the request time from the server superglobal.',
        );
        self::assertSame(
            $_SERVER['REQUEST_TIME_FLOAT'],
            $summary->time,
            'The summary time must match the server request time.',
        );
    }

    public function testCollectSummaryDefaultsDatabaseCountsToZeroWithoutProfileLogs(): void
    {
        Yii::$app
            ->getRequest()
            ->setUrl('dummy');

        $module = new class ('debug') extends Module {
            protected function coreCollectors(): array
            {
                return [];
            }
        };

        $module->dataPath = sys_get_temp_dir() . '/debug-logtarget-' . uniqid();

        $summary = $this->invoke(
            new LogTarget($module),
            'collectSummary',
        );

        self::assertInstanceOf(
            RequestSummary::class,
            $summary,
            'The summary must be a RequestSummary instance.',
        );
        self::assertSame(
            0,
            $summary->sqlCount,
            'Missing DB panel must report zero SQL queries.',
        );
        self::assertSame(
            0,
            $summary->excessiveCallersCount,
            'Missing DB panel must report zero excessive callers.',
        );

        $this->cleanupDataPath($module);
    }

    public function testCollectSummaryKeepsAWebRequestSentWithTheConsoleMethodAWebRequest(): void
    {
        Yii::$app
            ->getRequest()
            ->setUrl('/site/index');

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['_method'] = 'CONSOLE';

        $module = new Module('debug');

        $module->bootstrap(Yii::$app);

        $summary = $this->invoke(
            new LogTarget($module),
            'collectSummary',
        );

        self::assertInstanceOf(
            RequestSummary::class,
            $summary,
            'The summary must be captured.',
        );
        self::assertSame(
            'CONSOLE',
            $summary->method,
            'The overridden method must be stored as the request reports it.',
        );
        self::assertFalse(
            ConsoleColumn::matches(HistoryRow::fromSummary($summary)),
            'History must not mark the web request as a console run.',
        );
    }

    public function testCollectSummaryNormalizesIntegerRequestTimeToFloat(): void
    {
        Yii::$app
            ->getRequest()
            ->setUrl('dummy');

        $_SERVER['REQUEST_TIME_FLOAT'] = 123;

        $module = new Module('debug');

        $module->bootstrap(Yii::$app);

        $summary = $this->invoke(
            new LogTarget($module),
            'collectSummary',
        );

        self::assertInstanceOf(
            RequestSummary::class,
            $summary,
            'The summary must be a RequestSummary instance.',
        );
        self::assertSame(
            123.0,
            $summary->time,
            'Integer server timestamps must satisfy the float summary contract.',
        );
    }

    public function testCollectSummaryReadsSqlCountFromDbCollector(): void
    {
        Yii::$app
            ->getRequest()
            ->setUrl('dummy');

        $module = $this->newModuleWithIsolatedDataPath();

        $logTarget = new LogTarget($module);

        $logTarget->messages = [
            [
                'SELECT 1',
                Logger::LEVEL_PROFILE_BEGIN,
                'yii\db\Command::query',
                0.0,
                [],
                0,
            ],
            [
                'SELECT 1',
                Logger::LEVEL_PROFILE_END,
                'yii\db\Command::query',
                0.001,
                [],
                0,
            ],
            [
                'SELECT 2',
                Logger::LEVEL_PROFILE_BEGIN,
                'yii\db\Command::query',
                0.002,
                [],
                0,
            ],
            [
                'SELECT 2',
                Logger::LEVEL_PROFILE_END,
                'yii\db\Command::query',
                0.003,
                [],
                0,
            ],
        ];

        $module
            ->getCollectorCoordinator()
            ->startup();

        $summary = $this->invoke(
            $logTarget,
            'collectSummary',
        );

        $module
            ->getCollectorCoordinator()
            ->shutdown();

        self::assertInstanceOf(
            RequestSummary::class,
            $summary,
            'The summary must be a RequestSummary instance.',
        );
        self::assertSame(
            2,
            $summary->sqlCount,
            'The DB panel must report the correct number of SQL queries.',
        );

        $this->cleanupDataPath($module);
    }

    public function testCollectSummaryReadsTheRequestTimeOfTheBoundRequestInsteadOfAStaleServerVariable(): void
    {
        $received = microtime(true);

        $module = $this->bootstrapBoundRequest(['REQUEST_TIME_FLOAT' => $received]);

        $summary = $this->invoke($module->getLogTarget(), 'collectSummary');

        self::assertInstanceOf(
            RequestSummary::class,
            $summary,
            'The summary must be captured.',
        );
        self::assertSame(
            $received,
            $summary->time,
            'The time must be the one of the bound request, not the start of the worker.',
        );
    }

    public function testCollectSummaryRedactsSensitiveQueryValues(): void
    {
        Yii::$app
            ->getRequest()
            ->setUrl(
                '/debug?DATABASE_URL=postgres%3A%2F%2Fuser%3Asecret%40example.test%2Fapp&DATABASE_HOST=db.internal',
            );

        $module = new Module('debug');

        $module->bootstrap(Yii::$app);

        $summary = $this->invoke(
            new LogTarget($module),
            'collectSummary',
        );

        self::assertInstanceOf(
            RequestSummary::class,
            $summary,
            'The summary must be captured.',
        );
        self::assertStringNotContainsString(
            'user%3Asecret',
            $summary->url,
            'Manifest URLs must not retain query secrets.',
        );
        self::assertStringContainsString(
            'DATABASE_URL=%5Bredacted%5D',
            $summary->url,
            'The redaction marker must remain visible.',
        );
        self::assertStringContainsString(
            'DATABASE_HOST=db.internal',
            $summary->url,
            'Non-credential query values must remain available in manifest URLs.',
        );
    }

    public function testCollectWritesACompleteCaptureWhenTheStorageLostTheFirst(): void
    {
        Yii::$app->getRequest()->setUrl('dummy');

        $module = $this->newModuleWithIsolatedDataPath();

        $target = new LogTarget($module);

        $target->collect([self::message('first')], true);

        unlink("{$module->dataPath}/{$target->tag}.json");

        $target->collect([self::message('late')], true);

        $snapshot = $target->loadSnapshot($target->tag);

        self::assertNotNull(
            $snapshot,
            'The later flush must write a capture.',
        );
        self::assertSame(
            ['first', 'late'],
            array_column(self::entries($snapshot, 'log'), 'message'),
            'Logs must hold the messages of both flushes.',
        );
        self::assertArrayHasKey(
            'request',
            $snapshot->panels,
            'The panels that do not read the log must be captured again.',
        );
    }

    public function testEvictedMailCleanupIsSkippedWithoutAMailCollector(): void
    {
        $module = new class ('debug') extends Module {
            protected function coreCollectors(): array
            {
                return [];
            }
        };

        $logTarget = new LogTarget($module);

        $evicted = $this->requestSummary(
            'tag-evicted',
            [
                'mailCount' => 1,
                'mailFiles' => ['gone.eml'],
            ],
        );

        $this->invoke(
            $logTarget,
            'removeMailFiles',
            [$evicted],
        );

        self::assertNull(
            $module->getCollectorCoordinator()->collector('mail'),
            'The fixture must register no mail collector.',
        );
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testExportAppliesConfiguredFileModeToJsonSnapshot(): void
    {
        Yii::$app
            ->getRequest()
            ->setUrl('dummy');

        $module = $this->newModuleWithIsolatedDataPath();

        $module->fileMode = 0o600;

        $logTarget = new LogTarget($module);

        $logTarget->export();

        $permissions = fileperms("{$module->dataPath}/{$logTarget->tag}.json");

        self::assertIsInt(
            $permissions,
            'The file permissions must be an integer.',
        );
        self::assertSame(
            0o600,
            $permissions & 0o777,
            'The file must have the correct permissions.',
        );

        $this->cleanupDataPath($module);
    }

    public function testExportCapturesPanelFailureAsExceptionSnapshot(): void
    {
        Yii::$app
            ->getRequest()
            ->setUrl('dummy');

        $module = $this->newModuleWithIsolatedDataPath();

        $module->panels = [
            'broken' => new class extends Panel {
                public function capture(): PanelSnapshot|null
                {
                    throw new Exception('panel capture failure');
                }
            },
        ];

        $logTarget = new LogTarget($module);

        $logTarget->export();

        $summary = $logTarget->loadTagToPanels($logTarget->tag);

        self::assertInstanceOf(
            RequestSummary::class,
            $summary,
            'The summary must be a RequestSummary instance.',
        );
        self::assertInstanceOf(
            ExceptionSnapshot::class,
            $module->panels['broken']->getError(),
            'The broken panel must carry an exception snapshot.',
        );
        self::assertSame(
            'panel capture failure',
            $module->panels['broken']->getError()->getMessage(),
            'The broken panel must carry the correct exception message.',
        );

        $this->cleanupDataPath($module);
    }

    public function testExportDetachesTheCollectorsTheModuleAttached(): void
    {
        Yii::$app
            ->getRequest()
            ->setUrl('dummy');

        $component = new CompatibleManager();

        Yii::$app->set('inertia', $component);

        $module = $this->newModuleWithIsolatedDataPath(
            [
                'collectors' => ['app.example' => new DispatchingCollector()],
                'dispatchers' => ['app.example' => 'inertia'],
            ],
        );

        $module->getDispatcherAttacher()->attach(Yii::$app);

        self::assertNotNull(
            $component->eventDispatcher,
            'The collector must be attached before the capture is written.',
        );

        (new LogTarget($module))->export();

        self::assertNull(
            $component->eventDispatcher,
            'Writing the capture must detach the collector from the component.',
        );

        $module->getDispatcherAttacher()->attach(Yii::$app);

        unlink("{$module->dataPath}/index.lock");
        mkdir("{$module->dataPath}/index.lock");

        try {
            (new LogTarget($module))->export();

            self::fail(
                'An invalid lock path must make snapshot persistence fail.',
            );
        } catch (InvalidConfigException) {
            self::assertNull(
                $component->eventDispatcher,
                'A failed write must still detach the collector.',
            );
        } finally {
            rmdir("{$module->dataPath}/index.lock");

            $this->cleanupDataPath($module);
        }
    }

    public function testExportDoesNotPersistRequestSecretsToJson(): void
    {
        $request = Yii::$app->getRequest();

        $request->setUrl('/login?token=query-secret');
        $request->setRawBody('{"password":"body-secret"}');
        $request->setBodyParams(['password' => 'body-secret']);
        $request->getHeaders()->set('Authorization', 'Bearer header-secret');

        $module = $this->newModuleWithIsolatedDataPath();

        $logTarget = new LogTarget($module);

        $logTarget->export();

        $json = file_get_contents("{$module->dataPath}/{$logTarget->tag}.json");

        self::assertIsString(
            $json,
            'The persisted snapshot must be readable.',
        );
        self::assertStringNotContainsString(
            'query-secret',
            $json,
            'Persisted URLs must not contain query secrets.',
        );
        self::assertStringNotContainsString(
            'body-secret',
            $json,
            'Persisted bodies must not contain body secrets.',
        );
        self::assertStringNotContainsString(
            'header-secret',
            $json,
            'Persisted headers must not contain credentials.',
        );
        self::assertStringContainsString(
            '[redacted]',
            $json,
            'Persisted snapshots must retain an explicit marker.',
        );

        $this->cleanupDataPath($module);
    }

    public function testExportFailureDuringSummaryClearsWorkerState(): void
    {
        $failure = new RuntimeException(
            'Synthetic summary failure.',
        );

        [$target, $cache, $counter, $component, $dispatcher] = $this->startWorkerRequest($failure);

        try {
            $failedTag = $target->tag;

            self::assertSame(
                $dispatcher,
                $component->eventDispatcher,
                'The first request must attach its dispatcher.',
            );

            $this->failWorkerCapture($target, $cache, $failure);

            self::assertSame(
                1,
                $counter->shutdownCount,
                'The failed cycle must stop each collector once.',
            );
            self::assertNull(
                $cache->capture(),
                'The failed collector must be inactive.',
            );
            self::assertNull(
                $component->eventDispatcher,
                'A summary failure must detach the dispatcher.',
            );
            self::assertSame(
                [],
                $target->messages,
                'The failed capture must release buffered messages.',
            );
            $target->collect([], true);

            self::assertNull(
                $target->loadSnapshot($failedTag),
                'A failed summary must not publish a snapshot, not even an empty one at shutdown.',
            );
        } finally {
            $this->cleanupWorker($target);
        }
    }

    public function testExportIsolatesWorkerRequestsAfterSummaryFailure(): void
    {
        $failure = new RuntimeException(
            'Synthetic summary failure.',
        );

        [$target, $cache, $counter, $component, $dispatcher] = $this->startWorkerRequest($failure);

        $app = Yii::$app;

        $disabled = new LogTarget($target->module, ['enabled' => false]);

        $app
            ->getLog()
            ->targets['disabled'] = $disabled;

        try {
            $failedTag = $target->tag;

            $this->failWorkerCapture($target, $cache, $failure);

            $app->trigger(Application::EVENT_BEFORE_REQUEST);

            self::assertNotSame(
                $failedTag,
                $target->tag,
                'The next request must rotate its tag.',
            );
            self::assertSame(
                2,
                $counter->startupCount,
                'The next request must restart the collectors.',
            );
            self::assertSame(
                ['operations' => []],
                $cache->capture(),
                'The new collector cycle must start empty.',
            );
            self::assertSame(
                $dispatcher,
                $component->eventDispatcher,
                'The next request must reattach the dispatcher.',
            );
            self::assertFalse(
                $disabled->enabled,
                'Application-disabled targets must stay disabled.',
            );
            self::assertSame(
                [],
                $target->messages,
                'The next request must start without buffered messages.',
            );

            $cache->record('get', 'second', 'hit');
            $target->collect([self::message('second')], true);

            self::assertSame(
                ['operations' => [['get', 'second', 'hit']]],
                $target->loadSnapshot($target->tag)?->panels['cache'] ?? null,
                'Only the second request may contribute data.',
            );
            self::assertSame(
                2,
                $counter->shutdownCount,
                'Each request must stop the collector exactly once.',
            );
        } finally {
            $this->cleanupWorker($target);
        }
    }

    public function testExportKeepsTheCurrentWorkerSnapshotAndStopsCollectorsOnce(): void
    {
        [$target, $cache, $counter, $component] = $this->startWorkerRequest();

        try {
            $cache->record('get', 'current', 'hit');
            $target->collect([self::message('current')], true);

            $snapshot = $target->loadSnapshot($target->tag);

            self::assertNotNull(
                $snapshot,
                'The successful capture must be readable.',
            );
            self::assertSame(
                202,
                $snapshot->summary->statusCode,
                'The synthetic summary must reach storage.',
            );
            self::assertSame(
                ['operations' => [['get', 'current', 'hit']]],
                $snapshot->panels['cache'] ?? null,
                'The snapshot must retain the data captured before shutdown.',
            );
            self::assertSame(
                1,
                $counter->shutdownCount,
                'The successful cycle must stop each collector once.',
            );
            self::assertNull(
                $cache->capture(),
                'The successful collector must be inactive.',
            );
            self::assertNull(
                $component->eventDispatcher,
                'A successful export must detach the dispatcher.',
            );
            self::assertSame(
                [],
                $target->messages,
                'The successful capture must release buffered messages.',
            );
        } finally {
            $this->cleanupWorker($target);
        }
    }

    public function testExportKeepsTheRetainedMailOfAStoreWithAnotherDataPath(): void
    {
        Yii::$app
            ->getRequest()
            ->setUrl('dummy');

        $runtime = sys_get_temp_dir() . '/debug-stores-' . uniqid();

        $red = new Module('red', null, ['dataPath' => "{$runtime}/red"]);
        $blue = new Module('blue', null, ['dataPath' => "{$runtime}/blue"]);

        $redMail = self::mailCollectorOf($red)->getMailPath();

        mkdir($redMail, 0o777, true);
        file_put_contents("{$redMail}/receipt.eml", 'message');
        touch("{$redMail}/receipt.eml", time() - 90_000);

        $this->writeDebugSnapshot(
            $red,
            'red-tag',
            [],
            [
                'mailCount' => 1,
                'mailFiles' => ['receipt.eml'],
            ],
        );

        $blue
            ->getCollectorCoordinator()
            ->startup();

        (new LogTarget($blue))->export();

        self::assertNotSame(
            $redMail,
            self::mailCollectorOf($blue)->getMailPath(),
            'Each store must keep its mail in its own directory.',
        );
        self::assertFileExists(
            "{$redMail}/receipt.eml",
            'Another store must not delete mail its own capture still references.',
        );

        $this->cleanupDataPath($red);
        $this->cleanupDataPath($blue);

        @rmdir($runtime);
    }

    public function testExportRemovesCapturedMailWhenSnapshotPersistenceFails(): void
    {
        Yii::$app
            ->getRequest()
            ->setUrl('dummy');

        $module = $this->newModuleWithIsolatedDataPath();

        $mailCollector = $module
            ->getCollectorCoordinator()
            ->collector('mail');

        self::assertInstanceOf(
            MailCollector::class,
            $mailCollector,
            'Mail collector must be registered.',
        );

        $mailPath = "{$module->dataPath}/mail";
        $mailCollector->mailPath = $mailPath;

        mkdir($mailPath, recursive: true);
        file_put_contents("{$mailPath}/orphan.eml", 'message');
        mkdir("{$module->dataPath}/index.lock");

        $module->getCollectorCoordinator()->startup();

        $this->setInaccessibleProperty(
            $mailCollector,
            'messages',
            [['file' => 'orphan.eml']],
        );

        try {
            (new LogTarget($module))->export();

            self::fail(
                'An invalid lock path must make snapshot persistence fail.',
            );
        } catch (InvalidConfigException $exception) {
            self::assertStringContainsString(
                'Unable to open debug data lock file',
                $exception->getMessage(),
                'Mail cleanup must preserve the snapshot persistence failure.',
            );
        }

        self::assertFileDoesNotExist(
            "{$mailPath}/orphan.eml",
            'A failed snapshot commit must not leave its captured mail file behind.',
        );

        rmdir("{$module->dataPath}/index.lock");

        $this->cleanupDataPath($module);
    }

    public function testExportResetsCorruptManifest(): void
    {
        Yii::$app
            ->getRequest()
            ->setUrl('dummy');

        $module = $this->newModuleWithIsolatedDataPath();

        file_put_contents(
            "{$module->dataPath}/index.json",
            'null',
        );

        $logTarget = new LogTarget($module);

        $logTarget->export();

        self::assertArrayHasKey(
            $logTarget->tag,
            $logTarget->loadManifest(),
            'The manifest must contain the current log target tag.',
        );

        $this->cleanupDataPath($module);
    }

    public function testExportWritesTheVersionedJsonEnvelope(): void
    {
        Yii::$app
            ->getRequest()
            ->setUrl('dummy');

        $module = $this->newModuleWithIsolatedDataPath();

        $logTarget = new LogTarget($module);

        $logTarget->export();

        $contents = file_get_contents("{$module->dataPath}/{$logTarget->tag}.json");

        self::assertIsString(
            $contents,
            'The snapshot file must be readable as a string.',
        );

        $snapshot = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray(
            $snapshot,
            'The snapshot file must decode to an object.',
        );
        self::assertSame(
            DebugSnapshot::VERSION,
            $snapshot['version'] ?? null,
            'The envelope must carry the current storage version.',
        );
        self::assertArrayHasKey(
            'panels',
            $snapshot,
            'The envelope must carry the panel payloads.',
        );
        self::assertArrayHasKey(
            'summary',
            $snapshot,
            'The envelope must carry the manifest summary.',
        );
        self::assertArrayHasKey(
            'failures',
            $snapshot,
            'The envelope must carry the isolated panel failures.',
        );

        $loadedSnapshot = $logTarget->loadSnapshot($logTarget->tag);

        self::assertInstanceOf(
            DebugSnapshot::class,
            $loadedSnapshot,
            'Snapshot envelopes must be readable without hydrating mutable panel instances.',
        );
        self::assertSame(
            $logTarget->tag,
            $loadedSnapshot->summary->tag,
            'The immutable snapshot reader must preserve the requested tag.',
        );
        self::assertNull(
            $logTarget->loadSnapshot('missing-tag'),
            'Unknown tags must return null from the immutable snapshot reader.',
        );

        $this->cleanupDataPath($module);
    }

    /**
     * @param class-string $class Library class exposing the stable entry point.
     * @param 'protected'|'public' $visibility Access required by consumers or subclasses.
     */
    #[TestWith([LogTarget::class, 'collectSummary', 'protected'])]
    #[TestWith([LogTarget::class, 'getExcessiveDbCallersCount', 'protected'])]
    public function testExtensionEntryPointsRetainVisibility(string $class, string $method, string $visibility): void
    {
        $entry = new ReflectionMethod($class, $method);

        self::assertTrue(
            $visibility === 'public' ? $entry->isPublic() : $entry->isProtected(),
            "{$class}::{$method} must retain {$visibility} access for consuming applications.",
        );
    }

    public function testLoadManifestReturnsEmptyArrayForCorruptJson(): void
    {
        $module = $this->newModuleWithIsolatedDataPath();

        file_put_contents(
            "{$module->dataPath}/index.json",
            'not-json',
        );

        self::assertSame(
            [],
            (new LogTarget($module))->loadManifest(),
            'Corrupt manifest JSON must be treated as an empty manifest.',
        );

        $this->cleanupDataPath($module);
    }

    public function testLoadTagDropsPanelsAbsentFromSnapshot(): void
    {
        $module = $this->newModuleWithIsolatedDataPath();

        $module->panels = ['orphan' => new Panel()];

        $this->writeDebugSnapshot(
            $module,
            'tag-empty',
            [],
        );

        (new LogTarget($module))->loadTagToPanels('tag-empty');

        self::assertArrayNotHasKey(
            'orphan',
            $module->panels,
            'Panels absent from the snapshot must be dropped from the module.',
        );

        $this->cleanupDataPath($module);
    }

    public function testLoadTagIsolatesInvalidPanelPayload(): void
    {
        $module = $this->newModuleWithIsolatedDataPath();

        $configPanel = new ConfigPanel();

        $configPanel->id = 'config';
        $module->panels = ['config' => $configPanel];

        $this->writeDebugSnapshot(
            $module,
            'invalid-panel',
            ['config' => ConfigSnapshot::capture([])],
        );

        $file = "{$module->dataPath}/invalid-panel.json";

        $snapshot = json_decode(
            (string) file_get_contents($file),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        self::assertIsArray(
            $snapshot,
            'The snapshot file must decode to an array.',
        );

        $panels = $snapshot['panels'] ?? null;

        self::assertIsArray(
            $panels,
            'The panels must decode to an array.',
        );

        $panels['config'] = ['unexpected' => true];
        $snapshot['panels'] = $panels;

        file_put_contents(
            $file,
            json_encode($snapshot, JSON_THROW_ON_ERROR),
        );

        $summary = (new LogTarget($module))->loadTagToPanels('invalid-panel');

        self::assertInstanceOf(
            RequestSummary::class,
            $summary,
            "The summary must be a 'RequestSummary' instance.",
        );
        self::assertInstanceOf(
            ExceptionSnapshot::class,
            $configPanel->getError(),
            "The error must be an 'ExceptionSnapshot' instance.",
        );

        $this->cleanupDataPath($module);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testLoadTagKeepsExplicitlyDisabledPanelsAbsent(bool $failureOnly): void
    {
        $module = $this->newModuleWithIsolatedDataPath(['panels' => ['log' => ['enabled' => false]]]);

        try {
            $this->writeDebugSnapshot(
                $module,
                'disabled-log',
                $failureOnly
                    ? []
                    : [
                        'log' => LogSnapshot::capture([['Synthetic entry', Logger::LEVEL_INFO, 'application', 0.0, []]]),
                    ],
                failures: $failureOnly
                    ? ['log' => new RuntimeException('Synthetic capture failure.')]
                    : [],
            );

            (new LogTarget($module))->loadTagToPanels('disabled-log');

            self::assertArrayNotHasKey(
                'log',
                $module->panels,
                'Loading must honor explicitly disabled panels.',
            );
        } finally {
            $this->cleanupDataPath($module);
        }
    }

    public function testLoadTagRejectsCorruptJson(): void
    {
        $module = $this->newModuleWithIsolatedDataPath();

        file_put_contents(
            "{$module->dataPath}/corrupt.json",
            'corrupt',
        );

        self::assertNull(
            (new LogTarget($module))->loadTagToPanels('corrupt'),
            "Corrupt snapshot JSON must be rejected and return 'null'.",
        );

        $this->cleanupDataPath($module);
    }

    public function testLoadTagRejectsIncompatibleStorageVersion(): void
    {
        $module = $this->newModuleWithIsolatedDataPath();

        file_put_contents(
            "{$module->dataPath}/old.json",
            '{"version":2,"summary":{},"panels":{},"failures":{}}',
        );

        self::assertNull(
            (new LogTarget($module))->loadTagToPanels('old'),
            "Incompatible snapshot storage version must be rejected and return 'null'.",
        );

        $this->cleanupDataPath($module);
    }

    public function testLoadTagRetainsFallbackForUnconfiguredSupportedPayload(): void
    {
        $module = $this->newModuleWithIsolatedDataPath();

        unset($module->panels['log']);

        try {
            $this->writeDebugSnapshot(
                $module,
                'fallback-log',
                ['log' => LogSnapshot::capture([])],
            );

            (new LogTarget($module))->loadTagToPanels('fallback-log');

            self::assertInstanceOf(
                JsonPanel::class,
                $module->panels['log'] ?? null,
                'Available payloads must retain raw fallbacks.',
            );
        } finally {
            $this->cleanupDataPath($module);
        }
    }

    public function testLoadTagSkipsOrphanTimelinePayloadAndFailure(): void
    {
        $module = $this->newModuleWithIsolatedDataPath();

        $this->writeDebugSnapshot(
            $module,
            'orphan-timeline',
            ['timeline' => new TimelineSnapshot(1_700_000_000.0, 1_700_000_000.1, 1024)],
            failures: ['timeline' => new RuntimeException('Timeline capture failure.')],
        );

        $summary = (new LogTarget($module))->loadTagToPanels('orphan-timeline');

        self::assertInstanceOf(
            RequestSummary::class,
            $summary,
            'An orphan Timeline payload must not prevent the remaining snapshot from loading.',
        );
        self::assertArrayNotHasKey(
            'timeline',
            $module->panels,
            'Stored Timeline data must not resurrect a raw JSON panel when Timeline is not configured.',
        );

        $this->cleanupDataPath($module);
    }

    public function testLogPanelCapturesClosureArgumentsAsReadableText(): void
    {
        Yii::$app->getRequest()->setUrl('dummy');

        $module = $this->newModuleWithIsolatedDataPath();

        $module->bootstrap(Yii::$app);

        $logTarget = $module->logTarget;

        self::assertInstanceOf(
            LogTarget::class,
            $logTarget,
            'The module must register a log target.',
        );

        Yii::$app
            ->log
            ->getLogger()
            ->messages = [];

        Yii::debug(
            'qwe',
        );
        Yii::warning(
            'asd',
        );
        Yii::info(
            [
                'test_callback' => static function (string $argument): string {
                    return $argument . 'result';
                },
            ],
        );

        Yii::$app
            ->log
            ->getLogger()
            ->flush(true);

        $manifest = $logTarget->loadManifest();

        $summary = reset($manifest);

        self::assertInstanceOf(
            RequestSummary::class,
            $summary,
            'The manifest must contain a request summary.',
        );

        $logTarget->loadTagToPanels($summary->tag);

        $logPanel = $module->panels['log'] ?? null;

        self::assertInstanceOf(
            LogPanel::class,
            $logPanel,
            'The log panel must be an instance of LogPanel.',
        );

        $rows = $logPanel->getMessages();

        self::assertCount(
            3,
            $rows,
            'Every flushed message must survive the JSON round-trip.',
        );
        self::assertSame(
            'qwe',
            $rows[0]->message,
            'First message must round-trip verbatim.',
        );
        self::assertSame(
            Logger::LEVEL_TRACE,
            $rows[0]->level,
            'First message keeps its trace level.',
        );
        self::assertSame(
            'asd',
            $rows[1]->message,
            'Second message must round-trip verbatim.',
        );
        self::assertSame(
            Logger::LEVEL_WARNING,
            $rows[1]->level,
            'Second message keeps its warning level.',
        );
        self::assertStringContainsString(
            'test_callback',
            $rows[2]->message,
            'Closure key must stay readable.',
        );
        self::assertStringContainsString(
            'function (string $argument)',
            $rows[2]->message,
            'Closure signature must stay readable.',
        );
        self::assertSame(
            Logger::LEVEL_INFO,
            $rows[2]->level,
            'Third message keeps its info level.',
        );

        $this->cleanupDataPath($module);
    }

    public function testManifestGarbageCollectionDeletesExpiredJsonSnapshots(): void
    {
        $module = $this->newModuleWithIsolatedDataPath();

        $module->historySize = 2;

        for ($index = 0; $index < 13; ++$index) {
            $this->writeDebugSnapshot(
                $module,
                "tag-{$index}",
                [],
            );
        }

        $manifest = (new LogTarget($module))->loadManifest();

        self::assertCount(
            2,
            $manifest,
            'The manifest must retain only the two most recent snapshots.',
        );
        self::assertFileDoesNotExist(
            "{$module->dataPath}/tag-0.json",
            'The oldest snapshot must be deleted.',
        );
        self::assertFileExists(
            "{$module->dataPath}/tag-12.json",
            'The most recent snapshot must be retained.',
        );

        $this->cleanupDataPath($module);
    }

    public function testManifestGarbageCollectionDeletesExpiredMailFiles(): void
    {
        Yii::$app
            ->getRequest()
            ->setUrl('dummy');

        $module = $this->newModuleWithIsolatedDataPath();

        $module->historySize = 1;
        $mailPath = "{$module->dataPath}/mail";

        $mailCollector = $module
            ->getCollectorCoordinator()
            ->collector('mail');

        self::assertInstanceOf(
            MailCollector::class,
            $mailCollector,
            'Mail collector must be registered by default.',
        );

        $mailCollector->mailPath = $mailPath;

        @mkdir($mailPath, 0o777, true);

        $logTarget = new LogTarget($module);

        for ($index = 0; $index < 15; ++$index) {
            $file = "message-{$index}.eml";

            file_put_contents(
                "{$mailPath}/{$file}",
                'message',
            );

            $module
                ->getCollectorCoordinator()
                ->startup();

            $this->setInaccessibleProperty(
                $mailCollector,
                'messages',
                [['file' => $file]],
            );

            $logTarget->beginRequest();

            $logTarget->tag = "mail-tag-{$index}";

            $logTarget->export();
        }

        self::assertFileDoesNotExist(
            "{$mailPath}/message-0.eml",
            'The oldest mail file must be deleted.',
        );
        self::assertFileExists(
            "{$mailPath}/message-14.eml",
            'The most recent mail file must be retained.',
        );

        $this->cleanupDataPath($module);
    }

    public function testReconcileMailFilesDeletesOnlyUnreferencedOldFiles(): void
    {
        $module = $this->newModuleWithIsolatedDataPath();

        $mailCollector = $module
            ->getCollectorCoordinator()
            ->collector('mail');

        self::assertInstanceOf(
            MailCollector::class,
            $mailCollector,
            'Mail collector must be registered.',
        );

        $mailPath = "{$module->dataPath}/mail";
        $mailCollector->mailPath = $mailPath;

        @mkdir($mailPath, 0o777, true);

        $keep = "{$mailPath}/keep.eml";
        $remove = "{$mailPath}/remove.eml";

        file_put_contents($keep, 'keep');
        file_put_contents($remove, 'remove');
        touch($keep, time() - 90_000);
        touch($remove, time() - 90_000);

        $this->writeDebugSnapshot(
            $module,
            'mail-reference',
            [],
            ['mailFiles' => ['keep.eml']],
        );

        $target = new LogTarget($module);

        $store = SnapshotStore::forModule($module);

        $this->invoke(
            $target,
            'reconcileMailFiles',
            [$store->loadManifest()],
        );

        self::assertFileExists(
            $keep,
            'Manifest-referenced mail must be retained.',
        );
        self::assertFileDoesNotExist(
            $remove,
            'Unreferenced old mail must be deleted.',
        );

        $this->cleanupDataPath($module);
    }

    public function testReconcileMailFilesIsSkippedWithoutAMailCollector(): void
    {
        $module = new class ('debug') extends Module {
            protected function coreCollectors(): array
            {
                return [];
            }
        };

        $this->invoke(
            new LogTarget($module),
            'reconcileMailFiles',
            [[]],
        );

        self::assertNull(
            $module->getCollectorCoordinator()->collector('mail'),
            'Mail reconciliation must remain optional when the module has no mail collector.',
        );
    }

    public function testReconcileMailFilesPreservesFilesWhenManifestIsCorrupt(): void
    {
        $module = $this->newModuleWithIsolatedDataPath();

        $mailCollector = $module->getCollectorCoordinator()->collector('mail');

        self::assertInstanceOf(
            MailCollector::class,
            $mailCollector,
            'Mail collector must be registered.',
        );

        $mailPath = "{$module->dataPath}/mail";
        $mailCollector->mailPath = $mailPath;

        @mkdir($mailPath, 0o777, true);

        $orphan = "{$mailPath}/orphan.eml";

        file_put_contents($orphan, 'orphan');
        touch($orphan, time() - 90_000);
        file_put_contents("{$module->dataPath}/index.json", '{');

        $target = new LogTarget($module);

        $store = SnapshotStore::forModule($module);

        $manifest = $store->loadManifestResult();

        $this->invoke(
            $target,
            'reconcileMailFiles',
            [$manifest->error === null ? $manifest->entries : null],
        );

        self::assertFileExists(
            $orphan,
            'A corrupt manifest must not trigger destructive mail reconciliation.',
        );

        $this->cleanupDataPath($module);
    }

    public function testThrowInvalidConfigExceptionWhenLockFileCannotBeOpened(): void
    {
        Yii::$app
            ->getRequest()
            ->setUrl('dummy');

        $module = $this->newModuleWithIsolatedDataPath();

        mkdir("{$module->dataPath}/index.lock");

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(
            'Unable to open debug data lock file',
        );

        try {
            (new LogTarget($module))->export();
        } finally {
            @rmdir("{$module->dataPath}/index.lock");

            $this->cleanupDataPath($module);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->mockWebApplication();
    }

    /**
     * Bootstraps the module in a worker that started five minutes ago, which leaves its start in `$_SERVER`.
     *
     * @param array<string, mixed> $serverParams Server parameters of the bound PSR-7 request.
     * @param string $dataPath Directory of the captures.
     */
    private function bootstrapBoundRequest(array $serverParams, string $dataPath = '@runtime/debug'): Module
    {
        $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - 300.0;

        $this->mockWebApplication(
            [
                'components' => [
                    'request' => [
                        'class' => BridgeRequest::class,
                        'psr7Request' => new ServerRequest(serverParams: $serverParams),
                        'url' => '/site/about',
                    ],
                ],
            ],
        );

        $module = new Module('debug', null, ['dataPath' => $dataPath]);

        $module->bootstrap(Yii::$app);

        return $module;
    }

    /**
     * Bootstraps a module that writes into a directory of its own.
     */
    private function bootstrapIsolatedModule(): Module
    {
        // the logger outlives the application of an earlier test.
        Yii::getLogger()->messages = [];

        $module = $this->newModuleWithIsolatedDataPath();

        $module->bootstrap(Yii::$app);

        return $module;
    }

    private function cleanupDataPath(Module $module): void
    {
        $dataPath = $module->dataPath;

        if (!is_dir($dataPath)) {
            return;
        }

        $files = glob("{$dataPath}/*");

        foreach (is_array($files) ? $files : [] as $file) {
            if (is_dir($file)) {
                $nested = glob("{$file}/*");

                foreach (is_array($nested) ? $nested : [] as $nestedFile) {
                    @unlink($nestedFile);
                }

                @rmdir($file);

                continue;
            }

            @unlink($file);
        }

        @rmdir($dataPath);
    }

    private function cleanupWorker(LogTarget $target): void
    {
        $app = Yii::$app;

        unset(
            $app
                ->getLog()
                ->targets['debug'],
            $app
                ->getLog()
                ->targets['disabled'],
        );

        $this->cleanupDataPath($target->module);
    }

    /**
     * Returns the entries of one captured panel.
     *
     * @return array<array-key, mixed> Entries in capture order.
     */
    private static function entries(DebugSnapshot $snapshot, string $panel): array
    {
        $payload = $snapshot->panels[$panel] ?? null;

        $entries = is_array($payload) ? $payload['entries'] ?? null : null;

        self::assertIsArray(
            $entries,
            "Panel '{$panel}' must hold entries.",
        );

        return $entries;
    }

    private function failWorkerCapture(LogTarget $target, CacheCollector $cache, RuntimeException $failure): void
    {
        $cache->record('get', 'first', 'miss');

        try {
            $target->collect([self::message('first')], true);

            self::fail(
                'The summary error must propagate.',
            );
        } catch (RuntimeException $error) {
            self::assertSame(
                $failure,
                $error,
                'The original exception must survive cleanup.',
            );
        }
    }

    private static function mailCollectorOf(Module $module): MailCollector
    {
        $collector = $module->getCollectorCoordinator()->collector('mail');

        self::assertInstanceOf(
            MailCollector::class,
            $collector,
            'Mail collector must be registered.',
        );

        return $collector;
    }

    /**
     * Creates an application with an in-memory database and a mailer that writes files.
     */
    private function makeSqliteApplication(): Connection
    {
        $db = new Connection(['dsn' => 'sqlite::memory:']);

        $db->open();

        $this->mockWebApplication(
            [
                'components' => [
                    'db' => $db,
                    'mailer' => [
                        'class' => Mailer::class,
                        'fileTransportPath' => sys_get_temp_dir() . '/debug-mail-' . uniqid(),
                        'useFileTransport' => true,
                    ],
                    'request' => ['url' => '/site/about'],
                ],
            ],
        );

        return $db;
    }

    /**
     * @return LogMessage
     */
    private static function message(string $message): array
    {
        return [$message, Logger::LEVEL_INFO, 'application', 0.0, [], 0];
    }

    /**
     * @param array<string, mixed> $config Module configuration.
     */
    private function newModuleWithIsolatedDataPath(array $config = []): Module
    {
        $module = new Module('debug', null, $config);

        $module->dataPath = sys_get_temp_dir() . '/debug-logtarget-' . uniqid();

        @mkdir($module->dataPath, 0o777, true);

        return $module;
    }

    /**
     * Starts a synthetic request, optionally failing its first summary only.
     *
     * @return array{LogTarget, CacheCollector, CustomCollector, CompatibleManager, DispatchingCollector}
     */
    private function startWorkerRequest(RuntimeException|null $failure = null): array
    {
        $cache = new CacheCollector();
        $counter = new CustomCollector();

        $counter->collectorId = 'counter';

        $dispatcher = new DispatchingCollector();
        $component = new CompatibleManager();

        $app = Yii::$app;

        $app->set('example', $component);

        $config = [
            'collectors' => [
                $cache,
                $counter,
                $dispatcher,
            ],
            'dataPath' => sys_get_temp_dir() . '/debug-worker-' . uniqid(),
            'dispatchers' => ['app.example' => 'example'],
        ];

        $module = new class ('debug', null, $config) extends Module {
            protected function coreCollectors(): array
            {
                return [];
            }

            protected function corePanels(): array
            {
                return [];
            }
        };
        $target = new class ($module) extends LogTarget {
            public RuntimeException|null $failure = null;

            protected function collectSummary(): RequestSummary
            {
                if ($this->failure !== null) {
                    $failure = $this->failure;

                    $this->failure = null;

                    throw $failure;
                }

                return RequestSummary::create($this->tag)->withResponse(202);
            }
        };

        $target->failure = $failure;

        $module->bootstrap($app);
        $app->trigger(Application::EVENT_BEFORE_REQUEST);

        return [
            $target,
            $cache,
            $counter,
            $component,
            $dispatcher,
        ];
    }
}
