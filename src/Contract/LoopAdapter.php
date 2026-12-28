<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Contract;

/**
 * The service provider interface between LoopDriver and an I/O backend: one
 * tick runs the deferred callbacks, the due timers and the pending signals,
 * then waits for stream readiness no longer than allowed. NativeAdapter
 * (stream_select) is the one shipped; an extension-based backend implements
 * this interface over the same timer, stream and signal watchers
 * (LoopBackend).
 *
 * Preconditions: the adapter dispatches through the watchers it was built
 * with and never decides when the loop ends — LoopDriver does, from its
 * callback registry. tick() returns within $maxWait seconds, earlier when a
 * stream is ready, a timer is due, a signal arrives or deferred work is
 * queued, which is how LoopDriver ends the wait on stop(). An exception of a callback leaves tick(), and the deferred
 * callbacks it kept from running stay queued for the next tick: LoopDriver
 * counts them as work, so losing one keeps run() from returning.
 *
 * Thread-safety: one adapter per loop, driven from the loop's thread.
 *
 * Side effects: tick() runs callbacks and blocks the process while it
 * waits; enqueueTick() stores a callback for the next tick.
 *
 * Example:
 *
 * ```php
 * use KaririCode\EventLoop\Core\Adapter\LoopBackend;
 *
 * $backend = LoopBackend::native();
 * $ran = false;
 * $backend->adapter->enqueueTick(static function () use (&$ran): void {
 *     $ran = true;
 * });
 * $backend->adapter->tick(0.0);   // runs it, then waits for I/O no longer than allowed
 *
 * assert($ran && $backend->adapter->name !== '');
 * ```
 *
 * References: ADR-001 (Composition-Based Loop Architecture); ADR-010 (The
 * Native Adapter Only).
 *
 * @see https://www.php.net/manual/en/function.stream-select.php
 *
 * @since 4.0.0
 *
 * @api
 */
interface LoopAdapter
{
    /** Short lowercase name, such as "native". */
    public string $name { get; }

    /**
     * Run one tick: deferred callbacks, due timers, pending signals, then
     * wait for streams at most $maxWait seconds.
     */
    public function tick(float $maxWait): void;

    /**
     * Run $callback on the next tick, before the wait for I/O.
     *
     * @param callable(): mixed $callback
     */
    public function enqueueTick(callable $callback): void;
}
