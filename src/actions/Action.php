<?php

declare(strict_types=1);

namespace yii\debug\actions;

use Exception;
use Override;
use PHPForge\Debug\Panel\PanelRenderContext;
use PHPForge\Debug\Storage\{ExceptionSnapshot, RequestSummary};
use PHPForge\Debug\Theme\ThemeResolver;
use PHPForge\Debug\View\Sidebar\SidebarView;
use Yii;
use yii\base\{InvalidConfigException, ViewContextInterface};
use yii\debug\collectors\MailCollector;
use yii\debug\exception\{CaptureNotFoundHttpException, Message};
use yii\debug\{LogTarget, Module, Panel};
use yii\debug\routing\DebugUrlGenerator;
use yii\debug\view\ViewMessage;
use yii\debug\widgets\shell\ShellContext;
use yii\debug\widgets\sidebar\SidebarDataNormalizer;
use yii\web\{HttpException, NotFoundHttpException, Response};

use function array_key_first;
use function dirname;
use function sprintf;

/**
 * Base class for the standalone debugger actions dispatched through {@see Module::$actionMap}.
 *
 * Owns the plumbing the removed debug controller used to provide: typed module access, manifest caching, per-tag
 * snapshot loading with retries, shared shell-context preparation, layout-wrapped view rendering, and the panel
 * error view.
 */
class Action extends \yii\web\Action implements ViewContextInterface
{
    /**
     * Summary metadata for the active debug entry, populated by {@see loadData()}.
     */
    public RequestSummary|null $summary = null;

    /**
     * @var array<string, RequestSummary>|null Cached manifest of available debug entries, indexed by tag.
     */
    private array|null $manifest = null;

    /**
     * Returns the owning debug module.
     *
     * @throws InvalidConfigException when the action was dispatched without a debug module.
     *
     * @return Module Owning debug module.
     */
    public function getDebugModule(): Module
    {
        $module = $this->getModule();

        if (!$module instanceof Module) {
            throw new InvalidConfigException(
                Message::DEBUG_ACTION_MODULE_INVALID->getMessage(),
            );
        }

        return $module;
    }

    /**
     * Returns the debug entry manifest, reloading it from the log target on demand.
     *
     * @param bool $forceReload `true` to bypass the in-memory cache and re-read the manifest from disk.
     *
     * @return array<string, RequestSummary> Manifest entries indexed by tag.
     */
    public function getManifest(bool $forceReload = false): array
    {
        if ($this->manifest === null || $forceReload) {
            $this->manifest = $this->getLogTarget()->loadManifest();
        }

        return $this->manifest;
    }

    /**
     * Returns the view directory shared by every debugger page.
     *
     * @return string Absolute path to the debugger views.
     */
    #[Override]
    public function getViewPath(): string
    {
        return dirname(__DIR__) . '/views/default';
    }

    /**
     * Loads the debug entry for the given tag into every registered panel.
     *
     * Retries up to `$maxRetry` times (waiting one second between attempts) because debug data is logged from a PHP
     * shutdown function whose execution may be delayed (notably when xdebug is enabled).
     *
     * @see https://github.com/yiisoft/yii2/issues/1504
     *
     * @param string $tag Tag of the debug entry to load.
     * @param int $maxRetry Maximum number of retries before giving up.
     *
     * @throws NotFoundHttpException when the tag cannot be located after every retry, or when the entry lacks a summary
     * block.
     */
    public function loadData(string $tag, int $maxRetry = 0): void
    {
        for ($retry = 0; $retry <= $maxRetry; ++$retry) {
            $manifest = $this->getManifest($retry > 0);

            if (isset($manifest[$tag])) {
                $summary = $this->getLogTarget()->loadTagToPanels($tag);

                if ($summary === null) {
                    throw new NotFoundHttpException(
                        Message::DEBUG_DATA_SUMMARY_MISSING->getMessage($tag),
                    );
                }

                $this->summary = $summary;

                return;
            }

            if ($retry < $maxRetry) {
                // `sleep` stays unimported so `MockerExtension` can swap it in tests.
                sleep(1);
            }
        }

        throw new CaptureNotFoundHttpException($tag);
    }

    /**
     * Prepares the shared shell for a request panel or nested panel action.
     *
     * @param Panel $activePanel Panel focused by the rendered page.
     * @param string $tag Tag of the loaded debug entry.
     *
     * @throws NotFoundHttpException when no summary was loaded for the tag.
     */
    public function prepareShell(Panel $activePanel, string $tag): void
    {
        $manifest = $this->getManifest();

        $sidebar = SidebarDataNormalizer::fromView(
            $this->getDebugModule()->panels,
            $manifest,
            $activePanel,
            $tag,
            $this->summary ?? throw new NotFoundHttpException(
                Message::DEBUG_DATA_SUMMARY_UNAVAILABLE->getMessage($tag),
            ),
        );

        Yii::$app->getView()->params['debugShell'] = $this->createShellContext(
            ShellContext::MODE_VIEW,
            $manifest,
            $tag,
            $this->summary,
            $sidebar,
        );
    }

    /**
     * Renders a debugger view wrapped in the shared page layout.
     *
     * @param string $view View name relative to {@see getViewPath()}.
     * @param array<string, mixed> $params View parameters.
     *
     * @return string Rendered page markup.
     */
    public function render(string $view, array $params = []): string
    {
        $content = $this->renderPartial($view, $params);

        return Yii::$app->getView()->renderFile(
            $this->getDebugModule()->getLayoutPath() . '/main.php',
            ['content' => $content],
            $this,
        );
    }

    /**
     * Answers an error of this action inside the debugger, so the host application never renders it with its layout.
     *
     * An AJAX request gets the notice alone, as it gets the content of a successful action.
     *
     * @param HttpException $exception Error raised by the parameters, the method, or the data of the request.
     *
     * @return mixed Rendered page, or another response body an action answers with.
     */
    public function renderError(HttpException $exception): mixed
    {
        $response = Yii::$app->getResponse();

        $response->format = Response::FORMAT_HTML;

        $response->setStatusCodeByException($exception);

        $isCapture = $exception instanceof CaptureNotFoundHttpException;

        $params = [
            'explanation' => $isCapture
                ? sprintf(ViewMessage::CAPTURE_ROTATION->value, $this->getDebugModule()->historySize)
                : '',
            'headline' => $isCapture ? ViewMessage::CAPTURE_NOT_FOUND_HEADLINE->value : $exception->getName(),
            'message' => $exception->getMessage(),
        ];

        if (Yii::$app->getRequest()->getIsAjax()) {
            return $this->renderPartial('error', $params);
        }

        $this->prepareErrorShell();

        return $this->render('error', $params);
    }

    /**
     * Renders a debugger view without the page layout.
     *
     * @param string $view View name relative to {@see getViewPath()}.
     * @param array<string, mixed> $params View parameters.
     *
     * @return string Rendered view markup.
     */
    public function renderPartial(string $view, array $params = []): string
    {
        return Yii::$app->getView()->render($view, $params, $this);
    }

    /**
     * Runs the action and answers the errors of the request, those with a `4xx` status, through {@see renderError()}.
     *
     * Any other exception is a failure of the debugger and stays with the error handler of the application.
     *
     * @param array<array-key, mixed> $params Parameters bound to `run()`.
     *
     * @return mixed Result of the action.
     */
    #[Override]
    public function runWithParams(array $params)
    {
        try {
            return parent::runWithParams($params);
        } catch (Exception $exception) {
            if ($exception instanceof HttpException && $exception->statusCode < 500) {
                return $this->renderError($exception);
            }

            throw $exception;
        }
    }

    /**
     * Forces the HTML response format and installs the bare shell before the action body runs.
     */
    #[Override]
    protected function beforeRun()
    {
        Yii::$app->getResponse()->format = Response::FORMAT_HTML;
        Yii::$app->getView()->params['debugShell'] = $this->createBareShellContext();

        return parent::beforeRun();
    }

    /**
     * Builds the bare shell installed by {@see beforeRun()} through {@see Module::getShellContextFactory()}.
     *
     * @return ShellContext Shell that echoes raw content without the brand bar or sidebar.
     */
    protected function createBareShellContext(): ShellContext
    {
        return $this->getDebugModule()->getShellContextFactory()->bare($this->resolveTheme());
    }

    /**
     * Builds the portable state available to shared panel renderers for the active snapshot.
     *
     * @param Panel $panel Panel being rendered.
     * @param string $tag Capture under inspection.
     *
     * @return PanelRenderContext State shared with the portable renderers.
     */
    protected function createPanelRenderContext(Panel $panel, string $tag): PanelRenderContext
    {
        return new PanelRenderContext(
            tag: $tag,
            panel: $panel->id,
            queryParams: Yii::$app->getRequest()->getQueryParams(),
            theme: $this->resolveTheme(),
            urls: new DebugUrlGenerator($this->getDebugModule()->getUniqueId()),
        );
    }

    /**
     * Builds the shared shell for an index or view page through {@see Module::getShellContextFactory()}.
     *
     * @param string $mode One of the {@see ShellContext} mode constants.
     * @param array<string, RequestSummary> $manifest Manifest entries indexed by tag.
     * @param string|null $activeTag Tag focused by the page, or `null` on the index.
     * @param RequestSummary|null $summary Summary of the focused entry, or `null` on the index.
     * @param SidebarView $sidebar Prepared sidebar payload.
     *
     * @return ShellContext Shell for the requested page.
     */
    protected function createShellContext(
        string $mode,
        array $manifest,
        string|null $activeTag,
        RequestSummary|null $summary,
        SidebarView $sidebar,
    ): ShellContext {
        return $this->getDebugModule()
            ->getShellContextFactory()
            ->forSnapshot($mode, $this->resolveTheme(), $manifest, $activeTag, $summary, $sidebar);
    }

    /**
     * Returns the initialized debug log target.
     *
     * @throws InvalidConfigException when the module was not bootstrapped before the action is used.
     *
     * @return LogTarget Log target used to read the manifest and per-tag panel payloads.
     */
    protected function getLogTarget(): LogTarget
    {
        $logTarget = $this->getDebugModule()->logTarget;

        if (!$logTarget instanceof LogTarget) {
            throw new InvalidConfigException(
                Message::LOG_TARGET_NOT_INITIALIZED_FOR_LOADING->getMessage(),
            );
        }

        return $logTarget;
    }

    /**
     * Returns the registered mail collector.
     *
     * @throws NotFoundHttpException when no mail collector is registered on the module.
     *
     * @return MailCollector Mail collector used to resolve captured mail files.
     */
    protected function getMailCollector(): MailCollector
    {
        $collector = $this->getDebugModule()->getCollectorCoordinator()->collector('mail');

        if (!$collector instanceof MailCollector) {
            throw new NotFoundHttpException(
                Message::MAIL_COLLECTOR_NOT_FOUND->getMessage(),
            );
        }

        return $collector;
    }

    /**
     * Returns a registered panel by ID.
     *
     * @param string $id Panel ID to resolve.
     *
     * @throws NotFoundHttpException when the module has no panel registered under the given ID.
     *
     * @return Panel Panel instance matching the given ID.
     */
    protected function getPanel(string $id): Panel
    {
        $panel = $this->getDebugModule()->panels[$id] ?? null;

        if (!$panel instanceof Panel) {
            throw new NotFoundHttpException(
                Message::DEBUG_PANEL_NOT_FOUND->getMessage($id),
            );
        }

        return $panel;
    }

    /**
     * Prepares the shared shell for the request history page.
     *
     * @param array<string, RequestSummary> $manifest Manifest entries indexed by tag.
     * @param string $cursor Active history-cursor tag, or `''` when none is selected.
     */
    protected function prepareIndexShell(array $manifest, string $cursor): void
    {
        $sidebar = SidebarDataNormalizer::fromIndex($this->getDebugModule()->panels, $manifest, $cursor);

        Yii::$app->getView()->params['debugShell'] = $this->createShellContext(
            ShellContext::MODE_INDEX,
            $manifest,
            null,
            null,
            $sidebar,
        );
    }

    /**
     * Renders a JSON-safe panel exception snapshot through Yii's exception view.
     *
     * `ErrorHandler::renderFile()` accepts mixed params, so the immutable exception snapshot can use the view's
     * duck-typed `$exception` slot without recreating or executing the original throwable.
     *
     * @param ExceptionSnapshot $error Exception captured by the panel, typically via {@see Panel::getError()}.
     *
     * @return string Rendered exception view body.
     */
    protected function renderPanelError(ExceptionSnapshot $error): string
    {
        $errorHandler = Yii::$app->errorHandler;

        Yii::$app->getResponse()->setStatusCode(500);

        return $errorHandler->renderFile('@yii/views/errorHandler/exception.php', ['exception' => $error]);
    }

    /**
     * Resolves the effective light or dark theme.
     *
     * @return string Effective theme: `'light'` or `'dark'`.
     */
    protected function resolveTheme(): string
    {
        $request = Yii::$app->getRequest();

        $raw = $request->getCookies()->getValue(ThemeResolver::COOKIE)
            ?? $_COOKIE[ThemeResolver::COOKIE]
            ?? null;

        return ThemeResolver::resolve([ThemeResolver::COOKIE => $raw], $request->getQueryParams());
    }

    /**
     * Prepares the shared shell for an error page, which describes no capture.
     *
     * The header and the menu follow the capture the action loaded, or else the newest one.
     */
    private function prepareErrorShell(): void
    {
        $manifest = $this->getManifest();

        $newestTag = array_key_first($manifest);

        if ($this->summary === null && $newestTag !== null) {
            $this->summary = $this->getLogTarget()->loadTagToPanels($newestTag);
        }

        Yii::$app->getView()->params['debugShell'] = $this->createShellContext(
            ShellContext::MODE_VIEW,
            $manifest,
            $this->summary?->tag,
            null,
            SidebarDataNormalizer::fromStandalone($this->getDebugModule()->panels, $manifest),
        );
    }
}
