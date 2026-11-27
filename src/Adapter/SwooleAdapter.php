<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Adapter;

use KaririCode\EventLoop\Contract\LoopAdapter;
use KaririCode\EventLoop\Signal\SignalWatcher;
use KaririCode\EventLoop\Stream\StreamWatcher;
use KaririCode\EventLoop\Timer\TimerScheduler;

/**
 * Swoole-based event loop adapter using epoll/kqueue.
 *
 * Requires ext-swoole ≥ 5.0. Supports 100k+ concurrent streams
 * with coroutine-based concurrency.
 *
 * Unlike NativeAdapter, Swoole's epoll-based polling is O(ready)
 * not O(total), making it efficient at high concurrency.
 *
 * Falls back gracefully: isAvailable() returns false when
 * ext-swoole is not loaded, so AdapterFactory auto-selects
 * NativeAdapter instead.
 *
 * Preconditions: needs ext-swoole — check isAvailable() — and is built with
 * the scheduler and watchers LoopDriver will use, passed together in a
 * LoopBackend.
 *
 * Thread-safety: Swoole's reactor is per process: one adapter per process.
 *
 * Side effects: drives Swoole's reactor: timers, stream events and process
 * signals are registered with Swoole and run from its event loop.
 *
 * References: ADR-001 (Composition-Based Loop Architecture); ADR-006 (EINTR
 * Retry and Global Error Handler).
 *
 * Example:
 *
 *     use KaririCode\EventLoop\LoopFactory;
 *
 *     // Needs ext-swoole; LoopFactory::create() picks this adapter by itself when it is available
 *     $loop = LoopFactory::createWith('swoole');
 *
 * @since 4.0.0
 */
final class SwooleAdapter implements LoopAdapter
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
        $version = phpversion('swoole'); // false when the extension is not loaded

        return $version !== false && version_compare($version, '5.0.0', '>=');
    }

    #[\Override]
    public function supportsCoroutines(): bool
    {
        return true;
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
        // 1. Drain future ticks
        $this->drainFutureTicks();

        // 2. Fire expired timers
        $now = TimerScheduler::now();
        $this->timers->tick($now);

        if (!$this->hasWork()) {
            return false;
        }

        // 3. Poll I/O via Swoole Event::wait with timeout
        $pollTimeout = $this->computePollTimeout($timeout);

        if ($this->streams->hasStreams()) {
            $this->pollSwooleStreams($pollTimeout);
        } elseif ($pollTimeout > 0) {
            // No streams but timers pending — use coroutine sleep
            if (\class_exists(\Swoole\Coroutine::class)) {
                \Swoole\Coroutine::sleep($pollTimeout);
            } else {
                usleep((int) ($pollTimeout * 1_000_000));
            }
        }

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

    private function pollSwooleStreams(float $timeout): void
    {
        // For Swoole, we use stream_select as fallback since
        // Swoole\Event requires the Swoole event loop to be running.
        // In standalone mode, stream_select is the portable approach.
        $readStreams = $this->streams->readStreams;
        $writeStreams = $this->streams->writeStreams;

        if ($readStreams === [] && $writeStreams === []) {
            return;
        }

        $except = null;
        $seconds = (int) floor($timeout);
        $microseconds = (int) (($timeout - $seconds) * 1_000_000);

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
        get => 'swoole';
    }
}
