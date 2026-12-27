<?php

declare(strict_types=1);

use PHPForge\Debug\Helper\EmptyState;
use UIAwesome\Html\Flow\P;
use UIAwesome\Html\Palpable\A;
use yii\debug\Module;
use yii\debug\view\ViewMessage;
use yii\helpers\Url;

/**
 * @var string $explanation Reason the reader can act on, or `''`.
 * @var string $headline Kind of error.
 * @var string $message What failed.
 */
echo EmptyState::card(
    $headline,
    P::tag()->content($message),
    $explanation === '' ? '' : P::tag()->content($explanation),
    P::tag()->html(A::tag()->href(Url::to(Module::route('index')))->content(ViewMessage::HISTORY_OPEN)),
);
