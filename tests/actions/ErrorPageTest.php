<?php

declare(strict_types=1);

namespace yii\debug\tests\actions;

use Exception;
use PHPForge\Debug\Panel\Db\DbSnapshot;
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use RuntimeException;
use UIAwesome\Html\Helper\Encode;
use Xepozz\InternalMocker\MockerState;
use Yii;
use yii\base\{Application, InlineAction};
use yii\debug\actions\Action;
use yii\debug\actions\queue\JobAction;
use yii\debug\exception\Message;
use yii\debug\Module;
use yii\debug\panels\QueuePanel;
use yii\debug\tests\provider\ErrorPageProvider;
use yii\debug\tests\support\ActionTestCase;
use yii\debug\tests\support\stub\ConfigurableAction;
use yii\filters\VerbFilter;
use yii\web\{Controller, ForbiddenHttpException, MethodNotAllowedHttpException, Response};

/**
 * Tests the errors of the debugger actions as the application dispatches them, and the settings of the host around them.
 *
 * {@see ErrorPageProvider} for test case data providers.
 */
#[Group('actions')]
final class ErrorPageTest extends ActionTestCase
{
    /**
     * Asset bundle configuration of the host application.
     */
    private const array HOST_BUNDLES = ['app\assets\Theme' => ['minified' => true]];

    public function testAjaxRequestGetsTheNoticeAlone(): void
    {
        $this->bootHost();

        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';

        $html = Yii::$app->runAction('debug/view', ['tag' => 'gone']);

        self::assertIsString(
            $html,
            'The notice must be rendered.',
        );
        self::assertStringStartsWith(
            '<div class="yii-debug-empty-state">',
            $html,
            'A fragment must not carry the page around it.',
        );
        self::assertSame(
            404,
            Yii::$app->getResponse()->getStatusCode(),
            'The status must stay the one of the error.',
        );
    }

    public function testDeniedVisitorSeesNothingOfTheDebugger(): void
    {
        $module = $this->bootHost();

        $module->allowedIPs = [];

        try {
            Yii::$app->runAction('debug/view', ['tag' => 'gone']);

            self::fail(
                'The access must be denied.',
            );
        } catch (Exception $exception) {
            self::assertInstanceOf(
                ForbiddenHttpException::class,
                $exception,
                'The denial must reach the error handler of the host.',
            );
            self::assertSame(
                self::HOST_BUNDLES,
                Yii::$app->getAssetManager()->bundles,
                'The error page of the host must keep its bundles.',
            );
        }
    }

    /**
     * @param string $action Action ID.
     * @param array<string, mixed> $params Query parameters.
     * @param int $status Expected status.
     * @param string $headline Expected headline.
     * @param string $message Expected message.
     */
    #[DataProviderExternal(ErrorPageProvider::class, 'rejectedRequests')]
    public function testErrorIsShownInsideTheDebugger(
        string $action,
        array $params,
        int $status,
        string $headline,
        string $message,
    ): void {
        $module = $this->bootHost();

        $this->writeDebugSnapshot($module, 'kept', ['db' => new DbSnapshot([])]);

        $_GET = $params;

        $html = Yii::$app->runAction("debug/{$action}", $params);

        $this->assertErrorPage($status, $message, $html);

        self::assertStringContainsString(
            Encode::content($headline),
            $html,
            'The headline must name the kind of error.',
        );
        self::assertSame(
            Response::FORMAT_HTML,
            Yii::$app->getResponse()->format,
            'The error must be a page.',
        );
        self::assertSame(
            self::HOST_BUNDLES,
            Yii::$app->getAssetManager()->bundles,
            'The host must get its bundles back.',
        );
    }

    public function testErrorPageFollowsTheNewestCaptureInItsHeaderAndMenu(): void
    {
        $module = $this->bootHost();

        $this->writeDebugSnapshot($module, 'kept', ['db' => new DbSnapshot([])]);

        $html = Yii::$app->runAction('debug/view', ['tag' => 'gone']);

        self::assertIsString(
            $html,
            'The error must be rendered.',
        );

        self::assertStringContainsString(
            'panel=config&amp;tag=kept',
            $html,
            'The Config chip must open a capture that exists.',
        );
        self::assertStringNotContainsString(
            'panel=log',
            $html,
            'The menu must not offer a panel the capture lacks.',
        );
        self::assertStringContainsString(
            'History keeps the newest 50 captures and removes the older ones;',
            $html,
            'The page must say why a capture disappears.',
        );
    }

    public function testFailureOfTheDebuggerStaysWithTheHost(): void
    {
        $this->bootHost(
            [
                'fails' => [
                    'class' => (new class ('fails') extends Action {
                        public function run(): never
                        {
                            throw new RuntimeException('Broken panel.');
                        }
                    })::class,
                    '__construct()' => ['fails'],
                ],
            ],
        );

        try {
            Yii::$app->runAction('debug/fails');

            self::fail(
                'The failure must reach the error handler.',
            );
        } catch (RuntimeException $exception) {
            self::assertSame(
                'Broken panel.',
                $exception->getMessage(),
                'The original failure must propagate.',
            );
        }

        self::assertSame(
            [],
            Yii::$app->getAssetManager()->bundles,
            'The action must have run with the settings of the debugger.',
        );

        // the error handler renders its page through an action of the host.
        $controller = new Controller('site', Yii::$app);

        Yii::$app->beforeAction(new InlineAction('error', $controller, 'actionError'));

        self::assertSame(
            self::HOST_BUNDLES,
            Yii::$app->getAssetManager()->bundles,
            'The error page of the host must get its bundles back.',
        );
    }

    public function testMissingPhpInfoIsExplained(): void
    {
        $this->bootHost();

        MockerState::addCondition(
            'yii\debug\actions',
            'function_exists',
            ['phpinfo'],
            false,
        );

        $this->assertErrorPage(
            404,
            Message::PHP_INFO_DISABLED->getMessage(),
            Yii::$app->runAction('debug/php-info'),
        );
    }

    public function testRejectedMethodIsShownInsideTheDebugger(): void
    {
        $this->bootHost();

        $_SERVER['REQUEST_METHOD'] = 'POST';

        self::assertNull(
            Yii::$app->runAction('debug/view'),
            'The action must not run.',
        );

        $this->assertErrorPage(
            405,
            Message::GET_OR_HEAD_ONLY->getMessage(),
            Yii::$app->getResponse()->data,
        );

        self::assertSame(
            'GET, HEAD',
            Yii::$app->getResponse()->getHeaders()->get('Allow'),
            'The response must keep naming the allowed methods.',
        );

        Yii::$app->trigger(Application::EVENT_AFTER_REQUEST);

        self::assertSame(
            self::HOST_BUNDLES,
            Yii::$app->getAssetManager()->bundles,
            'The next request of a worker must not see the settings of the debugger.',
        );
    }

    public function testRejectedMethodOfAForeignActionStaysWithTheHost(): void
    {
        $module = $this->bootHost(['foreign' => ConfigurableAction::class]);

        $module->attachBehavior('verbs', ['class' => VerbFilter::class, 'actions' => ['*' => ['PUT']]]);

        $this->expectException(MethodNotAllowedHttpException::class);

        Yii::$app->runAction('debug/foreign');
    }

    public function testRequestEndKeepsTheBundlesTheHostRegistered(): void
    {
        $this->bootHost();

        Yii::$app->getAssetManager()->bundles = [];
        Yii::$app->trigger(Application::EVENT_AFTER_REQUEST);

        self::assertSame(
            [],
            Yii::$app->getAssetManager()->bundles,
            'A request without a debugger action must be left alone.',
        );
    }

    public function testToolbarDataAnswersAnErrorAsJson(): void
    {
        $this->bootHost();

        self::assertSame(
            ['error' => 'Missing required parameters: tag'],
            Yii::$app->runAction('debug/toolbar-data'),
            'The toolbar must be able to read the error.',
        );
        self::assertSame(
            [400, Response::FORMAT_JSON],
            [Yii::$app->getResponse()->getStatusCode(), Yii::$app->getResponse()->format],
            'The format must stay the one of the endpoint.',
        );
    }

    public function testViewWithoutAnyCaptureExplainsIt(): void
    {
        $this->bootHost();

        $this->assertErrorPage(
            404,
            Message::DEBUG_DATA_EMPTY->getMessage(),
            Yii::$app->runAction('debug/view'),
        );
    }

    /**
     * Boots the debugger in an application that configures its asset bundles.
     *
     * @param array<string, array<string, mixed>|class-string> $actions Actions added to the debugger.
     */
    private function bootHost(array $actions = []): Module
    {
        $module = $this->bootDebugModule();

        // the Queue extension, whose panel declares this action, is not installed.
        $module->set(QueuePanel::class, new QueuePanel(['module' => $module]));

        $module->actionMap = [
            ...$module->actionMap,
            'queue-job' => JobAction::class,
            ...$actions,
        ];

        Yii::$app->getAssetManager()->bundles = self::HOST_BUNDLES;

        return $module;
    }
}
