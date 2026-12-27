<?php

declare(strict_types=1);

namespace yii\debug\collectors;

use Closure;
use PHPForge\Debug\Helper\Coerce;
use PHPForge\Debug\Panel\Mail\MailSnapshot;
use RuntimeException;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\{AbstractPart, TextPart};
use Throwable;
use Yii;
use yii\base\Event;
use yii\helpers\FileHelper;
use yii\mail\{BaseMailer, MailEvent, MessageInterface};
use yii\symfonymailer\Message;

use function basename;
use function filemtime;
use function is_array;
use function is_file;
use function is_string;
use function str_contains;

use const DIRECTORY_SEPARATOR;
use const LOCK_EX;

/**
 * Captures every mail message dispatched during the request for the Mail panel.
 *
 * Each message is persisted as a `.eml` file in {@see getMailPath()}. A file is deleted once no capture retained by
 * the module store references it; a cleanup failure is written to the PHP error log, because cleanup runs while the
 * logger writes the capture and the request must not fail.
 */
class MailCollector extends Collector
{
    /**
     * Default {@see $mailPath}; left at this value, the directory follows the data path of the owning module.
     */
    private const string DEFAULT_MAIL_PATH = '@runtime/debug/mail';
    /**
     * Age, in seconds, below which an unreferenced `.eml` file is kept, so a message persisted by a request
     * still in flight is not deleted.
     */
    private const int ORPHAN_GRACE_PERIOD = 86_400;

    /**
     * Directory (path alias accepted) where every captured message is persisted as a `.eml` file.
     *
     * Left at its default, the collector of a module stores its mail in the `mail` directory of the module `dataPath`
     * instead, so stores with different data paths never share, or delete, each other's mail; for the default
     * `dataPath`, that is this same directory. Any other value is used as configured.
     */
    public string $mailPath = self::DEFAULT_MAIL_PATH;

    /**
     * @var (Closure(MailEvent): void)|null Active mailer listener, kept so {@see stop()} can detach it.
     */
    private Closure|null $listener = null;
    /**
     * @var array<int, array<string, mixed>> Mail messages captured for the current request, in send order.
     */
    private array $messages = [];

    /**
     * Returns the directory holding the captured `.eml` files.
     *
     * @return string {@see $mailPath} with its alias resolved; the `mail` directory of the module `dataPath` when
     * {@see $mailPath} keeps its default and the collector belongs to a module.
     */
    public function getMailPath(): string
    {
        if ($this->mailPath !== self::DEFAULT_MAIL_PATH || $this->module === null) {
            return Yii::getAlias($this->mailPath);
        }

        return $this->module->dataPath . '/mail';
    }

    /**
     * Returns the file names of the captured `.eml` files persisted under {@see getMailPath()}.
     *
     * @return array<int, string> File names in send order.
     */
    public function getMessagesFileName(): array
    {
        $names = [];

        foreach ($this->messages as $message) {
            if (is_string($message['file'] ?? null) && $message['file'] !== '') {
                $names[] = $message['file'];
            }
        }

        return $names;
    }

    /**
     * Returns the stable ID pairing this collector with the Mail panel.
     *
     * @return string Stable collector ID.
     */
    public function id(): string
    {
        return 'mail';
    }

    /**
     * Retries cleanup of aged `.eml` files no longer referenced by a retained snapshot.
     *
     * The grace period prevents a concurrent request's new mail from being deleted before its snapshot commits. A
     * directory that cannot be listed, or a file that cannot be deleted, is reported to the PHP error log.
     *
     * @param iterable<string> $referencedFiles File names referenced by the current manifest.
     */
    public function reconcileFiles(iterable $referencedFiles): void
    {
        $referenced = [];

        foreach ($referencedFiles as $file) {
            if (self::isSafeFile($file)) {
                $referenced[$file] = $file;
            }
        }

        $mailPath = $this->getMailPath();

        $files = glob($mailPath . DIRECTORY_SEPARATOR . '*.eml');

        if ($files === false) {
            error_log(\yii\debug\exception\Message::CAPTURED_MAIL_DIRECTORY_READ_FAILED->getMessage($mailPath));

            return;
        }

        $cutoff = time() - self::ORPHAN_GRACE_PERIOD;

        foreach ($files as $path) {
            $file = basename($path);
            $modifiedAt = filemtime($path);

            if (!isset($referenced[$file]) && $modifiedAt !== false && $modifiedAt <= $cutoff) {
                self::deleteFile($path);
            }
        }
    }

    /**
     * Removes safe captured files associated with snapshots that were not committed or have been evicted.
     *
     * A file that cannot be deleted is reported to the PHP error log.
     *
     * @param iterable<string> $files Captured file names.
     */
    public function removeFiles(iterable $files): void
    {
        $mailPath = $this->getMailPath();

        foreach ($files as $file) {
            if (!self::isSafeFile($file)) {
                continue;
            }

            $path = $mailPath . DIRECTORY_SEPARATOR . $file;

            if (is_file($path)) {
                self::deleteFile($path);
            }
        }
    }

    /**
     * Snapshots the captured messages, with their metadata (time, reply, bcc, cc, from, to, subject, headers, etc.).
     *
     * @return MailSnapshot|null Captured mail payload; `null` when the collector never started.
     */
    protected function snapshot(): MailSnapshot|null
    {
        if (!$this->isStarted()) {
            return null;
        }

        return MailSnapshot::capture($this->messages);
    }

    /**
     * Registers the mailer listener that persists each dispatched message and records its metadata.
     */
    protected function start(): void
    {
        $this->messages = [];
        $this->listener = $this->collectMessage(...);

        Event::on(BaseMailer::class, BaseMailer::EVENT_AFTER_SEND, $this->listener);
    }

    /**
     * Detaches the mailer listener and clears the captured messages, so a reused worker process starts clean.
     */
    protected function stop(): void
    {
        if ($this->listener !== null) {
            Event::off(BaseMailer::class, BaseMailer::EVENT_AFTER_SEND, $this->listener);

            $this->listener = null;
        }

        $this->messages = [];
    }

    /**
     * Extracts the plain-text body, prepared headers, and declared date from the Symfony-backed message, mutating
     * `$messageData` in place.
     *
     * No-op for messages that are not {@see Message} instances.
     *
     * @param MessageInterface $message Captured mail message.
     * @param array<string, mixed> $messageData Metadata array to enrich.
     */
    private function addMoreInformation(MessageInterface $message, array &$messageData): void
    {
        if (!$message instanceof Message) {
            return;
        }

        /** @var Email $symfonyMessage */
        $symfonyMessage = $message->getSymfonyEmail();
        /** @var AbstractPart $part */
        $part = $symfonyMessage->getBody();

        $body = null;

        if ($part instanceof TextPart && 'plain' === $part->getMediaSubtype()) {
            $messageData['charset'] = $part->asDebugString();
            $body = $part->getBody();
        }

        $messageData['body'] = $body;
        $messageData['headers'] = $part->getPreparedHeaders()->toString();

        $date = $symfonyMessage->getDate();

        if ($date !== null) {
            $messageData['time'] = $date;
        }
    }

    /**
     * Captures metadata from a completed mailer event and records its optional persisted file.
     *
     * @param MailEvent $event Event emitted after the mailer sent the message.
     */
    private function collectMessage(MailEvent $event): void
    {
        $message = $event->message;

        if (!$event->sender instanceof BaseMailer) {
            return;
        }

        $messageData = [
            'bcc' => $this->convertParams($message->getBcc()),
            'cc' => $this->convertParams($message->getCc()),
            'charset' => $message->getCharset(),
            'from' => $this->convertParams($message->getFrom()),
            'isSuccessful' => $event->isSuccessful,
            'reply' => $this->convertParams($message->getReplyTo()),
            'subject' => $message->getSubject(),
            'time' => time(),
            'to' => $this->convertParams($message->getTo()),
        ];

        $this->addMoreInformation($message, $messageData);

        $messageData['file'] = $this->persistMessage($event->sender, $message);

        $this->messages[] = $messageData;
    }

    /**
     * Flattens an address attribute into a comma-separated string.
     *
     * Address arrays are joined by their keys (the address strings); scalar and {@see \Stringable} values pass
     * through unchanged; anything else collapses to `''`.
     *
     * @param mixed $attr Address attribute as an array, a scalar, a {@see \Stringable}, or any other value.
     *
     * @return string Comma-separated addresses, or `''` when the value carries none.
     */
    private function convertParams(mixed $attr): string
    {
        if (is_array($attr)) {
            return implode(', ', array_keys($attr));
        }

        return Coerce::stringOrNull($attr) ?? '';
    }

    /**
     * Deletes one captured file, reporting a failure to the PHP error log unless another process removed it first.
     *
     * @param string $path Path of the captured file.
     */
    private static function deleteFile(string $path): void
    {
        // `unlink` and `error_log` stay unimported so `MockerExtension` can swap them in tests.
        if (!@unlink($path) && is_file($path)) {
            error_log(\yii\debug\exception\Message::CAPTURED_MAIL_FILE_DELETE_FAILED->getMessage($path));
        }
    }

    /**
     * Returns whether a mailer-supplied file name is a bare name with no path segment.
     *
     * @param string $file File name proposed by the mailer.
     *
     * @return bool `true` when the name is a bare file name with no path segment; `false` otherwise.
     */
    private static function isSafeFile(string $file): bool
    {
        return $file !== ''
            && basename($file) === $file
            && !str_contains($file, '/')
            && !str_contains($file, '\\');
    }

    /**
     * Persists one captured message and returns its safe file name, or an empty string when persistence fails.
     *
     * @param BaseMailer $mailer Mailer supplying the message file name and the target directory mode.
     * @param MessageInterface $message Message to write as an `.eml` file.
     *
     * @return string Safe file name of the written `.eml`, or `''` when persistence failed.
     */
    private function persistMessage(BaseMailer $mailer, MessageInterface $message): string
    {
        $mailPath = $this->getMailPath();

        $filePath = '';

        try {
            $fileName = $mailer->generateMessageFileName();

            if (!self::isSafeFile($fileName)) {
                throw new RuntimeException(
                    \yii\debug\exception\Message::CAPTURED_MAIL_FILE_NAME_INVALID->getMessage($fileName),
                );
            }

            $filePath = $mailPath . DIRECTORY_SEPARATOR . $fileName;
            $dirMode = $this->module === null ? 0o700 : $this->module->dirMode;
            $fileMode = $this->module === null ? 0o600 : $this->module->fileMode;

            FileHelper::createDirectory($mailPath, $dirMode);

            if (@file_put_contents($filePath, $message->toString(), LOCK_EX) === false) {
                throw new RuntimeException(
                    \yii\debug\exception\Message::CAPTURED_MAIL_FILE_PERSIST_FAILED->getMessage($filePath),
                );
            }

            if ($fileMode !== null && !@chmod($filePath, $fileMode)) {
                throw new RuntimeException(
                    \yii\debug\exception\Message::CAPTURED_MAIL_FILE_MODE_FAILED->getMessage($filePath),
                );
            }

            return $fileName;
        } catch (Throwable $failure) {
            if ($filePath !== '') {
                @unlink($filePath);
            }

            Yii::warning($failure->getMessage(), self::class . '::start');

            return '';
        }
    }
}
