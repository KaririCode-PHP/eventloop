<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Contract;

use KaririCode\EventLoop\Core\Fiber\Suspension;
use KaririCode\EventLoop\Exception\InvalidStreamException;
use KaririCode\EventLoop\Exception\LoopMisuseException;
use KaririCode\EventLoop\Exception\RunWhileRunningException;
use KaririCode\EventLoop\Exception\UnknownCallbackException;
use KaririCode\EventLoop\Exception\UnsupportedSignalException;

/**
 * A non-blocking event loop: one-shot and periodic timers, stream readiness,
 * signals, deferred callbacks and microtasks, all managed through the
 * callback id each registration returns, plus fiber suspensions for
 * synchronous-looking waits. Names follow Revolt (delay, repeat, defer,
 * queue); there is one name per operation.
 *
 * ARFA 1.3 P4 (Protocol Agnosticism): application code depends on this
 * contract, never on an adapter.
 *
 * Preconditions: times are in seconds, finite and 0 or more. Callback ids
 * come from the registering call. A one-shot callback (delay, defer) is
 * unregistered before it runs, and a stream callback when its stream is
 * closed, so cancel(), disable() and unreference() ignore an unknown id;
 * enable() and reference() throw UnknownCallbackException for one. run() is
 * not reentrant: a callback that calls it gets LoopMisuseException, also after
 * stop(), until run() has returned; and a callback that waits suspends a fiber
 * of its own, not the {main} or the fiber that runs the loop. run()
 * returns once no referenced, enabled callback is left or stop() is called.
 * Without an error handler, a callback's exception leaves run(). Nothing else
 * is lost by it: the next run() goes on with the callbacks that were due, and
 * a repeat that threw runs again after its interval.
 *
 * Thread-safety: one loop per process or worker, driven from one thread;
 * create it and pass it explicitly — there is no process-wide loop (Spec
 * V4.3.3 §12, ADR-007).
 *
 * Side effects: registering a callback stores it until it runs or is
 * cancelled; run() blocks until no referenced callback is left or stop() is
 * called; a throwing callback goes to the error handler.
 *
 * Example:
 *
 * ```php
 * use KaririCode\EventLoop\LoopDriver;
 *
 * $loop = new LoopDriver();
 * $sent = [];
 * $retry = $loop->repeat(0.01, static function () use (&$sent, &$retry, $loop): void {
 *     $sent[] = 'order 1042';
 *     if (count($sent) === 3) {
 *         $loop->cancel($retry);
 *     }
 * });
 * $loop->run();   // returns when no referenced callback is left
 * assert(count($sent) === 3);
 * ```
 *
 * References: ADR-001 (Composition-Based Loop Architecture); ADR-002
 * (Unified Callback Registry); ADR-003 (Fiber-Based Suspension API); ADR-004
 * (Cooperative Cancellation System); ADR-006 (Signals, EINTR and the Error
 * Handler); ADR-007 (No Process-Wide Loop); ADR-011 (One Name per
 * Operation); ADR-012 (Metrics through kariricode/async-primitives).
 *
 * @see https://github.com/revoltphp/event-loop
 *
 * @since 4.0.0
 *
 * @api
 */
interface EventLoop
{
    // ── Lifecycle ────────────────────────────────────────────────────────

    /**
     * Run the callbacks as their moments come, until none that is enabled and
     * referenced is left or stop() is called.
     *
     * @throws RunWhileRunningException when run() has not returned yet (2004)
     * @throws InvalidStreamException   when the loop can no longer wait for a stream it watches (2200); cancel the callbacks of that stream before the next run()
     * @throws \Throwable               what a callback throws, when there is no error handler
     */
    public function run(): void;

    /** End run() after the current tick, which no longer waits: what is due in it still runs. */
    public function stop(): void;

    /** Whether run() was called and has not returned yet, also after stop(). */
    public function isRunning(): bool;

    // ── Timers ───────────────────────────────────────────────────────────

    /**
     * Run $callback once, $seconds from now.
     *
     * @param callable(): mixed $callback
     *
     * @return string Callback id
     *
     * @throws LoopMisuseException for a negative, infinite or NAN time (2100)
     */
    public function delay(float $seconds, callable $callback): string;

    /**
     * Run $callback every $interval seconds, at most once per tick.
     *
     * @param callable(): mixed $callback
     *
     * @return string Callback id
     *
     * @throws LoopMisuseException for a negative, infinite or NAN interval (2100)
     */
    public function repeat(float $interval, callable $callback): string;

    // ── Deferred callbacks and microtasks ────────────────────────────────

    /**
     * Run $callback once on the next tick, before the loop waits for I/O.
     *
     * @param callable(): mixed $callback
     *
     * @return string Callback id
     */
    public function defer(callable $callback): string;

    /**
     * Run $callback right after the current callback returns, before any
     * other callback; it has no id and cannot be cancelled.
     *
     * @param callable(): mixed $callback
     */
    public function queue(callable $callback): void;

    // ── Streams ──────────────────────────────────────────────────────────

    /**
     * Run $callback with the stream each time it can be read without
     * blocking. Closing the stream cancels the callback at the next tick.
     *
     * @param resource              $stream
     * @param callable(mixed): mixed $callback receives the stream
     *
     * @return string Callback id
     *
     * @throws InvalidStreamException for a value that is not an open stream, or a stream the loop cannot watch (2200)
     */
    public function onReadable($stream, callable $callback): string;

    /**
     * Run $callback with the stream each time it can be written without
     * blocking. Closing the stream cancels the callback at the next tick.
     *
     * @param resource              $stream
     * @param callable(mixed): mixed $callback receives the stream
     *
     * @return string Callback id
     *
     * @throws InvalidStreamException for a value that is not an open stream, or a stream the loop cannot watch (2200)
     */
    public function onWritable($stream, callable $callback): string;

    // ── Signals ──────────────────────────────────────────────────────────

    /**
     * Run $callback with the signal number, on the loop, each time the
     * process receives $signal.
     *
     * @param callable(int): mixed $callback
     *
     * @return string Callback id
     *
     * @throws UnsupportedSignalException without ext-pcntl (2300), or for SIGKILL, SIGSTOP or an out-of-range number (2301)
     */
    public function onSignal(int $signal, callable $callback): string;

    // ── Callback management ──────────────────────────────────────────────

    /** Remove a callback for good; an unknown id is ignored. */
    public function cancel(string $callbackId): void;

    /** Pause a callback without removing it; it neither runs nor keeps the loop alive. An unknown id is ignored. */
    public function disable(string $callbackId): void;

    /**
     * Resume a disabled callback; a delay starts its full delay again.
     *
     * @throws UnknownCallbackException for an id that is not registered (2050), such as the one of a stream that was closed before the last tick
     * @throws InvalidStreamException   for a stream callback whose stream was closed since then (2200)
     */
    public function enable(string $callbackId): void;

    /** An unreferenced callback still runs, but does not keep the loop alive. An unknown id is ignored. */
    public function unreference(string $callbackId): void;

    /**
     * A referenced callback keeps the loop alive (the default).
     *
     * @throws UnknownCallbackException for an id that is not registered (2050)
     */
    public function reference(string $callbackId): void;

    // ── Fibers ───────────────────────────────────────────────────────────

    /**
     * A wait for one result. A callback suspends it in a fiber of its own.
     *
     * @return Suspension<mixed>
     */
    public function createSuspension(): Suspension;

    // ── Errors ───────────────────────────────────────────────────────────

    /**
     * Route exceptions thrown by callbacks to $handler; null restores the
     * default, where the exception leaves run().
     *
     * @param null|callable(\Throwable): mixed $handler
     */
    public function handleErrorsWith(?callable $handler): void;
}
