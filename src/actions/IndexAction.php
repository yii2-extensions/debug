<?php

declare(strict_types=1);

namespace yii\debug\actions;

use PHPForge\Debug\Helper\Coerce;
use Yii;
use yii\debug\exception\Message;
use yii\debug\models\search\DebugSearch;
use yii\web\BadRequestHttpException;

use function array_key_first;
use function array_values;
use function is_array;
use function is_scalar;

/**
 * Renders the request history page listing every captured debug entry.
 *
 * An empty store renders the page with an empty grid.
 */
class IndexAction extends Action
{
    /**
     * Runs the action.
     *
     * @throws BadRequestHttpException When a History filter value is not a scalar, such as `Debug[tag][]=x`.
     *
     * @return string Rendered index view.
     */
    public function run(): string
    {
        $searchModel = new DebugSearch();

        $params = Yii::$app->getRequest()->getQueryParams();

        self::assertScalarFilters($params[$searchModel->formName()] ?? []);

        $manifest = $this->getManifest();

        $dataProvider = $searchModel->search($params, array_values($manifest));

        $tag = array_key_first($manifest);

        if ($tag !== null) {
            $this->loadData($tag);
        }

        $cursor = Coerce::string(Yii::$app->getRequest()->get('cursor'));

        $this->prepareIndexShell($manifest, $cursor);

        return $this->render(
            'index',
            [
                'dataProvider' => $dataProvider,
                'manifest' => $manifest,
                'panels' => $this->getDebugModule()->panels,
                'searchModel' => $searchModel,
            ],
        );
    }

    /**
     * Rejects a filter value the search model cannot hold.
     *
     * @param mixed $filters Filter values submitted under the search form name.
     *
     * @throws BadRequestHttpException When a filter value is not a scalar.
     */
    private static function assertScalarFilters(mixed $filters): void
    {
        if (!is_array($filters)) {
            return;
        }

        foreach ($filters as $name => $value) {
            if (!is_scalar($value)) {
                throw new BadRequestHttpException(
                    Message::HISTORY_FILTER_INVALID->getMessage($name),
                );
            }
        }
    }
}
