<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Integration;

use KaririCode\AsyncPrimitives\Monitor\InMemoryMetricsCollector;
use KaririCode\EventLoop\Contract\EventLoop;
use KaririCode\EventLoop\Integration\LoopMetricsBridge;
use KaririCode\EventLoop\LoopDriver;
use PHPUnit\Framework\TestCase;

final class LoopMetricsBridgeTest extends TestCase
{
    private InMemoryMetricsCollector $metrics;
    private LoopMetricsBridge $loop;

    protected function setUp(): void
    {
        $this->metrics = new InMemoryMetricsCollector();
        $this->loop = new LoopMetricsBridge(new LoopDriver(), $this->metrics);
    }

    public function testIsSubstitutableForTheLoopContract(): void
    {
        self::assertInstanceOf(EventLoop::class, $this->loop);
    }

    public function testOneShotTimerLeavesTheGaugeWhenItFires(): void
    {
        $fired = false;
        $this->loop->delay(0.001, static function () use (&$fired): void {
            $fired = true;
        });
        self::assertSame(1, $this->loop->activeTimers);

        $this->loop->run();

        self::assertTrue($fired);
        self::assertSame(0, $this->loop->activeTimers);
        self::assertEquals(0, $this->metrics->snapshot()->gauges['eventloop.timer.active'] ?? null);
        self::assertSame(1, $this->metrics->snapshot()->counters['eventloop.run.started'] ?? null);
    }

    public function testCancelledTimersLeaveTheGauge(): void
    {
        $periodic = $this->loop->repeat(10.0, static function (): void {});
        $oneShot = $this->loop->delay(10.0, static function (): void {});
        $alias = $this->loop->addPeriodicTimer(10.0, static function (): void {});
        self::assertSame(3, $this->loop->activeTimers);

        $this->loop->cancel($periodic);
        $this->loop->cancel($oneShot);
        $this->loop->cancelTimer($alias);

        self::assertSame(0, $this->loop->activeTimers);
    }

    public function testStreamWatchersAreTrackedForBothApiStyles(): void
    {
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$reader, $writer] = $pair;

        $watcher = $this->loop->onReadable($reader, static function (): void {});
        $this->loop->addWriteStream($writer, static function (): void {});
        self::assertSame(2, $this->loop->activeStreams);

        $this->loop->cancel($watcher);
        $this->loop->removeWriteStream($writer);
        self::assertSame(0, $this->loop->activeStreams);

        fclose($reader);
        fclose($writer);
    }
}
