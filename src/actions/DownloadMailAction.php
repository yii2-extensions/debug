<?php

declare(strict_types=1);

namespace yii\debug\actions;

use Yii;
use yii\debug\exception\Message;
use yii\web\{NotFoundHttpException, Response};

use function basename;
use function in_array;
use function is_file;
use function realpath;

use const DIRECTORY_SEPARATOR;

/**
 * Streams a captured mail file as a download.
 *
 * Only a mail file a retained capture references is served, and only when it is a regular file directly inside the
 * mail directory; a symbolic link resolves to another path and is refused like any other file. Keep the mail directory
 * private and not writable by untrusted processes: these checks cannot rule out a file replaced while it is served.
 */
class DownloadMailAction extends Action
{
    /**
     * Runs the action.
     *
     * @param string $file Name of the captured `.eml` file to stream.
     *
     * @throws NotFoundHttpException When no retained capture references the file name, or the file is not a regular
     * file directly inside the mail directory.
     *
     * @return Response Response that emits the mail file as an attachment.
     */
    public function run(string $file): Response
    {
        $mailPath = $this->getMailCollector()->getMailPath();

        $filePath = $mailPath . DIRECTORY_SEPARATOR . $file;
        $realPath = realpath($filePath);

        if (
            !$this->isRetained($file)
            || !is_file($filePath)
            || $realPath !== realpath($mailPath) . DIRECTORY_SEPARATOR . basename($file)
        ) {
            throw new NotFoundHttpException(
                Message::MAIL_FILE_NOT_FOUND->getMessage(),
            );
        }

        return Yii::$app->response->sendFile($realPath);
    }

    /**
     * Returns whether a retained capture references the mail file.
     *
     * @param string $file Name of the captured `.eml` file.
     *
     * @return bool `true` when a capture in the manifest lists the file name; `false` otherwise.
     */
    private function isRetained(string $file): bool
    {
        foreach ($this->getManifest() as $summary) {
            if (in_array($file, $summary->mailFiles, true)) {
                return true;
            }
        }

        return false;
    }
}
