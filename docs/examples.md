# Usage examples

These examples extend an existing Yii 22 application. They do not create application routes, database credentials or
authentication. Install the debugger as described in [installation](installation.md).

## Development configuration

Create `config/debug.php` in the application with this configuration:

```php
<?php

declare(strict_types=1);

use yii\debug\Module;

if (!YII_ENV_DEV) {
    return [];
}

return [
    'bootstrap' => ['debug'],
    'modules' => [
        'debug' => [
            'class' => Module::class,
            'allowedIPs' => ['127.0.0.1', '::1'],
            'historySize' => 50,
            'dataPath' => '@runtime/debug',
        ],
    ],
];
```

Merge it before returning the application's configuration:

```php
$config = \yii\helpers\ArrayHelper::merge($config, require __DIR__ . '/debug.php');
```

The entry script must define `YII_ENV` before loading Yii. This configuration registers the module and bootstrap only in
development, retains 50 requests and restricts access to loopback addresses. Adjust the allowlist to the actual trusted
development client. Keep the application configuration in place when merging.

## Capture console commands

Console commands are captured only when the console application also registers the module. Create
`config/debug-console.php` in the application with this configuration:

```php
<?php

declare(strict_types=1);

use yii\debug\Module;

if (!YII_ENV_DEV) {
    return [];
}

return [
    'bootstrap' => ['debug'],
    'modules' => [
        'debug' => [
            'class' => Module::class,
            'dataPath' => '@runtime/debug',
        ],
    ],
];
```

Define `YII_ENV` as `dev` in the `yii` entry script before loading Yii, then merge the file into the console
configuration:

```php
$config = \yii\helpers\ArrayHelper::merge($config, require __DIR__ . '/debug-console.php');
```

Run a command and open `debug/index` in the browser. History marks each console run with `Yes` in its Console column,
whose filter narrows the grid to console runs or to Web requests; the Method column stays empty for them. The row shows
the command line with sensitive values redacted, the exit code as its status, marked as critical when it is not `0`, and
the operating-system user running the command in the IP column. The Console panel is laid out like the Request panel: an
overview with the command line, the exit code, the name, the handler, the duration, the user, the peak memory and the
working directory, the uncaught exception with the source locations it passed through, and the arguments and options by
name. Logs, Events, Database, Mail and Profiling are captured as for a Web request. The process environment and the
command output are not stored.

`dataPath` must resolve to the directory the Web debugger reads. The basic application template shares `@runtime`
between both configurations; a layout with separate runtime directories needs the same absolute path in both. See
[console commands](configuration.md#console-commands) for the skip list, redaction and file permissions.

## Add an access condition

Inside the existing development guard, require a signed-in user as well as an allowed IP:

```php
$config['modules']['debug']['checkAccessCallback'] = static function (\yii\base\Action|null $action): bool {
    return !\Yii::$app->getUser()->getIsGuest();
};
```

This assumes a Web application with its existing `user` component. The callback receives the current action or `null`
and must return `true` to allow access. Preserve the application's own authorization rules.

## Inspect an application event

Write a development log entry from application code, request that page, then inspect Logs:

```php
\Yii::info(['operation' => 'catalog.preview', 'itemCount' => 3], 'app.catalog');
```

Logs can contain the original message and query diagnostics can contain values. Do not log credentials or personal data
just to test redaction. To extend exact-key redaction, preserve the default keys:

```php
use PHPForge\Debug\Helper\SensitiveDataRedactor;

$config['modules']['debug']['sensitiveKeys'] = [
    ...SensitiveDataRedactor::DEFAULT_KEYS,
    'tenant_signing_key',
];
```

## Inspect an existing Vite component

The Vite integration is optional. The application must install `php-forge/vite:^0.5` and already configure a Vite
component. Create `config/debug-vite.php` with this configuration, changing the `dispatchers` value if the application's
component has another ID:

```php
<?php

declare(strict_types=1);

use PHPForge\Vite\Debug\{ViteCollector, VitePanel};

if (!YII_ENV_DEV) {
    return [];
}

return [
    'modules' => [
        'debug' => [
            'collectors' => ['vite' => ViteCollector::class],
            'panels' => ['vite' => VitePanel::class],
            'dispatchers' => ['vite' => 'vite'],
        ],
    ],
];
```

Merge it after the basic debug configuration:

```php
$config = \yii\helpers\ArrayHelper::merge($config, require __DIR__ . '/debug-vite.php');
```

Request an application page that uses that component. The Vite collector observes its events and the Vite panel appears
under Extensions. Registration alone does not build frontend assets or configure a Vite development server. A
preconfigured dispatcher is preserved; register the collector as its listener when the application owns that dispatcher.
For Inertia and policy-aware redaction, use the [provider configuration](configuration.md#provider-packages).

## Show runtime facts

Create `debug/PoolFacts.php` in the application. The class needs no debugger dependency, so it can also live in a
package that integrates a server:

```php
<?php

declare(strict_types=1);

namespace app\debug;

final class PoolFacts
{
    public string $region = 'local';

    /**
     * @return array<string, mixed>
     */
    public function __invoke(): array
    {
        return [
            'name' => 'Acme Server',
            'version' => '1.2.0',
            'worker' => true,
            'sections' => [
                'Limits' => ['Region' => $this->region, 'Maximum requests' => 1000],
            ],
            'tables' => [
                'Worker pool' => [
                    'columns' => ['PID', 'Status', 'Requests'],
                    'rows' => [[71, 'ready', 12], [72, 'working', 9]],
                ],
            ],
        ];
    }
}
```

Register it inside the development guard, by class name or with its properties:

```php
$config['modules']['debug']['runtimeFacts'] = [
    ['class' => \app\debug\PoolFacts::class, 'region' => 'staging'],
];
```

Open a new request in the debugger and select the runtime chip of the header. The Runtime panel shows the name, the two
sections and any problem with the returned values. The [configuration reference](configuration.md#runtime-panel)
describes the provider contract, the server integrations and the environment allowlist.

## Compare two requests

Make two application requests, open `debug/index`, select their History rows and compare them. The comparison shows
structural metrics and counts rather than exposing captured panel values. Open each capture for its individual details.
Requests with any `4xx` or `5xx` status are marked critical.

To show Router as a separate panel instead of only within Request, add this in the development guard:

```php
$config['modules']['debug']['panels']['router'] = \yii\debug\panels\RouterPanel::class;
```

[Back to documentation](../README.md#documentation)
