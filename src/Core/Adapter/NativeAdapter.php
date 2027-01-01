<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Core\Adapter;

use KaririCode\EventLoop\Contract\LoopAdapter;
use KaririCode\EventLoop\Core\Signal\SignalWatcher;
use KaririCode\EventLoop\Core\Stream\StreamWatcher;
use KaririCode\EventLoop\Core\Timer\TimerScheduler;
use KaririCode\EventLoop\Exception\InvalidStreamException;

/**
 * The adapter of plain PHP: one tick runs the deferred callbacks, the due
 * timers and the signals that arrived, then waits in stream_select() — or
 * usleep() when no stream is watched — until a stream is ready, the next
 * timer is due or the wait limit passes. A signal interrupts the wait. A
 * tick that must not wait does not give the processor away either.
 *
 * Preconditions: the scheduler and watchers are the ones LoopDriver
 * registers on (LoopBackend). The wait is 0 while deferred work is queued,
 * and nothing is waited for when no timer, stream or signal is watched.
 * An exception of a callback leaves tick(); what it kept from running stays
 * queued, due or watched, and runs in the next tick. A stream that
 * stream_select() cannot watch — without a descriptor, or with one numbered
 * PHP_FD_SETSIZE or above — is refused when it is added
 * (InvalidStreamException 2200), because one of them makes the wait fail for
 * all. When one of them cannot be watched any more, because a filter was added
 * to it for instance, tick() serves the others and then throws that exception
 * with the keys of its callbacks: remove them before the next tick.
 *
 * Thread-safety: one adapter per loop, driven from the loop's thread.
 *
 * Side effects: the constructor tells the stream watcher which streams to
 * refuse; tick() runs callbacks and blocks the process in stream_select() or
 * usleep(). The warnings of stream_select() go to an error handler scoped to
 * that call; after an interrupted wait the tick ends early.
 *
 * Example:
 *
 * ```php
 * use KaririCode\EventLoop\Core\Adapter\NativeAdapter;
 * use KaririCode\EventLoop\Core\Signal\SignalWatcher;
 * use KaririCode\EventLoop\Core\Stream\StreamWatcher;
 * use KaririCode\EventLoop\Core\Timer\TimerScheduler;
 *
 * [$timers, $fired] = [new TimerScheduler(), false];
 * $adapter = new NativeAdapter($timers, new StreamWatcher(), new SignalWatcher());
 * $timers->addTimer(0.01, static function () use (&$fired): void {
 *     $fired = true;
 * });
 * $adapter->tick(0.02);   // nothing is due yet: sleeps until the timer is
 * $adapter->tick(0.0);
 *
 * assert($fired);
 * ```
 *
 * References: ADR-001 (Composition-Based Loop Architecture); ADR-006
 * (Signals, EINTR and the Error Handler); ADR-010 (The Native Adapter
 * Only); PHP manual, stream_select().
 *
 * @see https://www.php.net/manual/en/function.stream-select.php
 *
 * @since 4.0.0
 *
 * @api
 */
final class NativeAdapter implements LoopAdapter
{
    /** @var list<\Closure(): mixed> */
    private array $deferred = [];

    public function __construct(
        private readonly TimerScheduler $timers,
        private readonly StreamWatcher $streams,
        private readonly SignalWatcher $signals,
    ) {
        $this->streams->acceptOnly(self::canSelect(...));
    }

    #[\Override]
    public function enqueueTick(callable $callback): void
    {
        $this->deferred[] = $callback(...);
    }

    #[\Override]
    public function tick(float $maxWait): void
    {
        $this->runDeferred();
        $this->timers->tick(TimerScheduler::now());
        $this->signals->processPending();

        $wait = $this->waitLimit($maxWait);

        if ($wait !== null) {
            $this->wait($wait);
            $this->signals->processPending();
        }
    }

    // ── Internal ─────────────────────────────────────────────────────────

    private function runDeferred(): void
    {
        // Callbacks deferred while these run wait for the next tick
        $batch = $this->deferred;
        $this->deferred = [];

        try {
            foreach ($batch as $position => $callback) {
                unset($batch[$position]);
                $callback();
            }
        } finally {
            // Empty unless a callback threw: the rest runs first in the next tick
            $this->deferred = [...$batch, ...$this->deferred];
        }
    }

    /** Seconds to wait, or null when nothing is watched and there is nothing to wait for. */
    private function waitLimit(float $maxWait): ?float
    {
        if ($this->deferred !== []) {
            return 0.0;
        }

        $nextTimer = $this->timers->nextFireDelay(TimerScheduler::now());

        if ($nextTimer !== null) {
            return min($nextTimer, $maxWait);
        }

        return $this->streams->hasStreams() || $this->signals->hasListeners() ? $maxWait : null;
    }

    private function wait(float $seconds): void
    {
        $read = $this->streams->readStreams;
        $write = $this->streams->writeStreams;

        if ($read === [] && $write === []) {
            $micro = (int) ($seconds * 1e6);

            // usleep(0) would still give the processor away, for about 0.07 ms (SPEC-001 §9)
            if ($micro > 0) {
                usleep($micro); // a signal ends it early
            }

            return;
        }

        $except = null;
        $whole = (int) $seconds;
        $micro = (int) (($seconds - (float) $whole) * 1e6);

        $failed = false;

        // An interrupted select warns too, with [4], EINTR; processPending() right after it dispatches the signal
        set_error_handler(static function (int $level, string $message) use (&$failed): bool {
            $failed = $failed || !str_contains($message, '[4]');

            return true;
        });

        try {
            $ready = stream_select($read, $write, $except, $whole, $micro);
        } catch (\ValueError) {
            $ready = false; // PHP can wait for none of them any more, and warned for each
        } finally {
            restore_error_handler();
        }

        if ($ready > 0) {
            $this->streams->dispatch($read, $write);
        }

        if ($failed) {
            $this->assertSelectable();
        }
    }

    /**
     * After a wait that left a stream out, or failed: each tick would do the same.
     *
     * @throws InvalidStreamException when stream_select() can no longer watch one of the streams
     */
    private function assertSelectable(): void
    {
        $lost = $this->streams->unwatchableKeys();

        if ($lost !== []) {
            throw InvalidStreamException::noLongerSelectable(...$lost);
        }
    }

    /**
     * Whether stream_select() can watch the stream, asked with a wait of 0 s,
     * which takes no data from it.
     *
     * @param resource $stream
     */
    private static function canSelect($stream): bool
    {
        $streams = [$stream];
        $none = null;
        $warning = '';
        set_error_handler(static function (int $level, string $message) use (&$warning): bool {
            $warning = $message;

            return true;
        });

        try {
            // [4] is EINTR: a signal ended the call, which says nothing about the stream
            return stream_select($streams, $none, $none, 0) !== false || str_contains($warning, '[4]');
        } catch (\ValueError) {
            return false; // it has no descriptor
        } finally {
            restore_error_handler();
        }
    }

    /** @psalm-suppress PropertyNotSetInConstructor Psalm takes a property with only a get hook for a stored one (E-077) */
    public string $name {
        get => 'native';
    }
}
