<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Contract;

/**
 * Service-provider interface for loop backends.
 *
 * Each adapter wraps a platform-specific I/O multiplexer
 * (stream_select, Swoole Event, Revolt). The LoopDriver
 * delegates all low-level operations to the active adapter.
 *
 * Preconditions: tick() waits at most $timeout seconds and runs only what
 * became ready; enqueueTick() callbacks run on the next tick. An adapter
 * receives the scheduler and watchers it drives at construction —
 * LoopBackend keeps that set together.
 *
 * Thread-safety: an adapter drives one loop in one process.
 *
 * Side effects: tick() waits for I/O, timers or signals for up to the
 * timeout and runs what became ready; enqueueTick() schedules a callback for
 * the next tick.
 *
 * References: ADR-001 (Composition-Based Loop Architecture).
 *
 * Example:
 *
 *     use KaririCode\EventLoop\Adapter\LoopBackend;
 *     use KaririCode\EventLoop\LoopDriver;
 *
 *     // An adapter is plugged in together with the watchers it drives
 *     $loop = new LoopDriver(new LoopBackend($adapter, $timers, $streams, $signals));
 *     printf("loop on %s, coroutines: %s\n", $adapter->name, $adapter->supportsCoroutines() ? 'yes' : 'no');
 *
 * @since 4.0.0
 */
interface LoopAdapter
{
    public string $name { get; }

    /**
     * Whether this adapter can run in the current environment.
     */
    public function isAvailable(): bool;

    /**
     * Execute one tick of the event loop.
     *
     * Processes future-tick queue, polls for I/O, fires expired
     * timers, and dispatches pending signals. Returns false when
     * no watchers remain (loop should stop).
     *
     * @param float $timeout Maximum blocking time in seconds for I/O poll
     *
     * @return bool False when the loop should terminate
     */
    public function tick(float $timeout): bool;

    /**
     * Whether the adapter supports coroutine-based concurrency.
     */
    public function supportsCoroutines(): bool;

    /**
     * Enqueue a callback for execution on the next tick.
     *
     * Future-tick callbacks execute before I/O polling,
     * guaranteeing ordering within a single tick.
     */
    public function enqueueTick(callable $callback): void;
}
