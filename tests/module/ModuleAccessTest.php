<?php

declare(strict_types=1);

namespace yii\debug\tests\module;

use PHPUnit\Framework\Attributes\{DataProviderExternal, Group, TestWith};
use ReflectionMethod;
use Yii;
use yii\base\{Action, Controller};
use yii\debug\actions\{
    Action as DebugAction,
    CompareAction,
    DownloadMailAction,
    IndexAction,
    PhpInfoAction,
    ToolbarDataAction,
    ViewAction,
};
use yii\debug\actions\db\ExplainAction;
use yii\debug\actions\queue\JobAction;
use yii\debug\exception\Message;
use yii\debug\Module;
use yii\debug\tests\provider\ModuleProvider;
use yii\debug\tests\support\ModuleTestCase;
use yii\log\Dispatcher;
use yii\web\{ForbiddenHttpException, MethodNotAllowedHttpException};

use function is_array;
use function is_string;

/**
 * Unit tests for {@see Module} covering `checkAccess` callbacks, IP/CIDR and hostname allowlists, denial warnings,
 * runtime allowlist changes, action-specific access-denial handling, and the request methods of read-only actions.
 *
 * {@see ModuleProvider} for test case data providers.
 */
#[Group('module')]
final class ModuleAccessTest extends ModuleTestCase
{
    /**
     * @param class-string<DebugAction> $class Built-in action that only reads captures.
     */
    #[TestWith([CompareAction::class])]
    #[TestWith([DownloadMailAction::class])]
    #[TestWith([ExplainAction::class])]
    #[TestWith([IndexAction::class])]
    #[TestWith([JobAction::class])]
    #[TestWith([PhpInfoAction::class])]
    #[TestWith([ToolbarDataAction::class])]
    #[TestWith([ViewAction::class])]
    public function testBeforeActionAcceptsGetAndHeadOnAReadOnlyAction(string $class): void
    {
        $module = $this->allowedModule();

        foreach (['GET', 'HEAD'] as $method) {
            $_SERVER['REQUEST_METHOD'] = $method;

            self::assertTrue(
                $module->beforeAction(new $class('read')),
                "'{$method}' must reach an action that only reads captures.",
            );
        }
    }

    public function testBeforeActionLeavesOtherActionsToTheirOwnMethodRules(): void
    {
        $module = $this->allowedModule();

        $_SERVER['REQUEST_METHOD'] = 'POST';

        self::assertTrue(
            $module->beforeAction(new Action('custom', new Controller('default', $module))),
            'An action outside the built-in read-only set must keep its own method rules.',
        );
    }

    public function testBeforeActionReturnsFalseForToolbarDataRouteUnderAccessDenial(): void
    {
        $module = new Module('debug');

        $module->allowedIPs = ['10.0.0.1'];
        $module->disableIpRestrictionWarning = true;

        Yii::$app->setModule(
            'debug',
            $module,
        );

        $action = new Action('toolbar-data', new Controller('default', $module));

        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        self::assertFalse(
            $module->beforeAction($action),
            "Denied access to the 'toolbar-data' action must return 'false' instead of throwing.",
        );
    }

    public function testCheckAccessAppliesCallbackBeforeGrantingAccess(): void
    {
        $module = new Module('debug');

        $module->allowedIPs = ['*'];
        $module->disableCallbackRestrictionWarning = true;
        $module->checkAccessCallback = static fn(): bool => false;

        self::assertFalse(
            $this->invoke($module, 'checkAccess'),
            "Returning anything other than 'true' must deny access.",
        );
    }

    public function testCheckAccessEmitsWarningWhenCallbackDeniesWithWarningEnabled(): void
    {
        $module = new Module('debug');

        $module->allowedIPs = ['*'];
        $module->disableCallbackRestrictionWarning = false;
        $module->checkAccessCallback = static fn(): bool => false;

        Yii::getLogger()->dispatcher = self::createStub(Dispatcher::class);
        Yii::getLogger()->messages = [];

        self::assertFalse(
            $this->invoke($module, 'checkAccess'),
            "Callback denying access must return 'false'.",
        );
        self::assertStringContainsString(
            'Access to debugger is denied due to checkAccessCallback.',
            $this->collectLoggedMessages(),
            'Callback denial must be logged when warnings are enabled.',
        );
    }

    public function testCheckAccessGrantsWhenCallbackApproves(): void
    {
        $module = new Module('debug');

        $module->allowedIPs = ['*'];
        $module->checkAccessCallback = static fn(): bool => true;

        self::assertTrue(
            $this->invoke($module, 'checkAccess'),
            "Returning 'true' must grant access after the IP filter passes.",
        );
    }

    /**
     * @param list<string> $allowedIPs
     */
    #[DataProviderExternal(ModuleProvider::class, 'checkAccessCases')]
    public function testCheckAccessHonorsAllowedIpAndCidrFilters(
        array $allowedIPs,
        string $userIp,
        bool $expectedResult,
    ): void {
        $module = new Module('debug');

        $module->allowedIPs = $allowedIPs;

        $_SERVER['REMOTE_ADDR'] = $userIp;

        self::assertSame(
            $expectedResult,
            $this->invoke(
                $module,
                'checkAccess',
            ),
            'Allowed IP filters must accept matches and reject non-matching addresses.',
        );
    }

    public function testCheckAccessLogsExactIpRestrictionWarning(): void
    {
        $module = new Module('debug');

        $module->allowedIPs = ['10.0.0.1'];
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        Yii::getLogger()->dispatcher = self::createStub(Dispatcher::class);
        Yii::getLogger()->messages = [];

        self::assertFalse(
            $this->invoke($module, 'checkAccess'),
            'Unlisted IP must be rejected.',
        );
        self::assertSame(
            'Access to debugger is denied due to IP address restriction. The requesting IP address is 127.0.0.1',
            $this->collectLoggedMessages(),
            'Denied IP access must emit the exact warning.',
        );
    }

    public function testCheckAccessMatchesAllowedHostsViaDnsResolution(): void
    {
        $module = new Module('debug');

        $module->allowedIPs = [];
        $module->allowedHosts = ['localhost'];

        $_SERVER['REMOTE_ADDR'] = gethostbyname('localhost');

        self::assertTrue(
            $this->invoke($module, 'checkAccess'),
            'Must be resolved via DNS and matched against the requester IP.',
        );
    }

    public function testCheckAccessUsesTheCurrentPublicAllowlistConfiguration(): void
    {
        $module = new Module('debug');

        $module->allowedIPs = ['*'];

        self::assertTrue(
            $this->invoke($module, 'checkAccess'),
            'The initial allowlist must grant access.',
        );

        $module->allowedIPs = [];
        $module->disableIpRestrictionWarning = true;

        self::assertFalse(
            $this->invoke($module, 'checkAccess'),
            'A later public allowlist update must take effect on the next access check.',
        );
    }

    /**
     * @param class-string $class Library class exposing the stable entry point.
     * @param 'protected'|'public' $visibility Access required by consumers or subclasses.
     */
    #[TestWith([Module::class, 'checkAccess', 'protected'])]
    #[TestWith([Module::class, 'coreActionMap', 'protected'])]
    #[TestWith([Module::class, 'initActionMap', 'protected'])]
    #[TestWith([Module::class, 'initCollectors', 'protected'])]
    #[TestWith([Module::class, 'initPanels', 'protected'])]
    public function testExtensionEntryPointsRetainVisibility(string $class, string $method, string $visibility): void
    {
        $entry = new ReflectionMethod($class, $method);

        self::assertTrue(
            $visibility === 'public' ? $entry->isPublic() : $entry->isProtected(),
            "{$class}::{$method} must retain {$visibility} access for consuming applications.",
        );
    }

    public function testThrowForbiddenHttpExceptionBeforeTheMethodCheckForADeniedAddress(): void
    {
        $module = new Module('debug');

        $module->allowedIPs = ['10.0.0.1'];
        $module->disableIpRestrictionWarning = true;

        Yii::$app->setModule(
            'debug',
            $module,
        );

        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['REQUEST_METHOD'] = 'POST';

        $this->expectException(ForbiddenHttpException::class);
        $this->expectExceptionMessage(
            Message::ACCESS_DENIED->getMessage(),
        );

        $module->beforeAction(new IndexAction('index'));
    }

    public function testThrowForbiddenHttpExceptionForRemovedToolbarActionUnderAccessDenial(): void
    {
        $module = new Module('debug');

        $module->allowedIPs = ['10.0.0.1'];
        $module->disableIpRestrictionWarning = true;

        Yii::$app->setModule(
            'debug',
            $module,
        );

        $action = new Action('toolbar', new Controller('default', $module));

        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        $this->expectException(ForbiddenHttpException::class);
        $this->expectExceptionMessage(
            Message::ACCESS_DENIED->getMessage(),
        );

        $module->beforeAction($action);
    }

    public function testThrowForbiddenHttpExceptionWhenAccessDeniedOnNonToolbarAction(): void
    {
        $module = new Module('debug');

        $module->allowedIPs = ['10.0.0.0'];
        $module->disableIpRestrictionWarning = true;

        Yii::$app->setModule(
            'debug',
            $module,
        );

        $action = new Action('view', new Controller('default', $module));

        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        $this->expectException(ForbiddenHttpException::class);
        $this->expectExceptionMessage(
            Message::ACCESS_DENIED->getMessage(),
        );

        $module->beforeAction($action);
    }

    /**
     * @param class-string<DebugAction> $class Built-in action that only reads captures.
     */
    #[TestWith([CompareAction::class, 'POST'])]
    #[TestWith([DownloadMailAction::class, 'PUT'])]
    #[TestWith([ExplainAction::class, 'POST'])]
    #[TestWith([IndexAction::class, 'DELETE'])]
    #[TestWith([JobAction::class, 'POST'])]
    #[TestWith([PhpInfoAction::class, 'PATCH'])]
    #[TestWith([ToolbarDataAction::class, 'POST'])]
    #[TestWith([ViewAction::class, 'POST'])]
    public function testThrowMethodNotAllowedHttpExceptionForAWriteMethodOnAReadOnlyAction(
        string $class,
        string $method,
    ): void {
        $module = $this->allowedModule();

        $_SERVER['REQUEST_METHOD'] = $method;

        try {
            $module->beforeAction(new $class('read'));

            self::fail(
                "'{$method}' must be refused.",
            );
        } catch (MethodNotAllowedHttpException $exception) {
            self::assertSame(
                Message::GET_OR_HEAD_ONLY->getMessage(),
                $exception->getMessage(),
                'The refusal must name the allowed methods.',
            );
            self::assertSame(
                'GET, HEAD',
                Yii::$app->getResponse()->getHeaders()->get('Allow'),
                "The response must list the allowed methods in 'Allow'.",
            );
        }
    }

    /**
     * Builds a module that allows every address, registered on the application.
     */
    private function allowedModule(): Module
    {
        $module = new Module('debug');

        $module->allowedIPs = ['*'];

        Yii::$app->setModule(
            'debug',
            $module,
        );

        return $module;
    }

    /**
     * Concatenates the active logger message bodies for access-denial assertions.
     */
    private function collectLoggedMessages(): string
    {
        $messages = $this->getInaccessibleProperty(Yii::getLogger(), 'messages');

        $out = '';

        if (is_iterable($messages)) {
            foreach ($messages as $message) {
                if (is_array($message) && isset($message[0]) && is_string($message[0])) {
                    $out .= $message[0];
                }
            }
        }

        return $out;
    }
}
