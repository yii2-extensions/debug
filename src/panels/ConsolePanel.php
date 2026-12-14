<?php

declare(strict_types=1);

namespace yii\debug\panels;

use Override;
use PHPForge\Debug\Storage\{HydrationException, RequestSummary};
use PHPForge\Debug\Theme\Css;
use UIAwesome\Html\Heading\H1;
use yii\debug\Panel;
use PHPForge\Debug\Panel\Console\{ConsoleMessage, ConsoleRenderer, ConsoleSnapshot};

/**
 * Renders the console run captured by {@see \yii\debug\collectors\ConsoleCollector} in the layout of the Request
 * panel.
 *
 * Only a capture of a console run carries the payload, so the navigation entry appears for console captures and stays
 * hidden for web requests. The overview reads the duration, the peak memory, the user, and the start time from the
 * summary of the capture.
 */
class ConsolePanel extends Panel implements RequestSummaryAwarePanelInterface
{
    /**
     * Captured payload hydrated by {@see hydrate()}, or `null` before hydration.
     */
    private ConsoleSnapshot|null $snapshot = null;
    /**
     * Summary of the capture being rendered, or `null` when the active action supplied none.
     */
    private RequestSummary|null $summary = null;

    /**
     * Renders the overview of the console run followed by its arguments and options.
     *
     * @return string Rendered detail view, or `''` before a capture is hydrated.
     */
    #[Override]
    public function getDetail(): string
    {
        if ($this->snapshot === null) {
            return '';
        }

        $heading = H1::tag()
            ->class(Css::SR_ONLY)
            ->content($this->getName())
            ->render();

        return $heading . ConsoleRenderer::render($this->snapshot, $this->summary, $this->getTraceLine(...));
    }

    /**
     * Returns the panel display name.
     *
     * @return string Panel display name.
     */
    #[Override]
    public function getName(): string
    {
        return ConsoleMessage::TITLE->value;
    }

    /**
     * Returns the icon key shared with the Debug Core icon set.
     *
     * @return string Toolbar icon key.
     */
    #[Override]
    public function getToolbarIcon(): string
    {
        return ConsoleMessage::ICON->value;
    }

    /**
     * Decodes the captured payload into the typed console snapshot backing this panel.
     *
     * @param array<string, mixed> $payload Captured panel payload.
     *
     * @throws HydrationException when the payload does not match the snapshot schema.
     */
    #[Override]
    public function hydrate(array $payload): void
    {
        $this->snapshot = ConsoleSnapshot::fromArray($payload, "$.panels.{$this->id}");
    }

    /**
     * Provides the summary the overview reads the duration, the peak memory, the user, and the start time from.
     *
     * @param RequestSummary $summary Summary loaded for the capture under inspection.
     */
    public function setRequestSummary(RequestSummary $summary): void
    {
        $this->summary = $summary;
    }

    /**
     * Builds the toolbar metric carrying the exit code.
     *
     * @return array<int, array<string, mixed>> One item holding the exit code, or `[]` before a capture is hydrated.
     */
    #[Override]
    protected function getToolbarItems(): array
    {
        if ($this->snapshot === null) {
            return [];
        }

        return [
            [
                'title' => ConsoleMessage::EXIT_CODE->value,
                'value' => (string) $this->snapshot->exitCode,
            ],
        ];
    }
}
