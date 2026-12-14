# Configuration reference

Add only the options you need to the existing development-only module configuration:

```php
$config['modules']['debug']['historySize'] = 50;
$config['modules']['debug']['dataPath'] = '@runtime/debug';
$config['modules']['debug']['toolbarPosition'] = 'bottom';
```

These are the defaults: up to 50 retained requests, captures stored under `@runtime/debug`, and a bottom toolbar. The
storage path accepts a registered Yii alias.

Captured mail is stored as `.eml` files in the `mail` directory of `dataPath`, so configurations with different data
paths keep separate mail, and a file is deleted once no retained capture of its store references it. Mail downloads
serve only those referenced files. To keep the mail elsewhere, configure the mail collector:

```php
$config['modules']['debug']['collectors']['mail'] = [
    'class' => \yii\debug\collectors\MailCollector::class,
    'mailPath' => '@runtime/debug-mail',
];
```

Cleanup failures are written to the PHP error log, because they happen while the capture is written.

## Access and capture policy

`allowedIPs` defaults to loopback and accepts exact IPs, wildcards and CIDR ranges. A wildcard compares only the text
before its first `*`: `192.168.*.10` also allows `192.168.1.20`. Use exact addresses or CIDR ranges for narrow rules.
`allowedHosts` resolves configured hosts to addresses. `checkAccessCallback` receives the current action or `null`; it
runs only after the IP/host check allows access and must return `true`. Keep access limited to trusted development
requests. The built-in pages that only read captures answer `GET` and `HEAD`, and any other method with `405`; the user
switch accepts only `POST` with a valid CSRF token.

`sensitiveKeys`, `sensitiveKeyPrefixes` and `sensitiveKeyPatterns` control the capture policy. Extend the default exact
keys rather than replacing them. `maxBodyBytes` bounds raw request/response body capture. See the
[redaction example](examples.md#inspect-an-application-event).

- The Request panel also redacts the CSRF parameter and header of the request and the session key holding the identity
  auth key (`__authKey` unless the user component names another), under the names the application configures.
- Sensitive query values are redacted in every copy of the request URL the Request panel keeps: the History URL,
  `REQUEST_URI`, `QUERY_STRING`, URL-valued headers such as `Referer` and `Location`, their `HTTP_*` server variables,
  and the `argv` PHP fills from the query string. These copies show the query re-encoded.
- Text log messages are stored as written; the policy does not redact them. The PSR-3 context of a `PsrMessage` is
  redacted. An exception logged as an object, as the Yii error handler logs an uncaught one, is shown as the Console
  panel stores it: the class, message and origin of each exception in its chain, with `key=value` fragments of the
  messages redacted, followed by the source locations of its stack frames, without the call arguments PHP renders.
- SQL diagnostics, mail content and attachments, dumps and profiling labels are stored as written. Keep secrets out of
  these diagnostics, disable the collectors you do not need, and treat stored captures as sensitive.
- Access rules decide who may read captures, not which requests are captured: a bootstrapped module captures requests
  from addresses it denies. Keep the module out of production configurations and `dataPath` outside the document root.

## Worker runtimes

A long-lived worker does not refill the PHP superglobals or `headers_list()` for each request. When the request
component exposes a bound PSR-7 server request through `getPsr7Request()`, as `yii2-extensions/psr-bridge` does under
RoadRunner and FrankenPHP worker mode, the Request panel reads that request instead. The bridge is not a dependency of
the debugger.

- Get, Post, Cookies, Files and the Server tab show the query, parsed-body, cookie, uploaded-file and server parameters
  of the bound request. Post stays empty when the parsed body is not an array. Files keeps the `$_FILES` layout without
  `tmp_name` and `full_path`; no upload stream is opened.
- Response headers come from the Yii response. Cookies, which the bridge sends as `Set-Cookie` headers, and headers PHP
  adds itself, such as `X-Powered-By`, are not listed.
- Session and Flashes show the session data of the current request. The bridge closes the session before the capture is
  written, so the flash messages are read from the data the closed session keeps.
- The capture policy applies to these values as it does to the superglobals. Under RoadRunner, the server parameters
  also contain the environment variables of the worker process.

Apache, PHP-FPM, FrankenPHP classic mode and the built-in server keep reading the superglobals and `headers_list()`.

## Console commands

With the module registered and bootstrapped in the console configuration, as in the
[console recipe](examples.md#capture-console-commands), each command writes a capture to `dataPath`. The module adds no
URL rules, toolbar or routes to a console application.

`skipCommands` lists the routes that are not captured, matched with `*` wildcards against the route without its
surrounding slashes, as Yii dispatches it; a command without a route matches as the application default route. It
defaults to `Module::DEFAULT_SKIP_COMMANDS`: `help`, `serve`, `queue/listen` and `queue/run`, with the actions of `help`
and `serve`. The module's own routes are always skipped. A skipped command starts no collector and records no database
row counts, so a long-running worker keeps no debugger data. A configured list replaces the default, so extend it:

```php
$config['modules']['debug']['skipCommands'] = [...\yii\debug\Module::DEFAULT_SKIP_COMMANDS, 'cron/*'];
```

- The command line is rebuilt from the parsed route, arguments and options; `--name value` is written as `--name=value`.
  An option value is redacted when the capture policy denies the option name, as typed or in its camelCase form, or the
  option an alias stands for. A positional argument is redacted when the policy denies the name of the action parameter
  that receives it. Aliases and parameter names come from the action the route names, also when its controller rejects
  the command before the action runs or the command asks for `--help`. A secret passed to a parameter with an ordinary
  name stays visible; add that name to `sensitiveKeys`. `key=value` fragments in the remaining values are redacted as in
  other diagnostic text.
- The process environment, `$_SERVER` and the command output are not captured. An uncaught exception is stored with its
  class, message, origin and stack frames, without the stack-trace text PHP renders, because that text repeats the
  arguments of every call. `key=value` fragments in the message of every exception in its chain are redacted with the
  capture policy, including the configured `sensitiveKeys`. Logs shows the exception the error handler logs in the same
  form.
- The exit code is the action's return value, or `1` when an uncaught exception ends the command. A command that stops
  the process itself, through `exit()` or `Yii::$app->end()`, is recorded with the status the response holds, which is
  `0` unless the command set it.
- The IP column holds the operating-system user running the command; it stays empty without the `posix` extension.
- A captured command keeps its log messages and collector data in memory until it exits. Skip long-running workers.
- An application object that runs several commands drops the buffered messages of the previous command before each one.
  A skipped command disables the debug log target and database recording for itself only: the next captured command
  enables them again, unless the application disabled the log target itself.

The console and Web processes share the capture directory. The default `dirMode` (`0700`) and `fileMode` (`0600`) leave
the directory and its files to the user who creates them, so run commands as the Web server user, or make both users
members of the group owning the directory and set `dirMode` to `0770` and `fileMode` to `0660` in both configurations.
Captures share `historySize`, so frequent commands can push Web requests out of History; skip them.

## Custom collectors and panels

A collector implements `PHPForge\Debug\CollectorInterface` — the single contract shared by the built-in collectors, the
provider packages, and application-owned code — and returns the payload to persist from `capture()`:

```php
$config['modules']['debug']['collectors'][] = new Acme\Debug\CacheCollector();
$config['modules']['debug']['panels'][] = new Acme\Debug\CachePanel();
```

Collectors declare their own ID. Registering one under a string key requires that key to match
`CollectorInterface::id()`; a list entry needs no key at all. Built-in collectors extend
`yii\debug\collectors\Collector`, which builds a typed `PHPForge\Debug\Storage\PanelSnapshot` in `snapshot()` and lets
the base class encode it once.

An instance or a class string registers with the provider defaults. Use the array form to rename a panel, re-icon it,
place it among the other extensions, or leave it out:

```php
use PHPForge\Inertia\Debug\InertiaPanel;
use PHPForge\Vite\Debug\VitePanel;

$config['modules']['debug']['panels'] = [
    'vite' => ['class' => VitePanel::class, 'title' => 'Vite assets', 'icon' => 'asset', 'position' => 1],
    'inertia' => ['class' => InertiaPanel::class, 'enabled' => false],
    'cache' => Acme\Debug\CachePanel::class,
];
```

- `class` is required unless the entry is a class string or an instance; `title`, `icon`, `enabled`, and `position` are
  the only other accepted keys, and any other key is rejected by name.
- `enabled` set to `false` removes the entry before its class is resolved, so an uninstalled optional package is not an
  error. `collectors` entries accept the same flag.
- `position` orders an entry among the extensions, ascending; the entries without one follow, ordered by title. It is
  rejected on a built-in panel, and `title` and `icon` are rejected on any panel that is not provider-owned.
- The array key is the stable ID and must equal the provider's `id()`; a mismatch is rejected.

## Provider packages

Provider packages register exactly like the `cache` example above: a collector and a panel under the same stable ID. The
module names no provider and detects none; nothing is registered until the application declares it. When the package
emits its results through a PSR-14 dispatcher, `dispatchers` hands the collector to the application component that emits
them, `collectorId => componentId`.

Inside the `YII_ENV_DEV` guard of the development configuration:

```php
use PHPForge\Debug\Capture\CapturePolicy;
use PHPForge\Inertia\Debug\{InertiaCollector, InertiaPanel};
use PHPForge\Vite\Debug\{ViteCollector, VitePanel};

$config['modules']['debug'] = [
    'class' => \yii\debug\Module::class,
    'collectors' => [
        'inertia' => static fn(CapturePolicy $policy): InertiaCollector
            => new InertiaCollector($policy->redact(...), $policy->redactUrl(...)),
        'vite' => ViteCollector::class,
    ],
    'panels' => [
        'inertia' => InertiaPanel::class,
        'vite' => VitePanel::class,
    ],
    // collector ID => application component that emits the events
    'dispatchers' => ['inertia' => 'inertia', 'vite' => 'vite'],
];
```

- A `Closure` collector entry receives the module `CapturePolicy`, so the Inertia collector redacts page props and URLs
  with the rules the Request panel applies (`sensitiveKeys`, `sensitiveKeyPrefixes`, `sensitiveKeyPatterns`). A bare
  `InertiaCollector::class` entry records the values unchanged.
- The component takes the collector on a public `eventDispatcher` property (`yii\inertia\Manager`) or on a constructor
  parameter named `eventDispatcher` (`PHPForge\Vite\Vite`). A definition is amended without instantiating the component;
  a component instantiated before the request only accepts the property form.
- A dispatcher the component already configures is kept. If the application owns a real PSR-14 dispatcher, register the
  collector as a listener on it and leave the component out of `dispatchers`.
- The collector set on an instantiated component is removed again once the capture is written, unless the component took
  another dispatcher meanwhile. A component instance shared by several applications therefore follows the debugger of
  the current one instead of keeping an earlier collector.
- Use the component ID the application already has; the Vite component is often named after the entry point (for example
  `'vite' => 'inertiaVue'`).
- A `dispatchers` key naming no configured collector, an unknown component, a component that takes no dispatcher, or a
  closure definition is rejected with `InvalidConfigException`.
- Disable a provider with `'enabled' => false` on its `collectors` and `panels` entries; `dispatchers` skips a disabled
  collector. Removing the provider package while the configuration still lists its class fails with an
  `InvalidConfigException` naming the class: disable or drop the entries.

Both providers are listed under **Extensions**, like every panel registered under an ID the module does not ship.

Vite's **Production** label means it is inspecting built assets in a development application, not that the debugger can
run in production.

## Database

The debugger captures queries from the application's existing Yii2 database connections. Keep `enableProfiling` enabled
on those connections; Yii2 enables it by default.

Use the Database panel to filter queries, inspect duplicate and potential N+1 calls, and open EXPLAIN where supported.
Query timings also appear in Profiling. Keep the application's existing driver and connection settings.

## IDE links

Source traces use `ide://` links by default. To use another editor, set its URL template in the existing module
configuration:

```php
$config['modules']['debug']['traceLine'] = '<a href="phpstorm://open?file={file}&line={line}">{text}</a>';
```

For containers or remote environments, map captured paths to your local project:

```php
$config['modules']['debug']['tracePathMappings'] = [
    '/var/www/html' => '/home/developer/projects/app',
];
```

## Module services

The module delegates its work to services under `yii\debug\service` and resolves each one through its own service
locator under the service class name. Replace a service by registering a definition under that name in the module
`components` configuration; the module passes itself as the `module` constructor argument, so a subclass keeps the
default constructor:

```php
use yii\debug\service\AccessGuard;

final class TeamAccessGuard extends AccessGuard
{
    public function allows(string $ip, \yii\base\Action|null $action = null): bool
    {
        return parent::allows($ip, $action) && \Yii::$app->user->can('debugger');
    }
}

$config['modules']['debug']['components'][AccessGuard::class] = TeamAccessGuard::class;
```

A definition may be a class name, a configuration array with `class`, a callable receiving `Module $module`, or an
instance. Register it before the module resolves the service: `CapturePolicyFactory`, `CollectorRegistrar`,
`PanelRegistrar`, and `StandaloneActionResolver` run during module initialization and `LogTargetFactory` during the
application bootstrap, so they must come from the configuration; `AccessGuard`, `DispatcherAttacher`, and
`ToolbarPresenter` are resolved on the first request and may also be registered through `$module->set()` before it.

| Service                    | Responsibility                                                                          |
| -------------------------- | --------------------------------------------------------------------------------------- |
| `AccessGuard`              | Decides whether a request may reach the debugger from the IP, host, and callback rules. |
| `CapturePolicyFactory`     | Builds the redaction and body-size policy applied to every capture.                     |
| `CollectorRegistrar`       | Resolves the configured collectors into the coordinator driving the capture.            |
| `DispatcherAttacher`       | Hands each collector named in `dispatchers` to the application component it observes.   |
| `LogTargetFactory`         | Resolves the configured log target during the bootstrap.                                |
| `PanelRegistrar`           | Resolves the configured panels and their display order.                                 |
| `StandaloneActionResolver` | Merges the debugger action map and resolves routes against it.                          |
| `ToolbarPresenter`         | Renders the toolbar and writes the debug response headers.                              |

## Standalone Router

Routing details appear in Request by default. To show a separate Router panel for an existing integration, opt in within
the development-only module configuration:

```php
$config['modules']['debug']['panels']['router'] = \yii\debug\panels\RouterPanel::class;
```

---

[Back to documentation](../README.md#documentation)
