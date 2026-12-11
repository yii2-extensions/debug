<?php

declare(strict_types=1);

namespace yii\debug;

use PHPForge\Debug\Capture\CapturePolicy;
use PHPForge\Debug\Helper\{Coerce, SensitiveDataRedactor};
use ReflectionMethod;
use ReflectionParameter;
use Throwable;
use Yii;
use yii\base\{Action, InlineAction};
use yii\console\{Controller, Exception, Request};
use yii\helpers\Inflector;

use function implode;
use function is_array;
use function is_int;
use function lcfirst;
use function method_exists;

/**
 * Reads the console command the running application handles, with its argument and option values redacted.
 *
 * The command line is rebuilt from the parsed route, arguments and options instead of being copied from the process
 * arguments. A value is replaced with `[redacted]` when the capture policy denies the option name, the option an alias
 * stands for, or the name of the action parameter receiving a positional argument; an option name is checked both as
 * typed and in its camelCase form. `key=value` fragments in the remaining values are redacted as in other diagnostic
 * text. A positional secret received by a parameter whose name the policy allows stays visible.
 *
 * The rebuilt line writes `--name value` as `--name=value` and omits the `--` separator.
 */
final readonly class ConsoleCommand
{
    /**
     * Program shown at the start of every rebuilt command line.
     */
    public const string PROGRAM = 'php yii';

    /**
     * @param string $command Route of the action that ran, such as `migrate/up`; the requested route when no action
     * ran.
     * @param string $commandLine Rebuilt command line with sensitive values redacted.
     * @param string|null $handler Controller method or standalone action class that handled the command, or `null`
     * when no action ran.
     * @param array<int|string, mixed> $arguments Positional arguments keyed by the name of the action parameter
     * receiving them; a variadic parameter receives a list, and an argument no parameter receives keeps its position.
     * @param array<string, mixed> $options Options keyed by name, or by the option an alias stands for; an option
     * passed without a value is `true`.
     * @param int $exitCode Exit code of the command; `1` when an uncaught exception ended it.
     * @param Throwable|null $exception Uncaught exception being handled, or `null`.
     */
    private function __construct(
        public string $command,
        public string $commandLine,
        public string|null $handler,
        public array $arguments,
        public array $options,
        public int $exitCode,
        public Throwable|null $exception,
    ) {}

    /**
     * Reads the command the running application handles.
     *
     * A command line the request cannot parse yields an empty route and no arguments or options.
     *
     * @param Request $request Console request of the running application.
     * @param CapturePolicy $policy Policy deciding which names are sensitive.
     *
     * @return self Command read from the running application.
     */
    public static function read(Request $request, CapturePolicy $policy): self
    {
        [$route, $params] = self::resolve($request) ?? ['', []];

        $action = Yii::$app->requestedAction;

        $names = [];
        $variadic = null;

        foreach (self::parameters($action) as $parameter) {
            if ($parameter->isVariadic()) {
                $variadic = $parameter->getName();
            } else {
                $names[] = $parameter->getName();
            }
        }

        $controller = $action?->controller;

        $aliases = $controller instanceof Controller ? $controller->optionAliases() : [];

        $tokens = [];
        $arguments = [];
        $rest = [];
        $options = [];

        foreach ($params as $key => $value) {
            if (is_int($key)) {
                $name = $names[$key] ?? $variadic;

                $tokens[] = $text = self::text($policy, $name, $value);

                if (isset($names[$key])) {
                    $arguments[$names[$key]] = $text;
                } elseif ($variadic !== null) {
                    $rest[] = $text;
                } else {
                    $arguments[$key] = $text;
                }
            } elseif (is_array($value)) {
                foreach ($value as $alias => $aliasValue) {
                    $name = Coerce::string($aliases[$alias] ?? null, "{$alias}");

                    $options[$name] = $option = $aliasValue === true ? true : self::text($policy, $name, $aliasValue);

                    $tokens[] = self::token("-{$alias}", $option);
                }
            } else {
                $options[$key] = $option = $value === true ? true : self::text($policy, $key, $value);
                $tokens[] = self::token("--{$key}", $option);
            }
        }

        if ($variadic !== null && $rest !== []) {
            $arguments[$variadic] = $rest;
        }

        $exception = Yii::$app->getErrorHandler()->exception;

        return new self(
            $action?->getUniqueId() ?? $route,
            implode(' ', [self::PROGRAM, ...($route === '' ? [] : [$route]), ...$tokens]),
            self::handler($action),
            $arguments,
            $options,
            $exception === null ? Yii::$app->getResponse()->exitStatus : 1,
            $exception,
        );
    }

    /**
     * Returns the route requested on the command line, before the application resolves its default route.
     *
     * @param Request $request Console request of the running application.
     *
     * @return string|null Requested route, `''` when the command line names none, or `null` when it cannot be parsed.
     */
    public static function route(Request $request): string|null
    {
        return self::resolve($request)[0] ?? null;
    }

    /**
     * Returns the controller method or standalone action class that handled the command.
     *
     * @param Action|null $action Action that ran, or `null`.
     *
     * @return string|null Handler such as `app\commands\SiteController::actionIndex()`, or `null` when no action ran.
     */
    private static function handler(Action|null $action): string|null
    {
        if ($action === null) {
            return null;
        }

        if ($action instanceof InlineAction && $action->controller !== null) {
            return $action->controller::class . "::{$action->actionMethod}()";
        }

        return $action::class . '::run()';
    }

    /**
     * Returns whether the policy denies a name as typed or in its camelCase form.
     *
     * @param CapturePolicy $policy Policy deciding which names are sensitive.
     * @param string $name Option or parameter name, such as `api-token`.
     *
     * @return bool `true` when either form is sensitive; `false` otherwise.
     */
    private static function isSensitive(CapturePolicy $policy, string $name): bool
    {
        return $policy->isSensitiveKey($name) || $policy->isSensitiveKey(lcfirst(Inflector::id2camel($name)));
    }

    /**
     * Returns the parameters of the method that runs the action, in declaration order.
     *
     * @param Action|null $action Action that ran, or `null`.
     *
     * @return list<ReflectionParameter> Method parameters; `[]` when no action ran or the action defines no `run()`.
     */
    private static function parameters(Action|null $action): array
    {
        if ($action instanceof InlineAction && $action->controller !== null) {
            return (new ReflectionMethod($action->controller, $action->actionMethod))->getParameters();
        }

        if ($action !== null && method_exists($action, 'run')) {
            return (new ReflectionMethod($action, 'run'))->getParameters();
        }

        return [];
    }

    /**
     * Parses the command line into the requested route and its parameters.
     *
     * @param Request $request Console request of the running application.
     *
     * @return array{string, array<int|string, mixed>}|null Route and parameters, or `null` when the command line
     * cannot be parsed.
     */
    private static function resolve(Request $request): array|null
    {
        try {
            $resolved = $request->resolve();
        } catch (Exception) {
            return null;
        }

        $params = $resolved[1] ?? null;

        return [
            Coerce::string($resolved[0] ?? null),
            is_array($params) ? $params : [],
        ];
    }

    /**
     * Returns the value to persist for an argument or an option passed with a value.
     *
     * @param CapturePolicy $policy Policy deciding which names are sensitive.
     * @param string|null $name Option or parameter name, or `null` when no parameter receives the argument.
     * @param mixed $value Value parsed from the command line.
     *
     * @return string `[redacted]` when the name is sensitive; the value with sensitive fragments redacted otherwise.
     */
    private static function text(CapturePolicy $policy, string|null $name, mixed $value): string
    {
        if ($name !== null && self::isSensitive($policy, $name)) {
            return SensitiveDataRedactor::PLACEHOLDER;
        }

        return $policy->redactText(Coerce::string($value));
    }

    /**
     * Returns the command-line token of an option.
     *
     * @param string $flag Option flag, such as `--force` or `-f`.
     * @param string|true $value Persisted value, or `true` for an option passed without a value.
     *
     * @return string `$flag` alone for an option without a value; `$flag=value` otherwise.
     */
    private static function token(string $flag, string|true $value): string
    {
        return $value === true
            ? $flag
            : "{$flag}={$value}";
    }
}
