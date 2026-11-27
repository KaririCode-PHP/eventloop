<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Integration;

use KaririCode\AsyncPrimitives\Contract\MetricsCollector;
use KaririCode\EventLoop\Contract\EventLoop;
use KaririCode\EventLoop\Fiber\Suspension;

/**
 * EventLoop decorator that publishes watcher gauges to a MetricsCollector.
 *
 * Implements the full EventLoop contract, so it can be passed anywhere a
 * loop is expected (Async Deferred, Queue EventLoopWorker, ...) and every
 * registration made through it is counted. Callback IDs are tracked per
 * watcher kind, which keeps the gauges exact when one-shot timers fire,
 * on cancel()/cancelTimer() and on stream or signal removal.
 *
 * Published metrics:
 *   eventloop.timer.active          gauge   — pending one-shot + periodic timers
 *   eventloop.stream.active         gauge   — registered stream watchers
 *   eventloop.signal.active         gauge   — registered signal watchers
 *   eventloop.callback.registered   counter — every callback registration
 *   eventloop.run.started           counter — run() invocations
 *
 * Gauges count registered watchers, including disabled ones. Callbacks
 * registered directly on the inner loop are not visible here.
 *
 * Bridge: EventLoop → AsyncPrimitives (suggest dependency).
 *
 * Preconditions: the gauges are exact only when every registration and
 * cancellation goes through the bridge: code that holds the inner loop and
 * registers there is not counted.
 *
 * Thread-safety: wraps one loop; use it wherever that loop would be used.
 *
 * Side effects: forwards every call to the wrapped loop and keeps gauges and
 * counters of timers, streams and signals in its MetricsCollector.
 *
 * Example:
 *
 *     use KaririCode\AsyncPrimitives\Monitor\InMemoryMetricsCollector;
 *     use KaririCode\EventLoop\Integration\LoopMetricsBridge;
 *     use KaririCode\EventLoop\LoopFactory;
 *
 *     $metrics = new InMemoryMetricsCollector();
 *     $loop = new LoopMetricsBridge(LoopFactory::create(), $metrics); // the same EventLoop contract, with gauges
 *
 * @since 4.1.0
 */
final class LoopMetricsBridge implements EventLoop
{
    /** @var array<string, true> */
    private array $timers = [];

    /** @var array<string, true> */
    private array $streams = [];

    /** @var array<string, true> */
    private array $signals = [];

    /** @var array<string, true> addRead/addWrite registrations keyed "r:{id}" / "w:{id}" */
    private array $streamRefs = [];

    /** @var array<int, int> signal number => listeners added via addSignal() */
    private array $signalListeners = [];

    public function __construct(
        private readonly EventLoop $loop,
        private readonly MetricsCollector $metrics,
    ) {}

    // ── Lifecycle ────────────────────────────────────────────────────────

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

    // ── Timers ───────────────────────────────────────────────────────────

    #[\Override]
    public function delay(float $seconds, callable $callback): string
    {
        return $this->trackOneShot(
            fn(callable $wrapped): string => $this->loop->delay($seconds, $wrapped),
            $callback,
        );
    }

    #[\Override]
    public function addTimer(float $seconds, callable $callback): string
    {
        return $this->trackOneShot(
            fn(callable $wrapped): string => $this->loop->addTimer($seconds, $wrapped),
            $callback,
        );
    }

    #[\Override]
    public function repeat(float $interval, callable $callback): string
    {
        return $this->track($this->timers, $this->loop->repeat($interval, $callback));
    }

    #[\Override]
    public function addPeriodicTimer(float $interval, callable $callback): string
    {
        return $this->track($this->timers, $this->loop->addPeriodicTimer($interval, $callback));
    }

    #[\Override]
    public function cancelTimer(string $timerId): void
    {
        $this->loop->cancelTimer($timerId);
        unset($this->timers[$timerId]);
        $this->publish();
    }

    // ── Deferred Callbacks ───────────────────────────────────────────────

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
    public function futureTick(callable $callback): void
    {
        $this->metrics->increment('eventloop.callback.registered');
        $this->loop->futureTick($callback);
    }

    // ── Streams ──────────────────────────────────────────────────────────

    /**
     * @param resource $stream
     */
    #[\Override]
    public function onReadable($stream, callable $callback): string
    {
        return $this->track($this->streams, $this->loop->onReadable($stream, $callback));
    }

    /**
     * @param resource $stream
     */
    #[\Override]
    public function onWritable($stream, callable $callback): string
    {
        return $this->track($this->streams, $this->loop->onWritable($stream, $callback));
    }

    /**
     * @param resource $stream
     */
    #[\Override]
    public function addReadStream($stream, callable $callback): void
    {
        $this->loop->addReadStream($stream, $callback);
        $this->streamRefs['r:' . get_resource_id($stream)] = true;
        $this->metrics->increment('eventloop.callback.registered');
        $this->publish();
    }

    /**
     * @param resource $stream
     */
    #[\Override]
    public function addWriteStream($stream, callable $callback): void
    {
        $this->loop->addWriteStream($stream, $callback);
        $this->streamRefs['w:' . get_resource_id($stream)] = true;
        $this->metrics->increment('eventloop.callback.registered');
        $this->publish();
    }

    /**
     * @param resource $stream
     */
    #[\Override]
    public function removeReadStream($stream): void
    {
        $this->loop->removeReadStream($stream);
        unset($this->streamRefs['r:' . get_resource_id($stream)]);
        $this->publish();
    }

    /**
     * @param resource $stream
     */
    #[\Override]
    public function removeWriteStream($stream): void
    {
        $this->loop->removeWriteStream($stream);
        unset($this->streamRefs['w:' . get_resource_id($stream)]);
        $this->publish();
    }

    // ── Signals ──────────────────────────────────────────────────────────

    #[\Override]
    public function onSignal(int $signal, callable $callback): string
    {
        return $this->track($this->signals, $this->loop->onSignal($signal, $callback));
    }

    #[\Override]
    public function addSignal(int $signal, callable $callback): void
    {
        $this->loop->addSignal($signal, $callback);
        $this->signalListeners[$signal] = ($this->signalListeners[$signal] ?? 0) + 1;
        $this->metrics->increment('eventloop.callback.registered');
        $this->publish();
    }

    #[\Override]
    public function removeSignal(int $signal, callable $callback): void
    {
        $this->loop->removeSignal($signal, $callback);

        if (($this->signalListeners[$signal] ?? 0) <= 1) {
            unset($this->signalListeners[$signal]);
        } else {
            --$this->signalListeners[$signal];
        }

        $this->publish();
    }

    // ── Callback Control ─────────────────────────────────────────────────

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

    /** @return Suspension<mixed> */
    #[\Override]
    public function createSuspension(): Suspension
    {
        return $this->loop->createSuspension();
    }

    #[\Override]
    public function setErrorHandler(?callable $handler): void
    {
        $this->loop->setErrorHandler($handler);
    }

    // ── Gauges ───────────────────────────────────────────────────────────

    // ── Tracking ─────────────────────────────────────────────────────────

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

    /**
     * Register a one-shot timer whose gauge entry is removed when it fires.
     *
     * @param \Closure(callable): string $register
     */
    private function trackOneShot(\Closure $register, callable $callback): string
    {
        /** @var string|null $timerId assigned right after registration; the loop never fires synchronously */
        $timerId = null;

        $wrapped = function (mixed ...$arguments) use (&$timerId, $callback): void {
            if ($timerId !== null) {
                unset($this->timers[$timerId]);
                $this->publish();
            }

            $callback(...$arguments);
        };

        $timerId = $register($wrapped);

        return $this->track($this->timers, $timerId);
    }

    private function publish(): void
    {
        $this->metrics->gauge('eventloop.timer.active', $this->activeTimers);
        $this->metrics->gauge('eventloop.stream.active', $this->activeStreams);
        $this->metrics->gauge('eventloop.signal.active', $this->activeSignals);
    }

    /** @psalm-suppress PropertyNotSetInConstructor virtual: computed by its get hook, nothing is stored */
    public int $activeSignals {
        get => count($this->signals) + array_sum($this->signalListeners);
    }

    /** @psalm-suppress PropertyNotSetInConstructor virtual: computed by its get hook, nothing is stored */
    public int $activeStreams {
        get => count($this->streams) + count($this->streamRefs);
    }

    /** @psalm-suppress PropertyNotSetInConstructor virtual: computed by its get hook, nothing is stored */
    public int $activeTimers {
        get => count($this->timers);
    }
}
