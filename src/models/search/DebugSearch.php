<?php

declare(strict_types=1);

namespace yii\debug\models\search;

use Override;
use PHPForge\Debug\Data\FilterPrefix;
use PHPForge\Debug\Storage\RequestSummary;
use PHPForge\Debug\View\History\HistoryRow;
use PHPForge\Debug\View\ViewMessage;
use yii\data\ArrayDataProvider;
use yii\debug\GridViewConfig;
use PHPForge\Debug\Panel\Console\{ConsoleColumn, ConsoleMessage};

use function array_filter;
use function array_map;
use function array_values;

/**
 * Backs the filter form on the debug index page that lists every captured request manifest entry.
 */
class DebugSearch extends Base
{
    /**
     * Submitted value for the `ajax` filter: `'1'` keeps the AJAX requests, `'0'` the other captures, and any other
     * value keeps every row.
     */
    public string $ajax = '';
    /**
     * Submitted value for the `console` filter: `'1'` keeps the console runs and `'0'` the other captures.
     */
    public string $console = '';
    /**
     * Submitted value for the `ip` filter (substring match).
     */
    public string $ip = '';
    /**
     * Submitted value for the `mailCount` filter (operator-aware numeric match).
     */
    public string $mailCount = '';
    /**
     * Submitted value for the `method` filter (exact match).
     */
    public string $method = '';
    /**
     * Submitted value for the `sqlCount` filter (operator-aware numeric match).
     */
    public string $sqlCount = '';
    /**
     * Submitted value for the `statusCode` filter (exact or operator-aware numeric match).
     */
    public string $statusCode = '';
    /**
     * Submitted value for the `tag` filter (substring match).
     */
    public string $tag = '';
    /**
     * Submitted value for the `url` filter (substring match).
     */
    public string $url = '';

    /**
     * Returns the labels shown above the filter inputs.
     *
     * @return array<string, string> Form labels keyed by attribute name.
     */
    #[Override]
    public function attributeLabels(): array
    {
        return [
            'tag' => 'Tag',
            'processingTime' => 'Processing Time',
            'peakMemory' => 'Peak Memory',
            'ip' => ViewMessage::IP->value,
            'method' => ViewMessage::METHOD->value,
            'ajax' => ViewMessage::AJAX->value,
            'console' => ConsoleMessage::TITLE->value,
            'url' => ViewMessage::URL->value,
            'statusCode' => ViewMessage::STATUS->value,
            'sqlCount' => 'Query Count',
            'mailCount' => 'Mail Count',
        ];
    }

    /**
     * Returns the query-string prefix scoping this form.
     *
     * @return string Query-string prefix that scopes this form's filter parameters.
     */
    #[Override]
    public function formName(): string
    {
        return FilterPrefix::DEBUG;
    }

    /**
     * Returns whether the given status code marks its request row as critical in the history grid.
     *
     * @param int $code HTTP status code taken from a captured request summary.
     *
     * @return bool `true` for any client or server error (`400` and above); `false` otherwise.
     */
    public function isCodeCritical(int $code): bool
    {
        return $code >= 400;
    }

    /**
     * Declares the validation rules applied to the submitted filters.
     *
     * @return array<int, array<int|string, mixed>> Validation rules consumed by {@see \yii\base\Model::validate()}.
     */
    #[Override]
    public function rules(): array
    {
        return [
            [['tag', 'ip', 'method', 'ajax', 'console', 'url', 'statusCode', 'sqlCount', 'mailCount'], 'safe'],
        ];
    }

    /**
     * Returns an {@see ArrayDataProvider} over the manifest entries, applying the loaded filter values.
     *
     * @param array<int|string, mixed> $params Raw request parameters consumed by {@see \yii\base\Model::load()}.
     * @param list<RequestSummary> $models Manifest entries to wrap and filter.
     *
     * @return ArrayDataProvider Sortable, paginated provider with the filtered manifest entries.
     */
    public function search(array $params, array $models): ArrayDataProvider
    {
        $rows = array_map(HistoryRow::fromSummary(...), $models);

        $dataProvider = new ArrayDataProvider(
            [
                'allModels' => $rows,
                'sort' => [
                    'attributes' => [
                        'method',
                        'ip',
                        'tag',
                        'time',
                        'statusCode',
                        'sqlCount',
                        'mailCount',
                        'processingTime',
                        'peakMemory',
                    ],
                    'params' => GridViewConfig::sortParams(),
                ],
                'pagination' => GridViewConfig::paginationFromRequest(50),
            ],
        );

        if (!($this->load($params) && $this->validate())) {
            return $dataProvider;
        }

        $this->addCondition('tag', true);
        $this->addCondition('ip', true);
        $this->addCondition('method');
        $this->addCondition('url', true);
        $this->addCondition('statusCode');
        $this->addCondition('sqlCount');
        $this->addCondition('mailCount');

        $rows = self::filterAjax($this->filter($rows), $this->ajax);

        $dataProvider->allModels = ConsoleColumn::filter($rows, $this->console);

        return $dataProvider;
    }

    /**
     * Narrows the rows to AJAX requests or to the other captures.
     *
     * The flag is compared as a boolean, so `'0'` keeps the rows whose `ajax` flag is `false`.
     *
     * @param list<HistoryRow> $rows Rows to filter.
     * @param string $value Submitted filter value: `'1'` keeps the AJAX requests, `'0'` the other captures, and any
     * other value keeps every row.
     *
     * @return list<HistoryRow> Rows matching the filter.
     */
    private static function filterAjax(array $rows, string $value): array
    {
        if ($value !== '1' && $value !== '0') {
            return $rows;
        }

        return array_values(array_filter($rows, static fn(HistoryRow $row): bool => $row->ajax === ($value === '1')));
    }
}
