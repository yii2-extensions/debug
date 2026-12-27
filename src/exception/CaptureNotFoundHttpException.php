<?php

declare(strict_types=1);

namespace yii\debug\exception;

use yii\web\NotFoundHttpException;

/**
 * Reports a capture that is no longer retained, or never was.
 */
final class CaptureNotFoundHttpException extends NotFoundHttpException
{
    /**
     * @param string $tag Tag of the missing capture.
     */
    public function __construct(string $tag)
    {
        parent::__construct(Message::DEBUG_DATA_NOT_FOUND->getMessage($tag));
    }
}
