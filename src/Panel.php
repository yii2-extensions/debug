<?php

declare(strict_types=1);

namespace yii\debug;

use PHPForge\Debug\Helper\{Coerce, Trace};
use PHPForge\Debug\Panel\PanelRenderContext;
use PHPForge\Debug\Storage\{ExceptionSnapshot, HydrationException, PanelSnapshot};
use yii\base\{Component, ViewContextInterface};
use yii\debug\exception\Message;
use yii\debug\routing\DebugUrlGenerator;

use function array_key_first;
use function count;
use function is_callable;
use function is_string;

/**
 * Base class for debug toolbar panels.
 *
 * Defines the contract every panel implements: how request data is captured, hydrated, and surfaced on the toolbar and
 * detail views. The container {@see Module} wires {@see $id}, {@see $module}, and {@see $tag} automatically on
 * registration.
 */
class Panel extends Component implements ViewContextInterface
{
    /**
     * @var array<string, array<string, mixed>|class-string> Standalone actions merged into the debug module's
     * {@see \yii\base\Module::$actionMap}, keyed by action ID. Class-string entries are instantiated with no
     * constructor arguments and receive typed dependencies, including the owning panel, through `run()` parameter
     * injection.
     */
    public array $actions = [];
    /**
     * Panel unique identifier, assigned by the container module on registration.
     */
    public string $id = '';
    /**
     * Debug module owning this panel.
     */
    public Module|null $module = null;
    /**
     * Tag of the request whose data this panel currently exposes.
     */
    public string $tag = '';

    /**
     * Exception captured when the panel failed to produce or hydrate its snapshot.
     */
    protected ExceptionSnapshot|null $error = null;

    /**
     * Portable render state prepared by the active debugger action.
     */
    private PanelRenderContext|null $renderContext = null;

    /**
     * Captures the panel payload for the current request.
     *
     * Invoked by {@see LogTarget::export()} at request end; the DTO is encoded into the request's versioned JSON
     * snapshot and rehydrated through {@see hydrate()} on read-back.
     *
     * @return PanelSnapshot|null Typed payload to persist; `null` when the panel records nothing.
     */
    public function capture(): PanelSnapshot|null
    {
        return null;
    }

    /**
     * Returns the detail view markup rendered when the user opens the panel.
     *
     * @return string Detail view markup; `''` when the panel does not expose a detail view.
     */
    public function getDetail(): string
    {
        return '';
    }

    /**
     * Returns the exception captured while collecting the panel payload, if any.
     *
     * @return ExceptionSnapshot|null Captured failure, or `null` when the panel ran cleanly.
     */
    public function getError(): ExceptionSnapshot|null
    {
        return $this->error;
    }

    /**
     * Returns the panel display name shown on the toolbar and the detail navigation.
     *
     * @return string Display name; `''` for the base class.
     */
    public function getName(): string
    {
        return '';
    }

    /**
     * Returns the framework-neutral render context for the active debugger request, when one has been prepared.
     *
     * @return PanelRenderContext|null Prepared render context, or `null` outside a debugger request.
     */
    public function getRenderContext(): PanelRenderContext|null
    {
        return $this->renderContext;
    }

    /**
     * Returns the toolbar envelope wrapping the panel's icon, items, and URL.
     *
     * Renders the error envelope when {@see getError()} is non-`null`; otherwise wraps the structured items from
     * {@see getToolbarItems()}. Panels that yield no items are skipped. A panel whose only item links elsewhere points
     * the envelope `url` at that item, so the chip label and its badge open the same capture.
     *
     * @return array<string, mixed> Toolbar envelope; `[]` to skip the panel.
     */
    public function getToolbarData(): array
    {
        $error = $this->getError();

        if ($error !== null) {
            return [
                'title' => $this->getName(),
                'url' => $this->getUrl(),
                'items' => [
                    [
                        'label' => $this->getName(),
                        'status' => 'danger',
                        'title' => $error->getMessage(),
                        'value' => 'error',
                    ],
                ],
            ];
        }

        $items = $this->getToolbarItems();

        if ($items === []) {
            return [];
        }

        $envelope = [
            'title' => $this->getName(),
            'url' => self::envelopeUrl($items) ?? $this->getUrl(),
        ];

        $icon = $this->getToolbarIcon();

        if ($icon !== null && $icon !== '') {
            $envelope['icon'] = $icon;
        }

        $envelope['items'] = $items;

        return $envelope;
    }

    /**
     * Returns the icon key used on the panel's toolbar chip, or `null` to render no icon.
     *
     * The key is matched against the SVG library shipped by `php-forge/debug-core` and rendered as a CSS-mask glyph
     * that takes its color from the surrounding chip text.
     *
     * @return string|null Icon key, or `null` to render no icon.
     */
    public function getToolbarIcon(): string|null
    {
        return null;
    }

    /**
     * Builds a trace line for the toolbar through the shared {@see Trace} renderer, applying
     * {@see Module::$tracePathMappings} and the configured {@see Module::$traceLine} template (or callable).
     *
     * A missing module, `null`, `false`, and any value outside the documented contract render escaped plain text; a
     * `string` always becomes the placeholder template, never a function name; any other callable keeps receiving the
     * frame and the panel, so the documented `($options, $panel)` contract survives the delegation.
     *
     * The renderer escapes every substituted value, and falls back to an escaped dump when `file` or `line` is missing
     * internal PHP functions such as {@see call_user_func()} may produce frames without those keys, see
     * {@link https://www.php.net/manual/en/function.debug-backtrace.php#59713}.
     *
     * @param array<string, mixed> $options Trace frame; consumes `file`, `line`, and optional `text`.
     *
     * @return string Trace line ready for inclusion on the toolbar.
     */
    public function getTraceLine(array $options): string
    {
        $module = $this->module;

        $traceLine = $module?->traceLine;

        $trace = Trace::create()->withPathMappings($module === null ? [] : $module->tracePathMappings);

        if (is_string($traceLine)) {
            return $trace->withTemplate($traceLine)->render($options);
        }

        if (is_callable($traceLine)) {
            return $trace
                ->withTemplate(fn($frame): mixed => $traceLine($frame, $this))
                ->render($options);
        }

        return $trace->withTemplate(false)->render($options);
    }

    /**
     * Returns the URL pointing to this panel's detail view for the current request tag.
     *
     * @param array<string, mixed>|null $additionalParams Extra query parameters merged into the route.
     *
     * @return string Absolute URL to the panel detail view.
     */
    public function getUrl(array|null $additionalParams = null): string
    {
        $params = $additionalParams ?? [];

        $tag = Coerce::stringOrNull($params['tag'] ?? null) ?? $this->tag;
        $panel = Coerce::stringOrNull($params['panel'] ?? null) ?? $this->id;

        if ($this->renderContext !== null && $tag === $this->tag && $panel === $this->id) {
            return $this->renderContext->panelUrl(queryParams: $params);
        }

        return (new DebugUrlGenerator($this->module?->getUniqueId() ?? 'debug'))->panel(
            $tag,
            $panel,
            $params,
        );
    }

    /**
     * Returns the directory under which the panel's relative views resolve.
     *
     * @return string Directory the panel views resolve against.
     */
    public function getViewPath(): string
    {
        return __DIR__ . '/views/default';
    }

    /**
     * Returns whether the panel captured content for the loaded request.
     *
     * The sidebar nav skips panels that report `false` for the active capture, so integration panels can activate
     * per request — the way the AJAX flag only surfaces on XHR captures. Returns `true` by default, keeping every
     * core panel listed on every capture.
     *
     * @return bool `true` when the panel has content for the loaded capture; `false` otherwise.
     */
    public function hasContent(): bool
    {
        return true;
    }

    /**
     * Returns `true` when {@see setError()} captured an exception during panel capture or hydration.
     *
     * @return bool `true` when a failure was captured; `false` otherwise.
     */
    public function hasError(): bool
    {
        return $this->error !== null;
    }

    /**
     * Hydrates the panel from the JSON payload previously produced by {@see capture()}.
     *
     * Invoked by {@see LogTarget::loadTagToPanels()} when the user opens a captured request.
     *
     * @param array<string, mixed> $payload Captured panel payload.
     *
     * @throws HydrationException when the payload is invalid or cannot be applied to the panel.
     */
    public function hydrate(array $payload): void
    {
        throw HydrationException::at(
            "$.panels.{$this->id}",
            Message::PANEL_PAYLOAD_EXPECTED->getMessage(),
        );
    }

    /**
     * Indicates whether this panel is enabled and should be registered by the module.
     *
     * @return bool `true` when the module should register the panel; `false` otherwise.
     */
    public function isEnabled(): bool
    {
        return true;
    }

    /**
     * Returns whether the side menu lists the panel.
     *
     * A panel that another part of the page opens, such as a header chip, returns `false`. Unlike {@see isVisible()},
     * this keeps its toolbar chip.
     *
     * @return bool `true` when a visible panel has an entry in the side menu; `false` otherwise.
     */
    public function isInSidebar(): bool
    {
        return true;
    }

    /**
     * Returns whether the panel should appear in the toolbar and sidebar navigation.
     *
     * Visibility is independent from {@see hasContent()} and does not disable capture, hydration, or direct detail
     * URLs. This lets compatibility panels keep collecting data without competing with a panel that presents the same
     * diagnostics.
     *
     * @return bool `true` when the panel appears in the toolbar and sidebar; `false` otherwise.
     */
    public function isVisible(): bool
    {
        return true;
    }

    /**
     * Completes module-dependent wiring after the container module binds {@see $id} and {@see $module}.
     *
     * Invoked once by {@see Module} for every registered panel, whether configured as a class name, a configuration
     * array, or an already-instantiated {@see Panel}. Override this hook for setup that requires the owning module;
     * for a prebuilt instance, {@see \yii\base\BaseObject::init()} executes before the module reference is bound.
     */
    public function moduleBound(): void {}

    /**
     * Records an exception thrown during capture or hydration so {@see LogTarget} can surface it in the UI.
     *
     * @param ExceptionSnapshot $error Failure captured for this panel.
     */
    public function setError(ExceptionSnapshot $error): void
    {
        $this->error = $error;
    }

    /**
     * Installs the framework-neutral render context prepared for this panel by the debugger action.
     *
     * @param PanelRenderContext|null $renderContext Render context, or `null` to clear it.
     */
    public function setRenderContext(PanelRenderContext|null $renderContext): void
    {
        $this->renderContext = $renderContext;
    }

    /**
     * Returns the structured items rendered on the debug toolbar for this panel.
     *
     * Subclasses override this instead of {@see getToolbarData()}, which handles the error envelope and the
     * title/url/items wrapping.
     *
     * Return value semantics:
     * - a non-empty list of item descriptors: rendered as structured metrics on the toolbar,
     * - `[]` (the default): the panel renders no toolbar chip.
     *
     * @return array<int, array<string, mixed>> Structured items; `[]` to skip the panel.
     */
    protected function getToolbarItems(): array
    {
        return [];
    }

    /**
     * Returns the target of a chip whose only item links elsewhere, so its label and badge open the same capture.
     *
     * The toolbar renders the label and a linked badge as two separate links; a single item pointing at another
     * capture (Mail's cross-request count) would otherwise leave the label on the current one. Items that sit beside
     * other metrics (Logs' severity filters) keep the panel target.
     *
     * @param array<int, array<string, mixed>> $items Toolbar items produced by {@see getToolbarItems()}.
     *
     * @return string|null URL of the only item, or `null` when there are several items or the only one has no URL.
     */
    private static function envelopeUrl(array $items): string|null
    {
        if (count($items) !== 1) {
            return null;
        }

        $url = $items[array_key_first($items)]['url'] ?? null;

        return is_string($url) && $url !== '' ? $url : null;
    }
}
