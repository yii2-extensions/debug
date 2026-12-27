<?php

declare(strict_types=1);

use PHPForge\Debug\Panel\PanelTitle;
use yii\data\ArrayDataProvider;
use yii\debug\GridViewConfig;
use yii\debug\models\search\DebugSearch;
use yii\debug\Panel;
use PHPForge\Debug\Panel\Console\{ConsoleColumn, ConsoleMessage};
use yii\debug\panels\DbPanel;
use PHPForge\Debug\Storage\RequestSummary;
use yii\debug\widgets\FilterBanner;
use PHPForge\Debug\View\Grid\PanelHeading;
use PHPForge\Debug\View\History\{HistoryRow, HistoryScale, HistorySummary};
use PHPForge\Debug\View\ViewMessage;
use yii\debug\widgets\history\HistoryRowRenderer;
use yii\debug\widgets\GridView;
use yii\grid\SerialColumn;
use yii\web\View;

/**
 * @var ArrayDataProvider $dataProvider Data provider for the GridView widget.
 * @var array<string, RequestSummary> $manifest Debug data manifest, newest first.
 * @var Panel[] $panels Debug panels.
 * @var DebugSearch $searchModel Search model for filtering debug data.
 * @var View $this View component instance.
 */
$this->title = ViewMessage::TITLE->value;

$summary = HistorySummary::fromManifest($manifest);
$scale = HistoryScale::fromModels(
    array_values(array_filter($dataProvider->getModels(), static fn(mixed $row): bool => $row instanceof HistoryRow)),
);

$dbPanel = $panels['db'] ?? null;
$mailPanel = $panels['mail'] ?? null;

$comparisonTags = array_keys($manifest);

$comparisonTarget = $comparisonTags[0] ?? null;
$comparisonBaseline = $comparisonTags[1] ?? null;
?>
<?= PanelHeading::render(PanelTitle::REQUEST_HISTORY) ?>
<?= HistoryRowRenderer::renderSummary($summary) ?>
<?php if ($comparisonBaseline !== null && $comparisonTarget !== null): ?>
    <section class="yii-debug-section" aria-labelledby="yii-debug-history-compare-title">
        <h2 class="yii-debug-section-title" id="yii-debug-history-compare-title">
            <span class="yii-debug-section-mark">Compare</span>
            Capture changes
        </h2>
        <?= $this->render(
            '_compare-form',
            [
                'baseline' => $comparisonBaseline,
                'manifest' => $manifest,
                'target' => $comparisonTarget,
            ],
        ) ?>
    </section>
<?php endif ?>
<?= FilterBanner::widget(['searchModel' => $searchModel]) ?>
<?= GridView::widget(
    array_replace(
        GridViewConfig::defaults(),
        [
            'options' => ['class' => 'yii-debug-grid yii-debug-grid-history'],
            'dataProvider' => $dataProvider,
            'filterModel' => $searchModel,
            'rowOptions' => static fn(HistoryRow $model): array => HistoryRowRenderer::buildRowOptions(
                $model,
                $searchModel,
            ),
            'columns' => array_filter(
                [
                    [
                        'class' => SerialColumn::class,
                        'headerOptions' => ['class' => 'yii-debug-col-num', 'scope' => 'col'],
                        'contentOptions' => ['class' => 'yii-debug-col-num'],
                        'filterOptions' => ['class' => 'yii-debug-col-num'],
                    ],
                    [
                        'attribute' => 'tag',
                        'label' => ViewMessage::ID->value,
                        'value' => static fn(HistoryRow $data): string => HistoryRowRenderer::renderTagCell($data),
                        'format' => 'raw',
                        'headerOptions' => ['class' => 'yii-debug-col-id'],
                        'contentOptions' => ['class' => 'yii-debug-col-id'],
                        'filterInputOptions' => ['class' => 'yii-debug-input yii-debug-col-id-input'],
                    ],
                    [
                        'attribute' => 'time',
                        // the cells are formatted in the time zone of the formatter.
                        'label' => ViewMessage::TIME->value . ' (' . Yii::$app->formatter->timeZone . ')',
                        'value' => static fn(HistoryRow $data): string => HistoryRowRenderer::renderTimeCell($data),
                        'format' => 'raw',
                    ],
                    [
                        'attribute' => 'processingTime',
                        'label' => ViewMessage::DURATION->value,
                        'value' => static fn(HistoryRow $data): string => HistoryRowRenderer::renderDurationCell(
                            $data,
                            $scale->maxProcessingTime,
                        ),
                        'format' => 'raw',
                    ],
                    [
                        'attribute' => 'peakMemory',
                        'label' => ViewMessage::MEMORY->value,
                        'value' => static fn(HistoryRow $data): string => HistoryRowRenderer::renderMemoryCell(
                            $data,
                            $scale->maxPeakMemory,
                        ),
                        'format' => 'raw',
                    ],
                    [
                        'attribute' => 'ip',
                        'headerOptions' => ['class' => 'yii-debug-col-ip'],
                        'contentOptions' => ['class' => 'yii-debug-col-ip'],
                        'filterOptions' => ['class' => 'yii-debug-col-ip'],
                    ],
                    $dbPanel instanceof DbPanel ? [
                        'attribute' => 'sqlCount',
                        'label' => ViewMessage::QUERY->value,
                        'headerOptions' => ['class' => 'yii-debug-col-num'],
                        'contentOptions' => ['class' => 'yii-debug-col-num'],
                        'filterOptions' => ['class' => 'yii-debug-col-num'],
                        'value' => static fn(HistoryRow $data): string => HistoryRowRenderer::renderSqlCountCell(
                            $data,
                            $dbPanel,
                        ),
                        'format' => 'raw',
                    ] : null,
                    $mailPanel !== null ? [
                        'attribute' => 'mailCount',
                        'label' => 'Mail',
                        'headerOptions' => ['class' => 'yii-debug-col-num yii-debug-col-mail'],
                        'contentOptions' => ['class' => 'yii-debug-col-num yii-debug-col-mail'],
                        'filterOptions' => ['class' => 'yii-debug-col-num yii-debug-col-mail'],
                    ] : null,
                    [
                        'attribute' => 'method',
                        'value' => static fn(HistoryRow $data): string => HistoryRowRenderer::renderMethodCell($data),
                        'format' => 'raw',
                        'headerOptions' => ['style' => ConsoleColumn::METHOD_HEADER_STYLE],
                        'contentOptions' => ['class' => ConsoleColumn::CELL_CLASS],
                        'filterOptions' => ['class' => ConsoleColumn::CELL_CLASS, 'style' => ConsoleColumn::FILTER_STYLE],
                        'filter' => [
                            'get' => 'GET',
                            'post' => 'POST',
                            'delete' => 'DELETE',
                            'put' => 'PUT',
                            'head' => 'HEAD',
                        ],
                    ],
                    [
                        'attribute' => 'statusCode',
                        'value' => static fn(HistoryRow $data): string => HistoryRowRenderer::renderStatusCell($data),
                        'format' => 'raw',
                        'headerOptions' => [
                            'class' => 'yii-debug-col-status',
                            'style' => ConsoleColumn::STATUS_HEADER_STYLE,
                        ],
                        'contentOptions' => ['class' => 'yii-debug-col-status ' . ConsoleColumn::CELL_CLASS],
                        'filterOptions' => ['class' => 'yii-debug-col-status ' . ConsoleColumn::CELL_CLASS],
                    ],
                    [
                        'attribute' => 'ajax',
                        'value' => static fn(HistoryRow $data): string => HistoryRowRenderer::renderAjaxCell($data),
                        'headerOptions' => ['style' => ConsoleColumn::AJAX_HEADER_STYLE],
                        'contentOptions' => ['class' => ConsoleColumn::CELL_CLASS],
                        'filterOptions' => ['class' => ConsoleColumn::CELL_CLASS, 'style' => ConsoleColumn::FILTER_STYLE],
                        'filter' => ['No', 'Yes'],
                    ],
                    [
                        'attribute' => 'console',
                        'value' => static fn(HistoryRow $data): string => HistoryRowRenderer::renderConsoleCell($data),
                        'format' => 'raw',
                        'headerOptions' => ['style' => ConsoleColumn::HEADER_STYLE],
                        'contentOptions' => ['class' => ConsoleColumn::CELL_CLASS],
                        'filterOptions' => ['class' => ConsoleColumn::CELL_CLASS, 'style' => ConsoleColumn::FILTER_STYLE],
                        'filter' => [
                            ConsoleColumn::FILTER_NO => ConsoleMessage::NO->value,
                            ConsoleColumn::FILTER_YES => ConsoleMessage::YES->value,
                        ],
                    ],
                    [
                        'attribute' => 'url',
                        'label' => ViewMessage::URL->value,
                        'value' => static fn(HistoryRow $data): string => HistoryRowRenderer::renderUrlCell($data),
                        'format' => 'raw',
                    ],
                ],
            ),
        ],
    ),
);
