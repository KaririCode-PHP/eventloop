<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Integration;

use KaririCode\AsyncPrimitives\Contract\MetricsCollector;
use KaririCode\EventLoop\Contract\EventLoop;
use KaririCode\EventLoop\Core\Fiber\Suspension;

/**
 * An EventLoop decorator that publishes watcher gauges and counters to a
 * kariricode/async-primitives MetricsCollector, so a worker reports how
 * many timers, streams and signals it watches. Pass it wherever the loop
 * would go; every registration made through it is counted.
 *
 * Published metrics:
 *
 *     eventloop.timer.active          gauge    pending delays and repeats
 *     eventloop.stream.active         gauge    stream callbacks
 *     eventloop.signal.active         gauge    signal callbacks
 *     eventloop.callback.registered   counter  every registration
 *     eventloop.run.started           counter  run() calls
 *
 * Preconditions: the gauges are exact only when every registration and
 * cancellation goes through the bridge; they count registered callbacks,
 * disabled ones included, and a delay leaves its gauge when it runs. A
 * stream callback the inner loop cancels because its stream was closed
 * stays counted until cancel() is called through the bridge.
 *
 * Thread-safety: wraps one loop; use it wherever that loop would be used.
 *
 * Side effects: forwards every call to the wrapped loop and writes gauges
 * and counters to its MetricsCollector.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AsyncPrimitives\Core\Monitor\InMemoryMetricsCollector;
 * use KaririCode\EventLoop\Integration\LoopMetricsBridge;
 * use KaririCode\EventLoop\LoopFactory;
 *
 * $metrics = new InMemoryMetricsCollector();
 * $loop = new LoopMetricsBridge(LoopFactory::create(), $metrics);   // the same EventLoop contract
 * $loop->delay(0.01, static fn () => null);
 *
 * assert($metrics->snapshot()->gauges['eventloop.timer.active'] === 1);
 * $loop->run();
 * assert($metrics->snapshot()->gauges['eventloop.timer.active'] === 0);
 * ```
 *
 * References: ADR-012 (Metrics through kariricode/async-primitives);
 * ADR-011 (One Name per Operation); Prometheus, "Metric and label naming".
 *
 * @see https://prometheus.io/docs/practices/naming/
 *
 * @since 4.1.0
 *
 * @api
 */
final class LoopMetricsBridge implements EventLoop
{
    /** @var array<string, true> Delays and repeats by callback id */
    private array $timers = [];

    /** @var array<string, true> */
    private array $streams = [];

    /** @var array<string, true> */
    private array $signals = [];

    public function __construct(
        private readonly EventLoop $loop,
        private readonly MetricsCollector $metrics,
    ) {}

    #[\Override]
    public function run(): void
    {
        $this->metrics->increment('eventloop.run.started');
        $this->loop->run();
    }

    #[\Override]
    public function stop(): void
    {
        $this->loop->stop();
    }

    #[\Override]
    public function isRunning(): bool
    {
        return $this->loop->isRunning();
    }

    #[\Override]
    public function delay(float $seconds, callable $callback): string
    {
        /** @var string|null $callbackId PHPStan and Psalm do not see the assignment after the closure takes it by reference (E-077); a delay never runs synchronously. */
        $callbackId = null;
        $callbackId = $this->loop->delay($seconds, function () use (&$callbackId, $callback): void {
            if ($callbackId !== null) {
                unset($this->timers[$callbackId]);
                $this->publish();
            }

            $callback();
        });

        return $this->track($this->timers, $callbackId);
    }

    #[\Override]
    public function repeat(float $interval, callable $callback): string
    {
        return $this->track($this->timers, $this->loop->repeat($interval, $callback));
    }

    #[\Override]
    public function defer(callable $callback): string
    {
        $this->metrics->increment('eventloop.callback.registered');

        return $this->loop->defer($callback);
    }

    #[\Override]
    public function queue(callable $callback): void
    {
        $this->metrics->increment('eventloop.callback.registered');
        $this->loop->queue($callback);
    }

    #[\Override]
    public function onReadable($stream, callable $callback): string
    {
        return $this->track($this->streams, $this->loop->onReadable($stream, $callback));
    }

    #[\Override]
    public function onWritable($stream, callable $callback): string
    {
        return $this->track($this->streams, $this->loop->onWritable($stream, $callback));
    }

    #[\Override]
    public function onSignal(int $signal, callable $callback): string
    {
        return $this->track($this->signals, $this->loop->onSignal($signal, $callback));
    }

    #[\Override]
    public function cancel(string $callbackId): void
    {
        $this->loop->cancel($callbackId);
        unset($this->timers[$callbackId], $this->streams[$callbackId], $this->signals[$callbackId]);
        $this->publish();
    }

    #[\Override]
    public function disable(string $callbackId): void
    {
        $this->loop->disable($callbackId);
    }

    #[\Override]
    public function enable(string $callbackId): void
    {
        $this->loop->enable($callbackId);
    }

    #[\Override]
    public function unreference(string $callbackId): void
    {
        $this->loop->unreference($callbackId);
    }

    #[\Override]
    public function reference(string $callbackId): void
    {
        $this->loop->reference($callbackId);
    }

    #[\Override]
    public function createSuspension(): Suspension
    {
        return $this->loop->createSuspension();
    }

    #[\Override]
    public function handleErrorsWith(?callable $handler): void
    {
        $this->loop->handleErrorsWith($handler);
    }

    /**
     * @param array<string, true> $registry
     */
    private function track(array &$registry, string $callbackId): string
    {
        $registry[$callbackId] = true;
        $this->metrics->increment('eventloop.callback.registered');
        $this->publish();

        return $callbackId;
    }

    private function publish(): void
    {
        $this->metrics->gauge('eventloop.timer.active', \count($this->timers));
        $this->metrics->gauge('eventloop.stream.active', \count($this->streams));
        $this->metrics->gauge('eventloop.signal.active', \count($this->signals));
    }
}
