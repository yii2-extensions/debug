<?php

declare(strict_types=1);

namespace yii\debug\panels;

use Override;
use PHPForge\Debug\Panel\{PanelIcon, PanelRenderer, PanelTitle};
use PHPForge\Debug\Panel\Runtime\{RuntimeMessage, RuntimePanel as RuntimePresenter, RuntimeSnapshot};
use PHPForge\Debug\Storage\HydrationException;
use yii\debug\Panel;

/**
 * Renders the PHP runtime captured by the Runtime collector.
 *
 * Delegates the detail view to the framework-neutral {@see RuntimePresenter}; data acquisition lives in
 * {@see \yii\debug\collectors\RuntimeCollector}.
 */
class RuntimePanel extends Panel
{
    /**
     * Captured payload hydrated by {@see hydrate()}, or `null` before hydration.
     */
    private RuntimeSnapshot|null $snapshot = null;

    /**
     * Renders the detail view through the shared declarative presenter.
     *
     * @return string Rendered panel markup.
     */
    #[Override]
    public function getDetail(): string
    {
        $snapshot = $this->snapshot ?? RuntimeSnapshot::capture([]);

        return PanelRenderer::render(
            $this->getName(),
            (new RuntimePresenter())->present($snapshot->jsonSerialize()),
        );
    }

    /**
     * Returns the panel display name from the shared title enum.
     *
     * @return string Panel display name.
     */
    #[Override]
    public function getName(): string
    {
        return PanelTitle::RUNTIME->value;
    }

    /**
     * Returns the runtime of the loaded capture, which the page header names.
     *
     * @return RuntimeSnapshot|null Captured runtime, or `null` before a capture is hydrated.
     */
    public function getRuntime(): RuntimeSnapshot|null
    {
        return $this->snapshot;
    }

    /**
     * Returns the icon key from the shared panel icon enum.
     *
     * @return string Toolbar icon key.
     */
    #[Override]
    public function getToolbarIcon(): string
    {
        return PanelIcon::RUNTIME->value;
    }

    /**
     * Decodes the captured payload into the typed runtime snapshot backing this panel.
     *
     * @param array<string, mixed> $payload Captured panel payload.
     *
     * @throws HydrationException when the payload does not match the snapshot schema.
     */
    #[Override]
    public function hydrate(array $payload): void
    {
        $this->snapshot = RuntimeSnapshot::fromArray($payload, "$.panels.{$this->id}");
    }

    /**
     * Keeps the panel out of the side menu, because the runtime chip of the page header opens it.
     *
     * @return bool Always `false`.
     */
    #[Override]
    public function isInSidebar(): bool
    {
        return false;
    }

    /**
     * Builds the toolbar items: the runtime name, and the number of requests a worker handled when it reports one.
     *
     * @return array<int, array<string, mixed>> Toolbar items, or `[]` before a capture is hydrated.
     */
    #[Override]
    protected function getToolbarItems(): array
    {
        if ($this->snapshot === null) {
            return [];
        }

        $mode = $this->snapshot->isWorker() ? RuntimeMessage::MODE_WORKER : RuntimeMessage::MODE_CLASSIC;

        $items = [['title' => $mode->value, 'value' => $this->snapshot->name()]];

        $requests = $this->snapshot->requests();

        if ($requests !== null) {
            $items[] = [
                'label' => RuntimeMessage::REQUESTS->value,
                'title' => RuntimeMessage::REQUESTS_HANDLED->value,
                'value' => $requests,
            ];
        }

        return $items;
    }
}
