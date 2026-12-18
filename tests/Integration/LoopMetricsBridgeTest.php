<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Integration;

use KaririCode\AsyncPrimitives\Core\Monitor\InMemoryMetricsCollector;
use KaririCode\EventLoop\Integration\LoopMetricsBridge;
use KaririCode\EventLoop\LoopDriver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(LoopMetricsBridge::class)]
final class LoopMetricsBridgeTest extends TestCase
{
    #[Test]
    public function gaugesFollowRegistrationsFiringAndCancellation(): void
    {
        $metrics = new InMemoryMetricsCollector();
        $loop = new LoopMetricsBridge(new LoopDriver(), $metrics);
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsArray($pair);

        $repeat = $loop->repeat(10.0, static fn(): null => null);
        $loop->delay(0.0, static fn(): null => null);
        $read = $loop->onReadable($pair[0], static fn(): null => null);
        $write = $loop->onWritable($pair[0], static fn(): null => null);

        self::assertSame([2, 2, 0], $this->gauges($metrics));
        self::assertSame(4, $metrics->snapshot()->counters['eventloop.callback.registered']);

        $loop->cancel($read);
        $loop->cancel($write);
        $loop->delay(0.01, static fn() => $loop->cancel($repeat));
        $loop->run();

        self::assertSame([0, 0, 0], $this->gauges($metrics), 'the delays left their gauge when they ran');
        self::assertSame(1, $metrics->snapshot()->counters['eventloop.run.started']);
        fclose($pair[0]);
        fclose($pair[1]);
    }

    #[Test]
    public function aDelayLeavesItsGaugeWhenItRuns(): void
    {
        $metrics = new InMemoryMetricsCollector();
        $loop = new LoopMetricsBridge(new LoopDriver(), $metrics);
        $loop->delay(0.0, static fn(): null => null);
        self::assertSame(1, $this->gauges($metrics)[0]);

        $loop->run();

        self::assertSame(0, $this->gauges($metrics)[0], 'published when it ran, with nothing else to publish it');
    }

    #[Test]
    public function disableUnreferenceAndReferenceReachTheInnerLoop(): void
    {
        $inner = new LoopDriver();
        $loop = new LoopMetricsBridge($inner, new InMemoryMetricsCollector());
        $ran = [];

        $disabled = $loop->delay(0.0, static function () use (&$ran): void {
            $ran[] = 'disabled';
        });
        $loop->disable($disabled);
        $unreferenced = $loop->delay(2.0, static function () use (&$ran): void {
            $ran[] = 'unreferenced';
        });
        $loop->unreference($unreferenced);
        $started = hrtime(true);
        $loop->run();

        self::assertCount(0, $ran, 'a disabled callback does not run');
        self::assertLessThan(1.0, (hrtime(true) - $started) / 1e9, 'an unreferenced one does not hold run()');

        $referenced = $loop->delay(0.01, static function () use (&$ran): void {
            $ran[] = 'referenced';
        });
        $inner->unreference($referenced);
        $loop->reference($referenced);
        $loop->cancel($unreferenced);
        $loop->run();

        self::assertSame(['referenced'], $ran);
    }

    #[RequiresFunction('pcntl_signal')]
    #[Test]
    public function signalCallbacksAreCounted(): void
    {
        $metrics = new InMemoryMetricsCollector();
        $loop = new LoopMetricsBridge(new LoopDriver(), $metrics);

        $id = $loop->onSignal(\SIGUSR2, static fn(): null => null);
        self::assertSame(1, $this->gauges($metrics)[2]);

        $loop->cancel($id);
        self::assertSame(0, $this->gauges($metrics)[2]);
    }

    #[Test]
    public function deferredCallbacksAndMicrotasksAreCountedButNotGauged(): void
    {
        $metrics = new InMemoryMetricsCollector();
        $loop = new LoopMetricsBridge(new LoopDriver(), $metrics);
        $ran = [];

        $loop->defer(static function () use (&$ran): void {
            $ran[] = 'defer';
        });
        $loop->queue(static function () use (&$ran): void {
            $ran[] = 'microtask';
        });
        $loop->run();

        self::assertSame(['microtask', 'defer'], $ran);
        self::assertSame(2, $metrics->snapshot()->counters['eventloop.callback.registered']);
        self::assertSame([], $metrics->snapshot()->gauges, 'nothing gauged was registered');
    }

    #[Test]
    public function everyOtherCallIsForwarded(): void
    {
        $inner = new LoopDriver();
        $loop = new LoopMetricsBridge($inner, new InMemoryMetricsCollector());
        $errors = [];
        $loop->handleErrorsWith(static function (\Throwable $error) use (&$errors): void {
            $errors[] = $error->getMessage();
        });

        $id = $loop->repeat(0.001, static fn(): never => throw new \RuntimeException('forwarded'));
        $loop->disable($id);
        $loop->enable($id);
        $loop->unreference($id);
        $loop->reference($id);
        $loop->delay(0.02, static fn() => $loop->stop());
        $running = null;
        $loop->defer(static function () use ($loop, &$running): void {
            $running = $loop->isRunning();
        });

        $loop->run();

        self::assertTrue($running);
        self::assertFalse($loop->isRunning());
        self::assertNotSame([], $errors);
        self::assertSame('forwarded', $errors[0]);

        $suspension = $loop->createSuspension();
        $suspension->resume('through the bridge');
        self::assertSame('through the bridge', $suspension->suspend());
        $loop->cancel($id);
        self::assertSame(0, $inner->activeTimerCount);
    }

    /** @return array{int|float, int|float, int|float} timers, streams, signals */
    private function gauges(InMemoryMetricsCollector $metrics): array
    {
        $gauges = $metrics->snapshot()->gauges;

        return [$gauges['eventloop.timer.active'] ?? -1, $gauges['eventloop.stream.active'] ?? -1, $gauges['eventloop.signal.active'] ?? -1];
    }
}
