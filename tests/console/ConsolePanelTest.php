<?php

declare(strict_types=1);

namespace yii\debug\tests\console;

use PHPForge\Debug\Capture\CapturePolicy;
use PHPForge\Debug\Storage\{HydrationException, RequestSummary};
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use PHPForge\Debug\Panel\Console\{ConsoleRenderer, ConsoleSnapshot};
use yii\debug\panels\ConsolePanel;
use yii\debug\tests\support\TestCase;

/**
 * Unit tests for {@see ConsolePanel} covering its identity, the detail view with and without the capture summary, the
 * toolbar metric, and payload hydration.
 */
#[Group('console')]
final class ConsolePanelTest extends TestCase
{
    public function testGetDetailReadsTheReadoutsFromTheRequestSummary(): void
    {
        $snapshot = self::snapshot(0);

        $summary = RequestSummary::create('tag')
            ->withRequest('php yii probe/run alice', 'CONSOLE', 'deploy', 1700000000.0)
            ->withProfiling(0.05, 2097152);

        $panel = self::panel($snapshot);

        $panel->setRequestSummary($summary);

        self::assertSame(
            '<h1 class="yii-debug-sr-only">' . "\nConsole\n" . '</h1>'
            . ConsoleRenderer::render($snapshot, $summary, $panel->getTraceLine(...)),
            $panel->getDetail(),
            'Detail must carry the summary readouts under the panel heading.',
        );
    }

    public function testGetDetailRendersTheExceptionSourceLocationsAsTraceLines(): void
    {
        $detail = self::panel(
            self::snapshot(1, new RuntimeException('Probe failed.')),
        )->getDetail();

        self::assertStringContainsString(
            '<code>' . __FILE__ . ':',
            $detail,
            'Thrown-at location must be rendered as a trace line.',
        );
        self::assertStringContainsString(
            '<strong>RuntimeException</strong><br><span>Probe failed.</span>',
            $detail,
            'Exception must name its class and message.',
        );
    }

    public function testGetDetailRendersWithoutTheRequestSummary(): void
    {
        $snapshot = self::snapshot(0);

        $panel = self::panel($snapshot);

        self::assertSame(
            '<h1 class="yii-debug-sr-only">' . "\nConsole\n" . '</h1>'
            . ConsoleRenderer::render($snapshot, null, $panel->getTraceLine(...)),
            $panel->getDetail(),
            'Detail must render without summary readouts.',
        );
    }

    public function testGetDetailReturnsEmptyStringBeforeHydration(): void
    {
        self::assertSame(
            '',
            (new ConsolePanel(['id' => 'console']))->getDetail(),
            'Panel without a capture must render nothing.',
        );
    }

    public function testGetToolbarDataCarriesTheExitCode(): void
    {
        $this->mockWebApplication();

        $data = self::panel(
            self::snapshot(3),
        )->getToolbarData();

        self::assertSame(
            [
                'Console', 'code',
                [
                    [
                        'title' => 'Exit code',
                        'value' => '3',
                    ],
                ],
            ],
            [
                $data['title'] ?? null,
                $data['icon'] ?? null,
                $data['items'] ?? null,
            ],
            'Toolbar must name the panel and report the exit code.',
        );
    }

    public function testGetToolbarDataIsEmptyBeforeHydration(): void
    {
        self::assertSame(
            [],
            (new ConsolePanel(['id' => 'console']))->getToolbarData(),
            'Panel without a capture must add no toolbar chip.',
        );
    }

    public function testIdentityNamesTheConsolePanel(): void
    {
        $panel = new ConsolePanel(['id' => 'console']);

        self::assertSame(
            [
                'Console',
                'code',
            ],
            [
                $panel->getName(),
                $panel->getToolbarIcon(),
            ],
            'Panel must be named Console and use the code icon.',
        );
    }

    public function testThrowHydrationExceptionForMalformedPayload(): void
    {
        $this->expectException(HydrationException::class);
        $this->expectExceptionMessage(
            '$.panels.console',
        );

        (new ConsolePanel(['id' => 'console']))->hydrate(['command' => 'probe/run']);
    }

    private static function panel(ConsoleSnapshot $snapshot): ConsolePanel
    {
        $panel = new ConsolePanel(['id' => 'console']);

        $panel->hydrate($snapshot->jsonSerialize());

        return $panel;
    }

    private static function snapshot(int $exitCode, RuntimeException|null $exception = null): ConsoleSnapshot
    {
        return ConsoleSnapshot::fromArray(
            ConsoleSnapshot::capture(
                'probe/run',
                'php yii probe/run alice',
                'app\commands\ProbeController::actionRun()',
                ['name' => 'alice'],
                [],
                $exitCode,
                $exception,
                '/srv/app',
                new CapturePolicy(),
            )->jsonSerialize(),
        );
    }
}
