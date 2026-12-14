<?php

declare(strict_types=1);

namespace yii\debug\tests\actions;

use PHPUnit\Framework\Attributes\{Group, TestWith};
use ReflectionMethod;
use yii\debug\actions\DownloadMailAction;
use yii\debug\actions\ViewAction;
use yii\debug\collectors\MailCollector;
use yii\debug\exception\Message;
use yii\debug\Module;
use yii\debug\tests\support\ActionTestCase;
use yii\web\NotFoundHttpException;
use yii\web\Response;

use function file_put_contents;
use function is_dir;
use function is_link;
use function mkdir;
use function rmdir;
use function symlink;
use function unlink;

/**
 * Unit tests for {@see DownloadMailAction} covering retained-file download responses, missing collector/file rejection,
 * and refusal of files no retained capture references, symbolic links, directories and nested paths.
 */
#[Group('actions')]
final class DownloadMailActionTest extends ActionTestCase
{
    /**
     * @var list<string> Paths created by the test, removed in reverse order on tear down.
     */
    private array $created = [];

    public function testActionDownloadMailStreamsARetainedMailFile(): void
    {
        $module = $this->bootDebugModule();

        $mailDir = $this->mailDirectory($module);

        $this->createFile("{$mailDir}/custom-name.txt", 'From: a@b');
        $this->retain($module, 'custom-name.txt');

        $response = $this->runDebugAction(
            new DownloadMailAction('download-mail'),
            $module,
            ['file' => 'custom-name.txt'],
        );

        self::assertInstanceOf(
            Response::class,
            $response,
            "Download must return a 'Response'.",
        );
        self::assertStringContainsString(
            'filename="custom-name.txt"',
            (string) $response->getHeaders()->get('Content-Disposition'),
            'A retained mail file under a custom mailer name must be served as an attachment.',
        );
    }

    /**
     * @param class-string $class Library class exposing the stable entry point.
     * @param 'protected'|'public' $visibility Access required by consumers or subclasses.
     */
    /**
     * @param class-string $class Library class exposing the stable entry point.
     * @param 'protected'|'public' $visibility Access required by consumers or subclasses.
     */
    #[TestWith([DownloadMailAction::class, 'run', 'public'])]
    public function testExtensionEntryPointsRetainVisibility(string $class, string $method, string $visibility): void
    {
        $entry = new ReflectionMethod($class, $method);

        self::assertTrue(
            $visibility === 'public' ? $entry->isPublic() : $entry->isProtected(),
            "{$class}::{$method} must retain {$visibility} access for consuming applications.",
        );
    }

    public function testThrowNotFoundHttpExceptionWhenMailCollectorIsMissing(): void
    {
        $module = $this->bootDebugModule(collectorless: true);

        $action = new ViewAction('view');

        $action->setModule($module);

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage(
            Message::MAIL_COLLECTOR_NOT_FOUND->getMessage(),
        );

        $this->runDebugAction(new DownloadMailAction('download-mail'), $module, ['file' => 'sample.eml']);
    }

    public function testThrowNotFoundHttpExceptionWhenMailFileDoesNotExist(): void
    {
        $module = $this->bootDebugModule();

        $this->retain($module, 'missing-file.eml');

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage(
            Message::MAIL_FILE_NOT_FOUND->getMessage(),
        );

        $this->runDebugAction(
            new DownloadMailAction('download-mail'),
            $module,
            ['file' => 'missing-file.eml'],
        );
    }

    public function testThrowNotFoundHttpExceptionWhenMailFileNameContainsSlash(): void
    {
        $module = $this->bootDebugModule();

        $action = new ViewAction('view');

        $action->setModule($module);

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage(
            Message::MAIL_FILE_NOT_FOUND->getMessage(),
        );

        $this->runDebugAction(
            new DownloadMailAction('download-mail'),
            $module,
            ['file' => 'subdir/sample.eml'],
        );
    }

    public function testThrowNotFoundHttpExceptionWhenNoRetainedCaptureReferencesTheFile(): void
    {
        $module = $this->bootDebugModule();

        $this->createFile("{$this->mailDirectory($module)}/unrelated.txt", 'unrelated');

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage(
            Message::MAIL_FILE_NOT_FOUND->getMessage(),
        );

        $this->runDebugAction(new DownloadMailAction('download-mail'), $module, ['file' => 'unrelated.txt']);
    }

    public function testThrowNotFoundHttpExceptionWhenTheRetainedNameIsADirectory(): void
    {
        $module = $this->bootDebugModule();

        $directory = "{$this->mailDirectory($module)}/folder.eml";

        mkdir($directory);

        $this->created[] = $directory;

        $this->retain($module, 'folder.eml');

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage(
            Message::MAIL_FILE_NOT_FOUND->getMessage(),
        );

        $this->runDebugAction(new DownloadMailAction('download-mail'), $module, ['file' => 'folder.eml']);
    }

    public function testThrowNotFoundHttpExceptionWhenTheRetainedNameIsASymbolicLink(): void
    {
        $module = $this->bootDebugModule();

        $mailDir = $this->mailDirectory($module);

        $this->createFile(dirname($mailDir) . '/outside-target.txt', 'outside');

        symlink(dirname($mailDir) . '/outside-target.txt', "{$mailDir}/fixture.eml");

        $this->created[] = "{$mailDir}/fixture.eml";

        $this->retain($module, 'fixture.eml');

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage(
            Message::MAIL_FILE_NOT_FOUND->getMessage(),
        );

        $this->runDebugAction(new DownloadMailAction('download-mail'), $module, ['file' => 'fixture.eml']);
    }

    public function testThrowNotFoundHttpExceptionWhenTheRetainedNameNamesANestedFile(): void
    {
        $module = $this->bootDebugModule();

        $nested = "{$this->mailDirectory($module)}/nested";

        mkdir($nested);

        $this->created[] = $nested;

        $this->createFile("{$nested}/sample.eml", 'nested');
        $this->retain($module, 'nested/sample.eml');

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage(
            Message::MAIL_FILE_NOT_FOUND->getMessage(),
        );

        $this->runDebugAction(new DownloadMailAction('download-mail'), $module, ['file' => 'nested/sample.eml']);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->created) as $path) {
            if (is_link($path) || !is_dir($path)) {
                @unlink($path);
            } else {
                @rmdir($path);
            }
        }

        $this->created = [];

        parent::tearDown();
    }

    private function createFile(string $path, string $content): void
    {
        file_put_contents($path, $content);

        $this->created[] = $path;
    }

    /**
     * Returns the mail directory of the module, creating it when missing.
     */
    private function mailDirectory(Module $module): string
    {
        $mailCollector = $module
            ->getCollectorCoordinator()
            ->collector('mail');

        self::assertInstanceOf(
            MailCollector::class,
            $mailCollector,
            'Mail collector must be wired.',
        );

        $mailDir = $mailCollector->getMailPath();

        @mkdir($mailDir, 0o777, true);

        return $mailDir;
    }

    /**
     * Writes a capture whose summary references the mail file, as a request that sent it would.
     */
    private function retain(Module $module, string $file): void
    {
        $this->writeDebugSnapshot(
            $module,
            'mail-tag',
            [],
            [
                'mailCount' => 1,
                'mailFiles' => [$file],
            ],
        );
    }
}
