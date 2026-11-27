<?php

declare(strict_types=1);

namespace KaririCode\EventLoop;

use KaririCode\EventLoop\Adapter\AdapterFactory;
use KaririCode\EventLoop\Adapter\LoopBackend;
use KaririCode\EventLoop\Callback\CallbackRegistry;
use KaririCode\EventLoop\Callback\CallbackType;
use KaririCode\EventLoop\Contract\EventLoop;
use KaririCode\EventLoop\Contract\LoopAdapter;
use KaririCode\EventLoop\Fiber\Suspension;
use KaririCode\EventLoop\Signal\SignalWatcher;
use KaririCode\EventLoop\Stream\StreamWatcher;
use KaririCode\EventLoop\Timer\TimerScheduler;

/**
 * Central event loop driver — full modern API.
 *
 * Integrates six subsystems into a single EventLoop facade:
 *   - CallbackRegistry: unified enable/disable/reference for ALL watchers
 *   - TimerScheduler: O(log n) min-heap timers with lazy cancel
 *   - StreamWatcher: read/write I/O callback dispatch
 *   - SignalWatcher: pcntl signal handlers with graceful degradation
 *   - Suspension: Fiber-based suspend/resume for sync-style async
 *   - Microtask queue: within-tick immediate execution
 *
 * Exclusive features beyond Revolt and ReactPHP:
 *   - Swoole adapter (neither competitor has this)
 *   - CancellationToken/TimeoutCancellation at loop level
 *   - FiberLocal for per-fiber scoped storage
 *   - CallbackRegistry as composable first-class object
 *   - Global error handler with UncaughtThrowable propagation
 *
 * ARFA 1.3 compliance:
 *   P1 — Immutable value objects (TimerEntry, CallbackType)
 *   P2 — Reactive waits through Suspension (fibers) and cancellation listeners
 *   P3 — AdapterFactory adapts to runtime (Swoole → Native fallback)
 *   P4 — Business logic references EventLoop contract only
 *   P5 — Observability counters + CallbackRegistry introspection
 *
 * Preconditions: the backend's adapter and watchers must have been built
 * together (LoopBackend); without a backend, AdapterFactory picks one. Times
 * are in seconds; run() is not reentrant and returns once no referenced
 * callback is left or stop() is called; without an error handler, a
 * callback's exception leaves run().
 *
 * Thread-safety: one driver per process or worker, driven from one thread;
 * nothing makes it process-wide (Spec V4.3.3 §12, ADR-007).
 *
 * Side effects: run() blocks, waiting on the adapter and running callbacks
 * until nothing referenced is left or stop() is called; registration stores
 * watchers; a throwing callback goes to the error handler.
 *
 * References: ADR-001 (Composition-Based Loop Architecture); ADR-002
 * (Unified Callback Registry); ADR-006 (EINTR Retry and Global Error
 * Handler); ADR-007 (No Process-Wide Loop).
 *
 * Example:
 *
 *     use KaririCode\EventLoop\LoopDriver;
 *
 *     $loop = new LoopDriver(); // picks the best adapter, as LoopFactory::create() does
 *     $loop->setErrorHandler(static fn (\Throwable $error) => error_log($error->getMessage()));
 *     $loop->delay(0.5, static fn () => print "done\n");
 *     $loop->run();
 *
 * @since 4.0.0
 */
final class LoopDriver implements EventLoop
{
    private readonly LoopAdapter $adapter;
    private readonly TimerScheduler $timers;
    private readonly StreamWatcher $streams;
    private readonly SignalWatcher $signals;
    private readonly CallbackRegistry $registry;

    private bool $running = false;

    /** @var list<callable> Microtask queue — drained within current tick */
    private array $microtasks = [];

    private bool $drainingMicrotasks = false;

    private ?\Closure $errorHandler = null;

    /**
     * Maximum blocking time per tick (seconds).
     *
     * Keeps the loop responsive: wakes at least every 50 ms
     * to process timers, signals, and microtasks.
     */
    private const float TICK_TIMEOUT = 0.05;

    /** @var array<int, string> Stream resource ID → callback ID mapping */
    private array $readCallbackIds = [];

    /** @var array<int, string> Stream resource ID → callback ID mapping */
    private array $writeCallbackIds = [];

    /** @var array<string, array{original: callable, wrapped: callable, signal: int}> Callback ID → original/wrapped callbacks + signal */
    private array $signalCallbackMap = [];

    /**
     * @param LoopBackend|null $backend adapter and watchers built together;
     *                                  AdapterFactory::create() picks one when null
     */
    public function __construct(
        ?LoopBackend $backend = null,
        ?CallbackRegistry $registry = null,
    ) {
        $backend ??= AdapterFactory::create();
        $this->registry = $registry ?? new CallbackRegistry();
        $this->adapter = $backend->adapter;
        $this->timers = $backend->timers;
        $this->streams = $backend->streams;
        $this->signals = $backend->signals;
    }

    // ── Lifecycle ────────────────────────────────────────────────────────

    #[\Override]
    public function run(): void
    {
        $this->running = true;

        while ($this->running) {
            $this->drainMicrotasks();
            $this->adapter->tick(self::TICK_TIMEOUT);

            // Liveness is decided by the registry, not the adapter: an
            // unreferenced watcher keeps the adapter busy but must not keep
            // the loop alive (reference()/unreference() contract).
            if (!$this->registry->hasActiveWork() && $this->microtasks === []) {
                break;
            }
        }

        // Microtasks queued before stop() still run (they belong to the
        // callback that queued them, not to the next tick).
        $this->drainMicrotasks();
        $this->running = false;
    }

    #[\Override]
    public function stop(): void
    {
        $this->running = false;
    }

    #[\Override]
    public function isRunning(): bool
    {
        return $this->running;
    }

    // ── Timers ───────────────────────────────────────────────────────────

    #[\Override]
    public function delay(float $seconds, callable $callback): string
    {
        /** @var string|null $wrappedId assigned right after registration */
        $wrappedId = null;
        $wrapped = function () use ($callback, &$wrappedId): void {
            $this->invokeCallback($callback);
            if ($wrappedId !== null) {
                $this->registry->cancel($wrappedId);
            }
        };

        $timerId = $this->timers->addTimer($seconds, $wrapped);
        $entry = $this->registry->register(CallbackType::Delay, $callback, $timerId);
        $wrappedId = $entry->id;

        return $entry->id;
    }

    #[\Override]
    public function repeat(float $interval, callable $callback): string
    {
        $wrapped = fn() => $this->invokeCallback($callback);
        $timerId = $this->timers->addPeriodicTimer($interval, $wrapped);
        $entry = $this->registry->register(CallbackType::Repeat, $callback, $timerId);

        return $entry->id;
    }

    #[\Override]
    public function addTimer(float $seconds, callable $callback): string
    {
        return $this->delay($seconds, $callback);
    }

    #[\Override]
    public function addPeriodicTimer(float $interval, callable $callback): string
    {
        return $this->repeat($interval, $callback);
    }

    #[\Override]
    public function cancelTimer(string $timerId): void
    {
        $this->cancel($timerId);
    }

    // ── Immediate Callbacks ──────────────────────────────────────────────

    #[\Override]
    public function defer(callable $callback): string
    {
        $entry = $this->registry->register(CallbackType::Defer, $callback);

        $this->adapter->enqueueTick(function () use ($entry): void {
            if ($entry->enabled) {
                $this->invokeCallback($entry->callback);
            }
            $this->registry->cancel($entry->id);
        });

        return $entry->id;
    }

    #[\Override]
    public function queue(callable $callback): void
    {
        $this->microtasks[] = $callback;
    }

    #[\Override]
    public function futureTick(callable $callback): void
    {
        $this->defer($callback);
    }

    // ── Streams ──────────────────────────────────────────────────────────

    #[\Override]
    public function onReadable($stream, callable $callback): string
    {
        $wrapped = fn($s) => $this->invokeCallback($callback, $s);
        $this->streams->addRead($stream, $wrapped);

        $entry = $this->registry->register(CallbackType::Readable, $callback, $stream);
        $this->readCallbackIds[(int) $stream] = $entry->id;

        return $entry->id;
    }

    #[\Override]
    public function onWritable($stream, callable $callback): string
    {
        $wrapped = fn($s) => $this->invokeCallback($callback, $s);
        $this->streams->addWrite($stream, $wrapped);

        $entry = $this->registry->register(CallbackType::Writable, $callback, $stream);
        $this->writeCallbackIds[(int) $stream] = $entry->id;

        return $entry->id;
    }

    #[\Override]
    public function addReadStream($stream, callable $callback): void
    {
        $this->onReadable($stream, $callback);
    }

    #[\Override]
    public function addWriteStream($stream, callable $callback): void
    {
        $this->onWritable($stream, $callback);
    }

    #[\Override]
    public function removeReadStream($stream): void
    {
        $streamId = (int) $stream;
        $this->streams->removeRead($stream);

        if (isset($this->readCallbackIds[$streamId])) {
            $this->registry->cancel($this->readCallbackIds[$streamId]);
            unset($this->readCallbackIds[$streamId]);
        }
    }

    #[\Override]
    public function removeWriteStream($stream): void
    {
        $streamId = (int) $stream;
        $this->streams->removeWrite($stream);

        if (isset($this->writeCallbackIds[$streamId])) {
            $this->registry->cancel($this->writeCallbackIds[$streamId]);
            unset($this->writeCallbackIds[$streamId]);
        }
    }

    // ── Signals ──────────────────────────────────────────────────────────

    #[\Override]
    public function onSignal(int $signal, callable $callback): string
    {
        $wrapped = fn(int $signo) => $this->invokeCallback($callback, $signo);
        $this->signals->add($signal, $wrapped);

        $entry = $this->registry->register(CallbackType::Signal, $callback, $signal);

        // Store original callable + wrapped for reliable removeSignal() identity matching
        $this->signalCallbackMap[$entry->id] = [
            'original' => $callback,
            'wrapped' => $wrapped,
            'signal' => $signal,
        ];

        return $entry->id;
    }

    #[\Override]
    public function addSignal(int $signal, callable $callback): void
    {
        $this->onSignal($signal, $callback);
    }

    #[\Override]
    public function removeSignal(int $signal, callable $callback): void
    {
        // Legacy API: find entry by matching original callable identity
        foreach ($this->signalCallbackMap as $callbackId => $info) {
            if ($info['signal'] === $signal && $info['original'] === $callback) {
                $this->signals->remove($signal, $info['wrapped']);
                $this->registry->cancel($callbackId);
                unset($this->signalCallbackMap[$callbackId]);

                return;
            }
        }

        // Fallback: direct removal from SignalWatcher (untracked signal)
        $this->signals->remove($signal, $callback);
    }

    // ── Unified Callback Management ──────────────────────────────────────

    #[\Override]
    public function cancel(string $callbackId): void
    {
        if (!$this->registry->has($callbackId)) {
            return;
        }

        $entry = $this->registry->get($callbackId);

        // Clean up underlying subsystem
        match ($entry->type) {
            CallbackType::Delay, CallbackType::Repeat => $this->timers->cancel((string) $entry->value),
            CallbackType::Readable => $this->removeReadByCallbackId($callbackId),
            CallbackType::Writable => $this->removeWriteByCallbackId($callbackId),
            CallbackType::Signal => $this->removeSignalByCallbackId($callbackId),
            default => null,
        };

        $this->registry->cancel($callbackId);
    }

    #[\Override]
    public function disable(string $callbackId): void
    {
        $this->registry->disable($callbackId);
    }

    #[\Override]
    public function enable(string $callbackId): void
    {
        $this->registry->enable($callbackId);
    }

    #[\Override]
    public function unreference(string $callbackId): void
    {
        $this->registry->unreference($callbackId);
    }

    #[\Override]
    public function reference(string $callbackId): void
    {
        $this->registry->reference($callbackId);
    }

    // ── Fiber Integration ────────────────────────────────────────────────

    #[\Override]
    public function createSuspension(): Suspension
    {
        return new Suspension(
            runLoop: $this->run(...),
            stopLoop: $this->stop(...),
        );
    }

    // ── Error Handling ───────────────────────────────────────────────────

    #[\Override]
    public function setErrorHandler(?callable $handler): void
    {
        $this->errorHandler = $handler !== null ? $handler(...) : null;
    }

    // ── Observability ────────────────────────────────────────────────────

    // ── Internal ─────────────────────────────────────────────────────────

    private function invokeCallback(callable $callback, mixed ...$args): void
    {
        try {
            $callback(...$args);
        } catch (\Throwable $e) {
            if ($this->errorHandler !== null) {
                ($this->errorHandler)($e);
            } else {
                throw $e;
            }
        } finally {
            // Microtask semantics: run right after the current callback returns.
            $this->drainMicrotasks();
        }
    }

    private function drainMicrotasks(): void
    {
        if ($this->drainingMicrotasks) {
            return; // Re-entrant call from a microtask: the outer drain picks it up
        }

        $this->drainingMicrotasks = true;

        try {
            while ($this->microtasks !== []) {
                $queue = $this->microtasks;
                $this->microtasks = [];

                foreach ($queue as $callback) {
                    $this->invokeCallback($callback);
                }
            }
        } finally {
            $this->drainingMicrotasks = false;
        }
    }

    private function removeReadByCallbackId(string $callbackId): void
    {
        foreach ($this->readCallbackIds as $streamId => $id) {
            if ($id === $callbackId) {
                // Find the stream resource — it may already be closed
                unset($this->readCallbackIds[$streamId]);
                break;
            }
        }
    }

    private function removeWriteByCallbackId(string $callbackId): void
    {
        foreach ($this->writeCallbackIds as $streamId => $id) {
            if ($id === $callbackId) {
                unset($this->writeCallbackIds[$streamId]);
                break;
            }
        }
    }

    private function removeSignalByCallbackId(string $callbackId): void
    {
        if (isset($this->signalCallbackMap[$callbackId])) {
            $info = $this->signalCallbackMap[$callbackId];
            $this->signals->remove($info['signal'], $info['wrapped']);
            unset($this->signalCallbackMap[$callbackId]);
        }
    }

    /** @psalm-suppress PropertyNotSetInConstructor virtual: computed by its get hook, nothing is stored */
    public int $activeSignalCount {
        get => $this->signals->count();
    }

    /** @psalm-suppress PropertyNotSetInConstructor virtual: computed by its get hook, nothing is stored */
    public int $activeStreamCount {
        get => $this->streams->count();
    }

    /** @psalm-suppress PropertyNotSetInConstructor virtual: computed by its get hook, nothing is stored */
    public int $activeTimerCount {
        get => $this->timers->count();
    }

    /** @psalm-suppress PropertyNotSetInConstructor virtual: computed by its get hook, nothing is stored */
    public string $adapterName {
        get => $this->adapter->name;
    }

    /** @psalm-suppress PropertyNotSetInConstructor virtual: computed by its get hook, nothing is stored */
    public CallbackRegistry $callbackRegistry {
        get => $this->registry;
    }
}
