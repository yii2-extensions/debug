# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Conventional Commits](https://www.conventionalcommits.org/en/v1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 0.4.0 Under development

- chore: update workflow actions to version `2.0.10` and upgrade phpstan dependency to `^0.7`; add new console images.
- fix: remove redundant permissions declaration from security workflow.
- feat!: add the Runtime panel, keep the logs of failed requests, and fix request time, flashes and account data under every runtime.

## 0.3.0 December 14, 2026

- feat: capture console commands in the built-in panel; update `debug-core` and `ui-awesome` for PHP `8.6`.
- fix: redact URL copies, CSRF and auth keys, logged exceptions and queue errors; isolate mail per store; harden History filters and debugger actions.
- fix: show HTTP status badges for web requests using the `CONSOLE` method in History.
- fix: isolate worker requests by clearing buffered messages and stopping collectors even when the capture summary fails.
- refactor!: use the Console panel, Timeline unavailable card and string-key helper from `php-forge/debug-core`; share user component resolution.

## 0.2.4 December 09, 2026

- chore: update `.gitattributes` and `.gitignore` for improved file handling and exclusions.
- chore: standardize comments in configuration files and update dependency ignore rules.
- fix: restore BSD-3-Clause detection without changing license terms.
- ci: update shared workflows to `v2.0.6` and test PHP `8.6`.
- ci: use shared quality and security defaults and remove redundant local linter configuration and Composer scripts.
- fix: handle nullable `ArrayDataProvider::$allModels` and align `Controller::actions()` stub types with Yii `22.0` for PHPStan.

## 0.2.3 November 15, 2026

- docs: align `README.md` badges and Security status with the standard, add skill prompts and contracts, and add Scorecard.

## 0.2.2 October 22, 2026

- ci: update workflows to `yii2-framework/actions` `v2.0.1` pinned to its release commit.
- chore: standardize Composer scripts, linter configurations and testing guide with the template, and remove the scaffold setup.
- chore: align repository metadata, tooling configuration, and documentation with the Yii2 framework template.

## 0.2.1 October 20, 2026

- docs: move configuration examples into the guides and remove `examples/`.
- fix: update inertia dependency version and improve infection command memory handling.
- docs: install the released 0.2 line without a development stability flag.
- docs: declare the bundled skill source and synchronize trusted skills automatically through Composer.

## 0.2.0 October 16, 2026

- fix: improve capture reliability, sensitive-data handling, identity actions, persistence, and worker cleanup; prevent recursive debugger captures.
- feat: add Inertia and Vite panels, capture comparisons, Events inspection, unified Profiling and Timeline, and Database N+1 and EXPLAIN diagnostics.
- feat(ui): redesign navigation, toolbar, and panels with responsive layouts, accessible controls, and consistent filtering, sorting, and pagination.
- refactor!: move shared contracts, helpers, assets, and views to Debug Core; replace serialized storage with versioned JSON snapshots and remove superseded local APIs.
- refactor!: require Yii2 `^22.0` and ui-awesome `0.8`; adopt standalone actions and immutable factories, including `QueryRow` getters instead of public properties.
- refactor(tests): split debugger action and module tests by responsibility and centralize shared action fixtures.
- docs: focus the `README.md` on installation, essential configuration, and usage; preserve panel screenshots, clarify Yii2 `22.x` support, and remove internal implementation details and broken documentation links.
- feat: support portable declarative panels and delegate Vite and Inertia presentation to their provider packages.
- refactor(panels)!: present Mail, Configuration, Assets, Router, Queue, and User declaratively, and drop the Request `Routes` tab.
- refactor: read panel, history, sidebar, comparison, and toolbar text from the shared Debug Core enums instead of local literals.
- refactor(view): read presentation text from enums, adding `yii\debug\view\ViewMessage` for the wording that names Yii2 concepts.
- fix(ui)!: list enabled provider panels alphabetically in Extensions, including panels with no recorded activity.
- refactor(panels)!: require php-forge/debug ^0.2; sort extension chips alphabetically and flag extension panels in the toolbar.
- feat!: update panel, collector, toolbar, sidebar, and provider configuration handling; require Debug Core `^0.3`.
- feat!: register provider packages through collectors/panels and hand collectors to components with the dispatchers option; the module names no provider.
- refactor(module): resolve debugger services through the module service locator and allow replacing them via `components` configuration.
- refactor!: remove standalone `Timeline` panel/collector, dead storage compatibility branch, and orphan classes.
- refactor!: link Mail's chip label to its capture; make Mail and Queue built-ins after Database, reject their `position`, and remove `isOptional()`.
- refactor: read collector and panel entries and build the sidebar snapshot card through Debug Core, drop the History comparison DTOs that mirrored Debug Core, and build page shells through the replaceable `ShellContextFactory` service.
- refactor(view): render the comparison state badges through Debug Core `Badge`.
- refactor(tests): add `RequiresOperatingSystemFamily` attribute to `LogTargetTest` and remove Windows-specific skip logic.
- build(deps): require `php-forge/debug` `^0.4`.
- fix: show Mail routes in cross-request tooltips and make comparison tables keyboard-accessible in labelled regions.
- feat(history)!: add a filterable/sortable Status badge, mark all `4xx`/`5xx` captures critical, and remove `DebugSearch::$criticalCodes`.
- feat(log): capture the PSR-3 context of `yii\log\PsrMessage` log entries (Yii 22 `yii\log\PsrLogger`) without the `category` key, redact it through the capture policy, and show it under the message in a collapsed "Context" disclosure.
- docs: cover Yii `22.0` setup, configuration, upgrades, testing and packaged assets; add `yii2-debug-inspection` and client discovery aliases.
- docs: remove `README.md` requirements repeated by badges and trim upgrade notes to migration actions.
- fix: harden identity capture, preserve dates, guard user changes, hide disabled panels, resolve skill docs, scope mailer config, and enforce MSI thresholds.

## 0.1.1 May 18, 2026

- Fix!: Bump `yiisoft/yii2` constraint to `^2.0.56@dev || ^22.0@dev` to ensure `yii\web\ErrorHandler::EVENT_AFTER_RENDER` (introduced in `2.0.56`) is available at runtime.

## 0.1.0 May 17, 2026

- feat: initial development release.
