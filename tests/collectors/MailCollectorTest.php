<?php

declare(strict_types=1);

namespace yii\debug\tests\collectors;

use DateTimeImmutable;

use PHPForge\Debug\Panel\Mail\MailEntry;
use PHPUnit\Framework\Attributes\Group;
use Stringable;
use Xepozz\InternalMocker\MockerState;
use Yii;
use yii\base\Event;
use yii\debug\collectors\MailCollector;
use yii\debug\exception\Message;
use yii\debug\Module;
use yii\debug\tests\support\Captured;
use yii\debug\tests\support\TestCase;
use yii\log\Logger;
use yii\mail\{BaseMailer, MailEvent, MessageInterface};
use yii\symfonymailer\{Mailer, Message as SymfonyMessage};

use function array_column;
use function fileperms;
use function glob;
use function sys_get_temp_dir;
use function touch;
use function uniqid;

use const DIRECTORY_SEPARATOR;

/**
 * Unit tests for {@see MailCollector} covering the mailer listener capture, the recipient-list flattening, the mail
 * directory of each store, the `.eml` file bookkeeping with its reported cleanup failures, and the startup/shutdown
 * lifecycle.
 *
 * @phpstan-import-type LogMessage from Logger
 */
#[Group('collector')]
#[Group('mail')]
final class MailCollectorTest extends TestCase
{
    public function testAddMoreInformationIsNoOpForNonSymfonyMessages(): void
    {
        $collector = $this->makeCollector();

        $messageData = ['existing' => 'kept'];

        $args = [self::createStub(MessageInterface::class)];

        $args[1] = &$messageData;

        $this->invoke(
            $collector,
            'addMoreInformation',
            $args,
        );

        self::assertArrayNotHasKey(
            'body',
            $messageData,
            "Non-Symfony path must not add a 'body' slot.",
        );
        self::assertArrayNotHasKey(
            'headers',
            $messageData,
            "Non-Symfony path must not add a 'headers' slot.",
        );
        self::assertArrayNotHasKey(
            'time',
            $messageData,
            "Non-Symfony path must not add a 'time' slot.",
        );
    }

    public function testAddMoreInformationKeepsTheDateTheMessageDeclares(): void
    {
        $collector = $this->makeCollector();

        $date = new DateTimeImmutable('2026-01-02 03:04:05 UTC');
        $message = new SymfonyMessage();

        $message->setTextBody('text');
        $message->getSymfonyEmail()->date($date);

        $messageData = ['time' => 1];

        $args = [$message];

        $args[1] = &$messageData;

        $this->invoke($collector, 'addMoreInformation', $args);

        self::assertEquals(
            $date,
            $messageData['time'],
            'A declared date must replace the time the message was sent.',
        );
    }

    public function testCaptureReturnsEmptyArrayWhenNoMessagesCaptured(): void
    {
        $collector = $this->makeCollector();

        self::assertSame(
            [],
            $this->captureEntries($collector),
            'Fresh panel must produce an empty payload.',
        );
    }

    public function testCaptureReturnsNullBeforeStartup(): void
    {
        $this->mockWebApplication();

        self::assertNull(
            Captured::mail(new MailCollector()),
            'Idle collector must record nothing.',
        );
    }

    public function testConvertParamsHandlesArrayScalarAndStringableInputs(): void
    {
        $collector = $this->makeCollector();

        self::assertSame(
            'a@x.com, b@x.com',
            $this->invoke(
                $collector,
                'convertParams',
                [
                    [
                        'a@x.com' => 'Alice',
                        'b@x.com' => 'Bob',
                    ],
                ],
            ),
            'Address array must flatten to a comma-separated key list.',
        );
        self::assertSame(
            'plain@x.com',
            $this->invoke(
                $collector,
                'convertParams',
                ['plain@x.com'],
            ),
            'Scalar input must pass through unchanged.',
        );
        self::assertSame(
            'stringable@x.com',
            $this->invoke(
                $collector,
                'convertParams',
                [
                    new class implements Stringable {
                        public function __toString(): string
                        {
                            return 'stringable@x.com';
                        }
                    },
                ],
            ),
            'Stringable input must be coerced to string.',
        );
        self::assertSame(
            '',
            $this->invoke(
                $collector,
                'convertParams',
                [null],
            ),
            "Unsupported input must collapse to ''.",
        );
    }

    public function testDeleteFileStaysSilentWhenTheFileIsAlreadyGone(): void
    {
        MockerState::addCondition('yii\\debug\\collectors', 'error_log', [], true, true);

        $this->invokeStatic(
            MailCollector::class,
            'deleteFile',
            [sys_get_temp_dir() . '/yii2-debug-mail-gone-' . uniqid('', true) . '.eml'],
        );

        self::assertSame(
            [],
            MockerState::getTraces('yii\\debug\\collectors', 'error_log'),
            'A file removed by another process must not be reported.',
        );
    }

    public function testGetMailPathFollowsTheModuleDataPathWhileTheDefaultIsKept(): void
    {
        $this->mockWebApplication();

        $default = new Module('debug');
        $custom = new Module('debug', null, ['dataPath' => '@runtime/debug-blue']);

        self::assertSame(
            Yii::getAlias('@runtime/debug/mail'),
            self::mailCollector($default)->getMailPath(),
            'The default data path must keep the existing mail directory.',
        );
        self::assertSame(
            Yii::getAlias('@runtime/debug-blue') . '/mail',
            self::mailCollector($custom)->getMailPath(),
            'Another data path must get its own mail directory.',
        );
    }

    public function testGetMailPathKeepsAConfiguredDirectory(): void
    {
        $this->mockWebApplication();

        $module = new Module(
            'debug',
            null,
            [
                'collectors' => [
                    'mail' => [
                        'class' => MailCollector::class,
                        'mailPath' => '@runtime/shared-mail',
                    ],
                ],
                'dataPath' => '@runtime/debug-blue',
            ],
        );

        self::assertSame(
            Yii::getAlias('@runtime/shared-mail'),
            self::mailCollector($module)->getMailPath(),
            'A configured directory must win over the data path.',
        );
    }

    public function testGetMailPathResolvesTheDefaultWithoutAModule(): void
    {
        $this->mockWebApplication();

        self::assertSame(
            Yii::getAlias('@runtime/debug/mail'),
            (new MailCollector())->getMailPath(),
            'A collector without a module must resolve the default directory.',
        );
    }

    public function testGetMessagesFileNameDropsNonStringEntries(): void
    {
        $collector = $this->makeCollector();

        $this->setInaccessibleProperty(
            $collector,
            'messages',
            [
                ['file' => 'first.eml'],
                ['file' => 42],
                ['file' => ''],
                ['no-file-key' => 'ignored'],
                ['file' => 'second.eml'],
            ],
        );

        self::assertSame(
            ['first.eml', 'second.eml'],
            $collector->getMessagesFileName(),
            "Only string 'file' values must round-trip.",
        );
    }

    public function testIdPairsWithTheMailPanel(): void
    {
        self::assertSame(
            'mail',
            (new MailCollector())->id(),
            "Stable ID must be 'mail'.",
        );
    }

    public function testInitCapturesMessagesViaMailerAfterSendListener(): void
    {
        MockerState::addCondition(
            'yii\\debug\\collectors',
            'time',
            [],
            1_757_700_000,
            true,
        );

        $collector = $this->makeCollector();

        $path = sys_get_temp_dir() . '/yii2-debug-mail-capture-' . uniqid('', true);

        $collector->mailPath = $path;

        $captured = $this->captureSentMessage($collector);

        self::assertSame(
            'from@example.com',
            $captured->getFrom(),
            'FROM must round-trip.',
        );
        self::assertSame(
            ['to@example.com'],
            $captured->getTo(),
            'TO must round-trip.',
        );
        self::assertSame(
            'Hello',
            $captured->getSubject(),
            'SUBJECT must round-trip.',
        );
        self::assertTrue(
            $captured->isSuccessful(),
            'IS_SUCCESSFUL must round-trip.',
        );
        self::assertNotSame(
            '',
            $captured->getFile(),
            'FILE must be assigned.',
        );
        self::assertSame(
            ['cc@example.com'],
            $captured->getCc(),
            'CC must round-trip.',
        );
        self::assertSame(
            ['bcc@example.com'],
            $captured->getBcc(),
            'BCC must round-trip.',
        );
        self::assertSame(
            ['reply@example.com'],
            $captured->getReplyTo(),
            'REPLY-TO must round-trip.',
        );
        self::assertSame(
            'Body text',
            $captured->getBody(),
            'BODY must round-trip.',
        );
        self::assertNotSame(
            '',
            $captured->getHeaders(),
            'HEADERS must be assigned.',
        );

        if (PHP_OS_FAMILY !== 'Windows') {
            $permissions = fileperms("{$path}/{$captured->getFile()}");

            self::assertIsInt(
                $permissions,
                'Captured mail permissions must be readable.',
            );
            self::assertSame(
                0o600,
                $permissions & 0o777,
                'Standalone captured mail must default to owner-only mode.',
            );

            $directoryPermissions = fileperms($path);

            self::assertIsInt(
                $directoryPermissions,
                'Captured mail directory permissions must be readable.',
            );
            self::assertSame(
                0o700,
                $directoryPermissions & 0o777,
                'Standalone captured mail directory must default to owner-only mode.',
            );
        }

        self::assertSame(
            1_757_700_000,
            $captured->getTime(),
            'A message without a date must show when it was sent.',
        );

        unlink("{$path}/{$captured->getFile()}");
        rmdir($path);

        Event::offAll();
    }

    public function testInitIgnoresEventsTriggeredByNonMailerSenders(): void
    {
        $collector = $this->makeCollector();

        $event = new MailEvent(
            [
                'message' => self::createStub(MessageInterface::class),
                'isSuccessful' => true,
            ],
        );

        Event::trigger(
            BaseMailer::class,
            BaseMailer::EVENT_AFTER_SEND,
            $event,
        );

        self::assertSame(
            [],
            $this->captureEntries($collector),
            'Non-mailer sender must short-circuit before capture.',
        );

        Event::offAll();
    }

    public function testInitKeepsMailCaptureFailOpenWhenFileModeCannotBeApplied(): void
    {
        $collector = $this->makeCollector();

        $path = sys_get_temp_dir() . '/yii2-debug-mail-mode-failure-' . uniqid('', true);

        $collector->mailPath = $path;

        MockerState::addCondition(
            'yii\\debug\\collectors',
            'chmod',
            [],
            false,
            true,
        );

        $captured = $this->captureSentMessage($collector);

        self::assertSame(
            '',
            $captured->getFile(),
            'A file-mode failure must omit the unavailable `.eml` reference.',
        );
        self::assertSame(
            [],
            $collector->getMessagesFileName(),
            'Failed mail persistence must not reach the manifest.',
        );

        $files = glob("{$path}/*.eml");

        self::assertSame(
            [],
            $files === false ? [] : $files,
            'A mode failure must remove the partially persisted file.',
        );

        rmdir($path);

        Event::offAll();
    }

    public function testInitKeepsMailCaptureFailOpenWhenFileWriteFails(): void
    {
        $collector = $this->makeCollector();

        $path = sys_get_temp_dir() . '/yii2-debug-mail-write-failure-' . uniqid('', true);

        $collector->mailPath = $path;

        Yii::getLogger()->messages = [];

        MockerState::addCondition(
            'yii\\debug\\collectors',
            'file_put_contents',
            [],
            false,
            true,
        );

        $captured = $this->captureSentMessage($collector);

        self::assertSame(
            '',
            $captured->getFile(),
            'A write failure must omit the unavailable `.eml` reference.',
        );
        self::assertSame(
            [],
            $collector->getMessagesFileName(),
            'Failed mail persistence must not reach the manifest.',
        );

        $warning = self::loggedMessages()[0] ?? self::fail('Persistence failure must be logged.');

        self::assertSame(
            MailCollector::class . '::start',
            $warning[2],
            'Persistence failure must be logged from the collector.',
        );
        self::assertIsString($warning[0], 'Logged warning must be a message string.');
        self::assertStringContainsString(
            'Unable to persist captured mail file:',
            $warning[0],
            'Warning must name the write failure, not a later side effect.',
        );

        rmdir($path);

        Event::offAll();
    }

    public function testInitRejectsUnsafeGeneratedMailFileName(): void
    {
        $collector = $this->makeCollector();

        $path = sys_get_temp_dir() . '/yii2-debug-mail-unsafe-name-' . uniqid('', true);

        $collector->mailPath = $path;

        $mailer = new class ([ 'useFileTransport' => true, 'fileTransportPath' => sys_get_temp_dir() . '/debug-mail', ], ) extends Mailer {
            public function generateMessageFileName(): string
            {
                return '../outside.eml';
            }
        };

        $event = new MailEvent(
            [
                'message' => $mailer->compose()->setTextBody('Body text'),
                'isSuccessful' => true,
            ],
        );

        $event->sender = $mailer;

        Event::trigger(BaseMailer::class, BaseMailer::EVENT_AFTER_SEND, $event);

        $captured = $this->captureEntries($collector)[0] ?? self::fail('Expected one captured message.');

        self::assertSame(
            '',
            $captured->getFile(),
            'Unsafe mailer-generated paths must not reach persistence.',
        );
        self::assertDirectoryDoesNotExist(
            $path,
            'An invalid file name must be rejected before creating storage.',
        );

        Event::offAll();
    }

    public function testReconcileFilesRemovesOnlyAgedUnreferencedMail(): void
    {
        $this->mockWebApplication();

        $path = sys_get_temp_dir() . '/yii2-debug-mail-reconcile-' . uniqid('', true);

        mkdir($path, recursive: true);

        $referenced = "{$path}/referenced.eml";
        $orphan = "{$path}/orphan.eml";
        $fresh = "{$path}/fresh.eml";
        $boundary = "{$path}/boundary.eml";

        file_put_contents($referenced, 'referenced');
        file_put_contents($orphan, 'orphan');
        file_put_contents($fresh, 'fresh');
        file_put_contents($boundary, 'boundary');
        touch($referenced, 10_000);
        touch($orphan, 10_000);
        touch($boundary, 13_600);
        touch($fresh, 100_000);

        MockerState::addCondition(
            'yii\\debug\\collectors',
            'time',
            [],
            100_000,
            true,
        );

        $collector = new MailCollector();

        $collector->mailPath = $path;

        $collector->reconcileFiles(['referenced.eml', '../unsafe.eml']);

        self::assertFileExists(
            $referenced,
            'Manifest-referenced mail must survive reconciliation.',
        );
        self::assertFileDoesNotExist(
            $orphan,
            'Aged unreferenced mail must be removed for eventual cleanup retry.',
        );
        self::assertFileDoesNotExist(
            $boundary,
            'A mail exactly at the grace cutoff must be removed.',
        );
        self::assertFileExists(
            $fresh,
            'Fresh mail must remain available to a concurrent snapshot commit.',
        );

        $collector->removeFiles(['../outside.eml', 'fresh.eml']);

        self::assertFileDoesNotExist(
            $fresh,
            'Explicit cleanup must remove safe captured files only.',
        );

        unlink($referenced);
        rmdir($path);
    }

    public function testReconcileFilesReportsAFileThatCannotBeDeleted(): void
    {
        $this->mockWebApplication();

        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'yii2-debug-mail-locked-' . uniqid('', true);

        $orphan = $path . DIRECTORY_SEPARATOR . 'orphan.eml';

        mkdir($path, recursive: true);
        file_put_contents($orphan, 'orphan');
        touch($orphan, 10_000);

        MockerState::addCondition('yii\\debug\\collectors', 'unlink', [$orphan], false);
        MockerState::addCondition('yii\\debug\\collectors', 'error_log', [], true, true);

        $collector = new MailCollector();

        $collector->mailPath = $path;

        $collector->reconcileFiles([]);

        self::assertSame(
            [[Message::CAPTURED_MAIL_FILE_DELETE_FAILED->getMessage($orphan)]],
            array_column(MockerState::getTraces('yii\\debug\\collectors', 'error_log'), 'arguments'),
            'An orphan that cannot be deleted must be reported.',
        );

        unlink($orphan);
        rmdir($path);
    }

    public function testReconcileFilesReturnsWhenTheMailGlobFails(): void
    {
        $this->mockWebApplication();

        MockerState::addCondition('yii\\debug\\collectors', 'error_log', [], true, true);

        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'yii2-debug-mail-glob-failure-' . uniqid('', true);

        $orphan = $path . DIRECTORY_SEPARATOR . 'orphan.eml';

        mkdir($path, recursive: true);
        file_put_contents($orphan, 'orphan');
        touch($orphan, 10_000);

        MockerState::addCondition(
            'yii\\debug\\collectors',
            'glob',
            [$path . DIRECTORY_SEPARATOR . '*.eml'],
            false,
        );

        $collector = new MailCollector();
        $collector->mailPath = $path;

        $collector->reconcileFiles([]);

        self::assertFileExists(
            $orphan,
            'A glob failure must return before attempting orphan cleanup.',
        );
        self::assertSame(
            [[Message::CAPTURED_MAIL_DIRECTORY_READ_FAILED->getMessage($path)]],
            array_column(MockerState::getTraces('yii\\debug\\collectors', 'error_log'), 'arguments'),
            'A directory that cannot be listed must be reported.',
        );

        unlink($orphan);
        rmdir($path);
    }

    public function testRemoveFilesReportsAFileThatCannotBeDeleted(): void
    {
        $this->mockWebApplication();

        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'yii2-debug-mail-evicted-' . uniqid('', true);

        $evicted = $path . DIRECTORY_SEPARATOR . 'evicted.eml';

        mkdir($path, recursive: true);
        file_put_contents($evicted, 'evicted');

        MockerState::addCondition('yii\\debug\\collectors', 'unlink', [$evicted], false);
        MockerState::addCondition('yii\\debug\\collectors', 'error_log', [], true, true);

        $collector = new MailCollector();

        $collector->mailPath = $path;

        $collector->removeFiles(['evicted.eml']);

        self::assertSame(
            [[Message::CAPTURED_MAIL_FILE_DELETE_FAILED->getMessage($evicted)]],
            array_column(MockerState::getTraces('yii\\debug\\collectors', 'error_log'), 'arguments'),
            'An evicted mail file that cannot be deleted must be reported.',
        );

        unlink($evicted);
        rmdir($path);
    }

    public function testSafeMailFileValidationRejectsEmptyAndNestedPaths(): void
    {
        self::assertTrue(
            $this->invokeStatic(MailCollector::class, 'isSafeFile', ['message.eml']),
            'A simple file name must be considered safe.',
        );
        self::assertFalse(
            $this->invokeStatic(MailCollector::class, 'isSafeFile', ['']),
            'An empty file name must be considered unsafe.',
        );
        self::assertFalse(
            $this->invokeStatic(MailCollector::class, 'isSafeFile', ['nested/message.eml']),
            'A nested file path must be considered unsafe.',
        );
        self::assertFalse(
            $this->invokeStatic(MailCollector::class, 'isSafeFile', ['nested\\message.eml']),
            'A nested file path with backslashes must be considered unsafe.',
        );
    }

    public function testShutdownDetachesTheMailerListenerAndClearsMessages(): void
    {
        $collector = $this->makeCollector();

        $collector->shutdown();

        $this->triggerSentMessage();

        self::assertSame(
            [],
            $collector->getMessagesFileName(),
            'A stopped collector must not capture messages after listener detachment.',
        );
    }

    protected function tearDown(): void
    {
        Event::offAll();

        parent::tearDown();
    }

    /**
     * Captures the mail rows, failing when the started collector produces no snapshot.
     *
     * @param MailCollector $collector Started collector.
     *
     * @return list<MailEntry> Captured mail messages.
     */
    private function captureEntries(MailCollector $collector): array
    {
        $snapshot = Captured::mail($collector);

        self::assertNotNull(
            $snapshot,
            'Started collector must capture a snapshot.',
        );

        return $snapshot->entries();
    }

    private function captureSentMessage(MailCollector $collector): MailEntry
    {
        $this->triggerSentMessage();

        $saved = $this->captureEntries($collector);

        return $saved[0] ?? self::fail('Expected one captured message.');
    }

    /**
     * Returns the messages buffered in the application logger, read outside the caller's scope so an earlier
     * `messages = []` reset does not narrow them to an empty array.
     *
     * @return array<int|string, LogMessage>
     */
    private static function loggedMessages(): array
    {
        return Yii::getLogger()->messages;
    }

    private static function mailCollector(Module $module): MailCollector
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
     * Creates a started collector on top of a mocked web application.
     *
     * @return MailCollector Started collector.
     */
    private function makeCollector(): MailCollector
    {
        $this->mockWebApplication();

        $collector = new MailCollector();

        $collector->startup();

        return $collector;
    }

    private function triggerSentMessage(): void
    {
        $mailer = new Mailer(
            [
                'useFileTransport' => true,
                'fileTransportPath' => sys_get_temp_dir() . '/debug-mail',
            ],
        );

        $message = $mailer->compose()
            ->setFrom('from@example.com')
            ->setTo('to@example.com')
            ->setCc('cc@example.com')
            ->setBcc('bcc@example.com')
            ->setReplyTo('reply@example.com')
            ->setSubject('Hello')
            ->setTextBody('Body text');

        $event = new MailEvent(
            [
                'message' => $message,
                'isSuccessful' => true,
            ],
        );

        $event->sender = $mailer;

        Event::trigger(
            BaseMailer::class,
            BaseMailer::EVENT_AFTER_SEND,
            $event,
        );
    }
}
