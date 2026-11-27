<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Adapter;

use KaririCode\EventLoop\Contract\LoopAdapter;
use KaririCode\EventLoop\Signal\SignalWatcher;
use KaririCode\EventLoop\Stream\StreamWatcher;
use KaririCode\EventLoop\Timer\TimerScheduler;

/**
 * Pure-PHP event loop adapter using stream_select().
 *
 * Always available — no extensions required. Suitable for
 * moderate workloads (up to ~5 000 concurrent streams).
 *
 * Poll algorithm:
 *   1. Process all future-tick callbacks
 *   2. Fire expired timers
 *   3. Compute timeout = min(nextTimerDelay, maxTimeout)
 *   4. stream_select(readStreams, writeStreams, null, timeout)
 *   5. Dispatch I/O callbacks for ready streams
 *   6. Dispatch pending signals
 *
 * Complexity per tick: O(n) where n = watched streams
 * (stream_select scans all descriptors on each call).
 *
 * Preconditions: tick() blocks in stream_select() for up to $timeout
 * seconds, or in usleep() when nothing is watched; a signal that interrupts
 * the wait (EINTR) is retried rather than reported (ADR-006). Build it with
 * the scheduler and watchers LoopDriver will use, passed together in a
 * LoopBackend.
 *
 * Thread-safety: drives one loop in one process; never share an adapter
 * between two loops.
 *
 * Side effects: tick() waits in stream_select() — or usleep() when nothing
 * is watched — then runs the due timers, ready streams and pending signals;
 * watching a signal installs a pcntl handler.
 *
 * References: ADR-001 (Composition-Based Loop Architecture); ADR-006 (EINTR
 * Retry and Global Error Handler).
 *
 * Example:
 *
 *     use KaririCode\EventLoop\LoopFactory;
 *
 *     $loop = LoopFactory::createWith('native'); // stream_select() and pcntl; no extension needed
 *
 * @since 4.0.0
 */
final class NativeAdapter implements LoopAdapter
{
    /** @var list<callable> */
    private array $futureTickQueue = [];

    public function __construct(
        private readonly TimerScheduler $timers,
        private readonly StreamWatcher $streams,
        private readonly SignalWatcher $signals,
    ) {}

    #[\Override]
    public function isAvailable(): bool
    {
        return true;
    }

    #[\Override]
    public function supportsCoroutines(): bool
    {
        return false;
    }

    /**
     * Enqueue a future-tick callback.
     */
    #[\Override]
    public function enqueueTick(callable $callback): void
    {
        $this->futureTickQueue[] = $callback;
    }

    #[\Override]
    public function tick(float $timeout): bool
    {
        // 1. Drain the future-tick queue
        $this->drainFutureTicks();

        // 2. Fire expired timers
        $now = TimerScheduler::now();
        $this->timers->tick($now);

        // 3. Check if any watchers remain
        if (!$this->hasWork()) {
            return false;
        }

        // 4. Compute I/O poll timeout
        $pollTimeout = $this->computePollTimeout($timeout);

        // 5. Poll streams via stream_select
        $this->pollStreams($pollTimeout);

        // 6. Dispatch pending signals
        $this->signals->processPending();

        return true;
    }

    // ── Internal ─────────────────────────────────────────────────────────

    private function drainFutureTicks(): void
    {
        while ($this->futureTickQueue !== []) {
            $queue = $this->futureTickQueue;
            $this->futureTickQueue = [];

            foreach ($queue as $callback) {
                $callback();
            }
        }
    }

    private function hasWork(): bool
    {
        return !$this->timers->isEmpty()
            || $this->streams->hasStreams()
            || $this->signals->hasListeners()
            || $this->futureTickQueue !== [];
    }

    private function computePollTimeout(float $maxTimeout): float
    {
        $now = TimerScheduler::now();
        $nextTimer = $this->timers->nextFireDelay($now);

        if ($nextTimer === null) {
            return $this->streams->hasStreams() ? $maxTimeout : 0.0;
        }

        return min($nextTimer, $maxTimeout);
    }

    private function pollStreams(float $timeout): void
    {
        $readStreams = $this->streams->readStreams;
        $writeStreams = $this->streams->writeStreams;

        if ($readStreams === [] && $writeStreams === []) {
            if ($timeout > 0) {
                usleep((int) ($timeout * 1_000_000));
            }

            return;
        }

        $except = null;
        $seconds = (int) floor($timeout);
        $microseconds = (int) (($timeout - $seconds) * 1_000_000);

        // stream_select modifies arrays in-place
        $read = $readStreams;
        $write = $writeStreams;

        // EINTR-safe: retry if stream_select is interrupted by a signal
        do {
            $changed = @stream_select($read, $write, $except, $seconds, $microseconds);
        } while (
            $changed === false
            && \defined('PCNTL_EINTR')
            && \function_exists('pcntl_get_last_error')
            && pcntl_get_last_error() === \PCNTL_EINTR
        );

        if ($changed === false || $changed === 0) {
            return;
        }

        $this->streams->dispatch($read, $write);
    }

    /** @psalm-suppress PropertyNotSetInConstructor virtual: computed by its get hook, nothing is stored */
    public string $name {
        get => 'native';
    }
}
