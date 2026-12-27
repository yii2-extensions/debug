# Upgrade Guide

## 0.4.0

- Update this package together with `php-forge/debug-core` `^0.3`, and republish the debugger assets.
- The side menu no longer lists Configuration and Runtime. Open them from the `CONFIG` chip and the runtime chip of the
  page header; a custom panel leaves the menu by overriding `Panel::isInSidebar()`.
- The Yii chip of the toolbar opens History instead of Configuration.
- An application whose Content Security Policy restricts images must allow `data:` in `img-src` on the debugger routes
  to see the logo of the runtime.

## 0.3.0

- With a custom `dataPath` and the default `mailPath`, captured mail is stored in the `mail` directory of `dataPath`
  instead of `@runtime/debug/mail`. Mail captured earlier by such a configuration stays in the old directory, where it
  can no longer be downloaded; move the files its retained captures reference to the new directory, or let those
  captures rotate out.
- Requests to the built-in debugger pages that only read captures must use `GET` or `HEAD`; other methods answer `405`.

## 0.2.0

- Upgrade PHP to 8.3 or later and migrate the application to Yii 22.0; Yii 2.0.x is not supported.
- Update this package together with `php-forge/debug` and `php-forge/debug-core`.
- Remove the old serialized captures from the debugger `dataPath`; the JSON store cannot read them. Keep unrelated
  runtime data.
- Adapt custom collectors and panels to `PHPForge\Debug\CollectorInterface` and `PHPForge\Debug\Panel`, and register
  Vite or Inertia providers explicitly; the module no longer detects them.
- Replace the removed Timeline panel with Profiling, `Module::VERSION` with `Module::getVersion()` and `QueryRow`
  properties with its getters. Remove references to `DebugSearch::$criticalCodes` and the `DbAsset`, `PhpInfoAsset`,
  `TimelineAsset` and `UserswitchAsset` classes.
- Use `data-yii-debug-toggle` instead of `data-toggle` in custom markup, and republish the debugger assets.

See the [migration guide](docs/migration.md) for details.
