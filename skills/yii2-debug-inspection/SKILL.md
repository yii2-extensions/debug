---
name: yii2-debug-inspection
description: Configure and inspect yii2-extensions/debug in a Yii 22 application, including development-only access, captured requests, redaction and optional Vite or Inertia providers. Use for this debugger rather than the legacy yiisoft/yii2-debug package.
license: BSD-3-Clause
metadata:
  guide: https://yii2-framework.github.io/docs/extensions/debug/
---

# Inspect a Yii 22 application with Debug

Match the application's installed `yii2-extensions/debug` revision. Versions 0.2 and later need PHP 8.3 and Yii 22; do
not add Yii 2.0 compatibility by changing its Composer constraint. Installing this skill does not install PHP
dependencies or enable the module.

## Consult the relevant source

In a root package checkout, use `composer show --self --format=json` for metadata. For installed dependencies, resolve
the real path and read the configured vendor directory's `composer/installed.php` (`versions[<package>]`):
`install_path`, `pretty_version` and Composer's selected `reference`. Do not blindly prefer `source.reference` over
`dist.reference`. For any live package checkout, including a symlinked path install, inspect its current `HEAD` and
files even when clean; report metadata mismatches and let the actual files govern. Uncommitted changes have no matching
SHA. Otherwise use the selected reference or a verified matching tag only after establishing its source provenance.
Compare `composer.lock`; it may differ from the inspected installation. Identify a lock-only state when no package files
are installed, and resolve dependencies separately. Use hosted pages, catalogs or snapshots only when their source
revision matches.

Prefer matching supplied Markdown and package `docs/`. Otherwise consult these published pages after checking their
revision:

- Setup and assets: <https://yii2-framework.github.io/docs/extensions/debug/installation/index.md>.
- Policies, providers and services: <https://yii2-framework.github.io/docs/extensions/debug/configuration/index.md>.
- Application recipes: <https://yii2-framework.github.io/docs/extensions/debug/examples/index.md>.
- Existing integrations: <https://yii2-framework.github.io/docs/extensions/debug/migration/index.md>.

If a page does not match, use `docs/` at the resolved reference in <https://github.com/yii2-extensions/debug>. If
unavailable or offline, inspect local source/PHPDoc and the changelog, and report the gap. For an exact API, inspect the
relevant type and its PHPDoc in the resolved package files. Read <https://yii2-framework.github.io/docs/llms.txt> only
when the needed page is unknown.

## Configure the existing application

Inspect the entry script, Composer requirement/lock, configuration merges and any existing debugger first. Define the
development environment before loading Yii and put both bootstrap and module registration inside `YII_ENV_DEV`. Keep
production configuration valid when development dependencies are absent. Preserve the application's own components,
routes and access rules.

Retain a narrow trusted IP allowlist. A `checkAccessCallback` adds a condition after the IP check and grants access only
with `true`; it cannot bypass an IP denial. In containers, determine the IP Yii sees before changing the list. Captures
stay outside the public Web root and need writable runtime storage.

Console commands are captured only when the console configuration also registers and bootstraps the module inside its
own development guard. Point its `dataPath` at the directory the Web debugger reads, and check that the Web server user
can read captures the console user writes. Extend `Module::DEFAULT_SKIP_COMMANDS` instead of replacing it, and skip
long-running workers.

Debug Core already ships compiled assets; consumers need neither Foxy nor Node.js to publish them through Yii. Frontend
development and its Vite/Vitest/Stryker checks belong to `php-forge/debug-core`. Preserve that toolchain when working on
Core sources rather than replacing it with a native asset installer.

## Register and inspect what is needed

Use the current provider guide before adding Vite or Inertia. The module names no provider: explicitly declare its
collector and panel under the matching ID, then connect an existing component via `dispatchers`. Preserve a component's
preconfigured dispatcher. For Inertia, construct the collector with the module capture policy so props and URLs receive
redaction. Registration alone does not configure the application component or its build.

Extend default sensitive keys instead of replacing them. Request redaction does not make text log messages, SQL values,
mail content, dumps or profiling labels safe to share. Review a capture before attaching it to a report; avoid logging
secrets to test redaction.

Make an HTML application request that renders `endBody()`, open its toolbar chips and History, and confirm a known
non-sensitive log entry. JSON responses have no injected HTML toolbar. Inspect debug response headers and History for
those requests. Verify denied access as well as allowed access. Confirm provider events using a request that actually
invokes the provider component.

## Intended behavior

Do not "fix" these; they are contracts of the installed package:

- No toolbar is injected into AJAX requests, debugger routes or pages without a rendered `endBody()`, except Yii error
  pages: for an allowed non-AJAX request the toolbar is injected into the error handler output. Captured application
  requests from an allowed address, including AJAX and JSON, still carry `X-Debug-Tag`, `X-Debug-Duration` and
  `X-Debug-Link` headers.
- `allowedIPs` accepts exact, wildcard and CIDR entries. A wildcard compares only the text before its first `*`, so
  `192.168.*.10` also allows `192.168.1.20`; use exact addresses or CIDR ranges for narrow rules. `allowedHosts` entries
  are resolved to an IP per request. An address outside both is denied before `checkAccessCallback` runs, and any
  callback result other than `true` denies.
- Debugger pages send `noindex` and `SAMEORIGIN` headers. Captures beyond `historySize` (50 by default) are pruned.
- Captured mail lives in the `mail` directory of `dataPath` unless the mail collector configures `mailPath`; a mail
  download serves only a regular file a retained capture references.
- Request redacts the configured CSRF parameter and header, the identity auth-key session key and sensitive query values
  in every copy of the request URL. An exception the error handler logs appears in Logs with redacted messages and
  without stack-trace text; other text log messages are stored as written.
- The Events collector captures neither context (`captureContext`) nor source traces (`traceLimit`) unless enabled.
- With a request component that exposes a bound PSR-7 request through `getPsr7Request()` (`yii2-extensions/psr-bridge`
  under RoadRunner or FrankenPHP worker mode), Request reads its variables from that request and its response headers
  from the Yii response; it lists neither cookies the bridge sends nor headers PHP adds. Classic SAPIs read the
  superglobals and `headers_list()`.
- Runtime opens from the runtime chip of the page header or of the toolbar, never from the side menu, and only captures
  of Web requests have it. It names the server API or server software, or the server that the `runtime` component of a
  PSR bridge integration describes, and shows handled requests only from that component or, under PHP-FPM, for the
  current process. It lists environment variables only when `runtimeEnvironment` names them, and a failing
  `runtimeFacts` provider appears as a warning in the panel.
- A console run is stored under the `CONSOLE` method and marked in the Console column of History, whose filter separates
  console runs from Web requests; its Method cell stays empty, its exit code is the status and the user running it is in
  the IP column. The Console panel follows the Request layout. The command line is rebuilt from the parsed route,
  arguments and options, redacted by option and parameter name; a positional secret received by a parameter with an
  ordinary name stays visible. The environment, the command output and the stack-trace text of an uncaught exception are
  never stored. `exit()` and `Yii::$app->end()` inside a command are recorded with the response status, and `help`,
  `serve`, `queue/listen`, `queue/run` and the debugger's own routes are not captured by default.

For upgrades from 0.1, use the migration guide: Yii 22 is required, old captures are incompatible, Timeline is part of
Profiling, provider registrations changed and controller-coupled actions use the current module APIs. Remove only
obsolete debugger data with authorization; do not clear unrelated runtime files.

Report the package/framework revisions, configuration and request checks performed, asset/storage failures, and any
checks still needing a browser or native skill activation. Never claim those checks from a static configuration
inspection alone.
