<?php

declare(strict_types=1);

namespace yii\debug\actions\db;

use Override;
use PHPForge\Debug\Panel\Db\{DbExplainSupport, DbMessage, QueryRow};
use Yii;
use yii\db\Exception as DbException;
use yii\debug\actions\Action;
use yii\debug\exception\Message;
use yii\debug\panels\DbPanel;
use yii\web\{BadRequestHttpException, HttpException, NotFoundHttpException};

use function ctype_digit;
use function is_string;

/**
 * Renders the EXPLAIN plan for a single captured SQL query.
 *
 * Maps to the `db-explain` route registered by {@see DbPanel::init()}; consumes `tag` (request snapshot) and `seq` (the
 * captured row's own sequence number) to locate the SQL statement and execute the driver-appropriate EXPLAIN command.
 * Malformed input answers `400` and an unknown tag or sequence answers `404`. An AJAX request gets both with an empty body,
 * so the inline workflow never renders an error page inside the grid.
 *
 * SQLite uses `EXPLAIN QUERY PLAN`; MySQL and PostgreSQL use plain `EXPLAIN`. Statements that produce no useful plan
 * and database rejections are handled as successful diagnostic responses so the captured query and the escaped reason
 * replace the result instead of a generic transport failure.
 */
class ExplainAction extends Action
{
    /**
     * Answers an AJAX request with the status alone, because the grid shows its own notice in place of the plan.
     *
     * @param HttpException $exception Error raised by the parameters or the data of the request.
     *
     * @return mixed `''` for an AJAX request, or the rendered error page.
     */
    #[Override]
    public function renderError(HttpException $exception): mixed
    {
        if (!Yii::$app->getRequest()->getIsAjax()) {
            return parent::renderError($exception);
        }

        Yii::$app->getResponse()->setStatusCodeByException($exception);

        return '';
    }

    /**
     * Runs the action.
     *
     * @param mixed $seq Sequence number of the captured row to explain; anything but a digit string answers `400`.
     * @param mixed $tag Request tag whose debug snapshot holds the query; anything but a non-empty string answers
     * `400`.
     * @param DbPanel $panel Panel instance resolved from the debug module's service locator by the standalone-action
     * binder.
     *
     * @throws BadRequestHttpException when the sequence number or the tag is malformed.
     * @throws NotFoundHttpException when the capture or the query does not exist.
     *
     * @return string Rendered view with the EXPLAIN results.
     */
    public function run(mixed $seq, mixed $tag, DbPanel $panel): string
    {
        if (!is_string($tag) || $tag === '' || !is_string($seq) || !ctype_digit($seq)) {
            throw new BadRequestHttpException(
                Message::QUERY_PARAMETERS_INVALID->getMessage(),
            );
        }

        $this->loadData($tag);

        $row = QueryRow::findBySequence($panel->getRows(), $seq);

        if ($row === null) {
            throw new NotFoundHttpException(
                Message::QUERY_NOT_FOUND->getMessage(),
            );
        }

        [$error, $results] = $this->explain($panel, $row);

        $this->prepareShell($panel, $tag);

        $params = ['error' => $error, 'query' => $row->getQuery(), 'results' => $results];

        return Yii::$app->request->isAjax
            ? $this->renderPartial('db-explain', $params)
            : $this->render('db-explain', $params);
    }

    /**
     * Runs the driver-appropriate EXPLAIN command for an explainable row.
     *
     * @param DbPanel $panel Panel owning the DB connection the plan runs on.
     * @param QueryRow $row Captured row to explain.
     *
     * @return array{0: string|null, 1: array<array-key, mixed>} Diagnostic message (`null` on success) paired with the
     * plan rows.
     */
    private function explain(DbPanel $panel, QueryRow $row): array
    {
        if ($row->isExplainable() === false) {
            return [DbMessage::EXPLAIN_UNAVAILABLE->value, []];
        }

        $db = $panel->getDb();

        $explainPrefix = DbExplainSupport::prefix($db->getDriverName() ?? '');

        try {
            return [null, $db->createCommand("{$explainPrefix}{$row->getQuery()}")->queryAll()];
        } catch (DbException $exception) {
            return [$exception->getMessage(), []];
        }
    }
}
