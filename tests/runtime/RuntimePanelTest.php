<?php

declare(strict_types=1);

namespace yii\debug\tests\runtime;

use PHPForge\Debug\Panel\Runtime\RuntimeSnapshot;
use PHPForge\Debug\Storage\HydrationException;
use PHPUnit\Framework\Attributes\Group;
use yii\debug\panels\RuntimePanel;
use yii\debug\tests\support\TestCase;

/**
 * Unit tests for {@see RuntimePanel} covering the identity, the detail view, and the toolbar chip.
 */
#[Group('panel')]
#[Group('runtime')]
final class RuntimePanelTest extends TestCase
{
    public function testDetailRendersTheCapturedRuntime(): void
    {
        $panel = $this->makePanel(RuntimePanel::class);

        $this->hydratePanel($panel, RuntimeSnapshot::capture(['name' => 'Acme']));

        self::assertStringContainsString(
            '<span class="yii-debug-readout-value">Acme</span>',
            $panel->getDetail(),
            'The runtime name must be shown.',
        );
    }

    public function testDetailRendersWithoutACapture(): void
    {
        self::assertStringContainsString(
            '<span class="yii-debug-readout-value">Classic</span>',
            $this->makePanel(RuntimePanel::class)->getDetail(),
            'An unloaded panel must fall back to placeholders.',
        );
    }

    public function testIdentityMatchesTheSharedCatalog(): void
    {
        $panel = $this->makePanel(RuntimePanel::class);

        self::assertSame(
            ['Runtime', 'runtime'],
            [$panel->getName(), $panel->getToolbarIcon()],
            'Name and icon must come from the shared catalog.',
        );
    }

    public function testThrowHydrationExceptionForAnInvalidPayload(): void
    {
        $panel = $this->makePanel(RuntimePanel::class);

        $panel->id = 'runtime';

        $this->expectException(HydrationException::class);
        $this->expectExceptionMessage(
            '$.panels.runtime',
        );

        $panel->hydrate(['data' => 'invalid']);
    }

    public function testToolbarNamesAClassicRuntimeOnly(): void
    {
        $panel = $this->makePanel(RuntimePanel::class);

        self::assertSame(
            [],
            $this->invoke($panel, 'getToolbarItems'),
            'An unloaded panel must render no chip.',
        );

        $this->hydratePanel($panel, RuntimeSnapshot::capture(['name' => 'Acme', 'worker' => false]));

        self::assertSame(
            [['title' => 'Classic', 'value' => 'Acme']],
            $this->invoke($panel, 'getToolbarItems'),
            'A classic runtime must show no request count.',
        );
    }

    public function testToolbarNamesAWorkerWithItsRequests(): void
    {
        $panel = $this->makePanel(RuntimePanel::class);

        $this->hydratePanel(
            $panel,
            RuntimeSnapshot::capture(['name' => 'Acme', 'worker' => true, 'stats' => ['requests' => 42]]),
        );

        self::assertSame(
            [
                ['title' => 'Worker', 'value' => 'Acme'],
                ['label' => 'Requests', 'title' => 'Requests handled', 'value' => 42],
            ],
            $this->invoke($panel, 'getToolbarItems'),
            'The handled requests must follow the name.',
        );
    }
}
