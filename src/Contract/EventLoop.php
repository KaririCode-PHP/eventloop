<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Contract;

use KaririCode\EventLoop\Fiber\Suspension;

/**
 * Non-blocking event loop for I/O multiplexing.
 *
 * Complete API supporting timers, streams, signals, future-ticks,
 * microtasks, fiber suspensions, and unified callback management.
 *
 * API naming follows Revolt conventions (delay/repeat/defer/queue)
 * while preserving ReactPHP aliases for ecosystem compatibility.
 *
 * Exclusive features beyond both Revolt and ReactPHP:
 *   - Built-in Suspension factory with {main} auto-run
 *   - Callback enable/disable/reference as contract methods
 *   - cancel() works uniformly on timers, streams, signals
 *   - Error handler at contract level (not hidden in driver)
 *
 * ARFA 1.3 P4 (Protocol Agnosticism): application code depends
 * on this contract, never on a specific adapter.
 *
 * Preconditions: times are in seconds. Callback ids come from the
 * registering call: enable(), disable(), reference() and unreference() throw
 * for an unknown id, cancel() ignores one. run() is not reentrant — never
 * call it from a callback, or the outer run() ends when the inner one
 * returns — and it returns once no referenced callback is left or stop() is
 * called; without an error handler, a callback's exception leaves run().
 *
 * Thread-safety: one loop per process or worker, driven from one thread;
 * create it and pass it explicitly — there is no process-wide loop (Spec
 * V4.3.3 §12, ADR-007).
 *
 * Side effects: registering a callback stores it until it runs or is
 * cancelled; run() blocks until no referenced callback is left or stop() is
 * called; a throwing callback goes to the error handler.
 *
 * References: ADR-001 (Composition-Based Loop Architecture); ADR-002
 * (Unified Callback Registry); ADR-003 (Fiber-Based Suspension API); ADR-004
 * (Cooperative Cancellation System); ADR-006 (EINTR Retry and Global Error
 * Handler); ADR-007 (No Process-Wide Loop).
 *
 * Example:
 *
 *     $tick = $loop->repeat(1.0, static fn () => print "tick\n");
 *     $loop->delay(3.5, static fn () => $loop->cancel($tick));
 *     $loop->defer(static fn () => print "first, on the next tick\n");
 *     $loop->run(); // returns when no referenced callback is left, or on stop()
 *
 * @since 4.0.0
 */
interface EventLoop
{
    // ── Lifecycle ────────────────────────────────────────────────────────

    public function run(): void;

    public function stop(): void;

    public function isRunning(): bool;

    // ── Timers (modern API) ──────────────────────────────────────────────

    /**
     * @return string Callback identifier for cancel/enable/disable
     */
    public function delay(float $seconds, callable $callback): string;

    /** @return string Callback identifier */
    public function repeat(float $interval, callable $callback): string;

    // ── Timers (ReactPHP aliases) ────────────────────────────────────────

    /** Alias for delay(). @return string */
    public function addTimer(float $seconds, callable $callback): string;

    /** Alias for repeat(). @return string */
    public function addPeriodicTimer(float $interval, callable $callback): string;

    public function cancelTimer(string $timerId): void;

    // ── Immediate Callbacks ──────────────────────────────────────────────

    /**
     * Execute on next tick, before I/O poll.
     *
     * @return string Callback identifier
     */
    public function defer(callable $callback): string;

    /**
     * Execute as microtask within the current tick.
     * Fire-and-forget; no callback identifier returned.
     */
    public function queue(callable $callback): void;

    /** Alias for defer() without return — ReactPHP compat. */
    public function futureTick(callable $callback): void;

    // ── Streams (modern API returning IDs) ───────────────────────────────

    /**
     * @param resource $stream
     *
     * @return string Callback identifier
     */
    public function onReadable($stream, callable $callback): string;

    /**
     * @param resource $stream
     *
     * @return string Callback identifier
     */
    public function onWritable($stream, callable $callback): string;

    // ── Streams (ReactPHP aliases) ───────────────────────────────────────

    /** @param resource $stream */
    public function addReadStream($stream, callable $callback): void;

    /** @param resource $stream */
    public function addWriteStream($stream, callable $callback): void;

    /** @param resource $stream */
    public function removeReadStream($stream): void;

    /** @param resource $stream */
    public function removeWriteStream($stream): void;

    // ── Signals ──────────────────────────────────────────────────────────

    /** @return string Callback identifier */
    public function onSignal(int $signal, callable $callback): string;

    public function addSignal(int $signal, callable $callback): void;

    public function removeSignal(int $signal, callable $callback): void;

    // ── Unified Callback Management ──────────────────────────────────────

    /** Permanently remove any callback by identifier. */
    public function cancel(string $callbackId): void;

    /** Temporarily disable (pause without removal). */
    public function disable(string $callbackId): void;

    /** Re-enable a previously disabled callback. */
    public function enable(string $callbackId): void;

    /** Unreferenced callbacks don't keep the loop alive. */
    public function unreference(string $callbackId): void;

    /** Referenced callbacks keep the loop alive (default). */
    public function reference(string $callbackId): void;

    // ── Fiber Integration ────────────────────────────────────────────────

    /** @return Suspension<mixed> */
    public function createSuspension(): Suspension;

    // ── Error Handling ───────────────────────────────────────────────────

    /**
     * Global handler for uncaught callback exceptions.
     * Pass null to clear (exceptions will stop the loop).
     */
    public function setErrorHandler(?callable $handler): void;
}
