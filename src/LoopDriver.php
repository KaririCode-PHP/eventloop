<?php

declare(strict_types=1);

namespace KaririCode\EventLoop;

use KaririCode\EventLoop\Contract\EventLoop;
use KaririCode\EventLoop\Contract\LoopAdapter;
use KaririCode\EventLoop\Core\Adapter\LoopBackend;
use KaririCode\EventLoop\Core\Callback\CallbackEntry;
use KaririCode\EventLoop\Core\Callback\CallbackRegistry;
use KaririCode\EventLoop\Core\Callback\CallbackType;
use KaririCode\EventLoop\Core\Fiber\FiberLocal;
use KaririCode\EventLoop\Core\Fiber\Suspension;
use KaririCode\EventLoop\Core\Signal\SignalWatcher;
use KaririCode\EventLoop\Core\Stream\StreamWatcher;
use KaririCode\EventLoop\Core\Timer\TimerScheduler;
use KaririCode\EventLoop\Exception\RunWhileRunningException;

/**
 * Lets one process wait for many timers, streams and signals at once and
 * runs each callback when its moment comes. It is a callback registry over a
 * timer scheduler, stream and signal watchers and an adapter that waits for I/O. Every registration is
 * an entry in the registry; arming puts it on its watcher, disarming takes
 * it off, so disable() stops a callback from running at all and enable()
 * puts it back (a delay with its full delay again). run() ticks the adapter
 * until no entry is both enabled and referenced.
 *
 * ARFA 1.3: P2 (waits through suspensions and cancellation listeners), P4
 * (application code depends on the EventLoop contract only).
 *
 * Preconditions: times are in seconds, finite and 0 or more. run() is not
 * reentrant: a callback that calls it gets LoopMisuseException 2004, also
 * after stop(), until run() has returned. It returns once no referenced,
 * enabled callback is left or stop() is called. Without an
 * error handler a callback's exception leaves run(); microtasks queued
 * before it still run, and the next run() goes on with the callbacks that
 * were due. A stream that is closed has its callbacks cancelled at the
 * next tick, the disabled ones too. cancel(), disable() and unreference()
 * ignore an unknown id; enable() and reference() throw
 * UnknownCallbackException (2050) for one.
 *
 * Thread-safety: one driver per process or worker, driven from one thread;
 * nothing makes it process-wide (KaririCode Specification 4.8.1 §12,
 * ADR-007).
 *
 * Side effects: run() blocks, waiting on the adapter and running callbacks
 * until nothing referenced is left or stop() is called; signal watchers
 * install process-wide pcntl handlers; a throwing callback goes to the error
 * handler.
 *
 * Example:
 *
 * ```php
 * use KaririCode\EventLoop\LoopDriver;
 *
 * $loop = new LoopDriver();   // the native adapter, on stream_select()
 * $failures = [];
 * $loop->handleErrorsWith(static function (Throwable $error) use (&$failures): void {
 *     $failures[] = $error->getMessage();
 * });
 * $loop->defer(static fn () => throw new RuntimeException('mail server down'));
 * $loop->delay(0.01, static fn () => null);
 * $loop->run();   // one failing callback does not stop the others
 *
 * assert($failures === ['mail server down'] && $loop->activeTimerCount === 0);
 * ```
 *
 * References: ADR-001 (Composition-Based Loop Architecture); ADR-002
 * (Unified Callback Registry); ADR-003 (Fiber-Based Suspension API); ADR-006
 * (Signals, EINTR and the Error Handler); ADR-007 (No Process-Wide Loop);
 * ADR-010 (The Native Adapter Only); ADR-011 (One Name per Operation).
 *
 * @see https://github.com/revoltphp/event-loop
 *
 * @since 4.0.0
 *
 * @api
 */
final class LoopDriver implements EventLoop
{
    /**
     * Longest wait of one tick, in seconds. Timers, streams and signals end
     * a wait earlier; the limit bounds how late a signal that arrives just
     * before the wait starts is seen.
     */
    private const float TICK_TIMEOUT = 0.05;

    private readonly LoopAdapter $adapter;
    private readonly TimerScheduler $timers;
    private readonly StreamWatcher $streams;
    private readonly SignalWatcher $signals;
    private readonly CallbackRegistry $registry;

    private bool $running = false;

    /** Whether stop() was called since run() began */
    private bool $stopped = false;

    /** Has a value in the fiber, or in {main}, that run() was called in, until it returns */
    private readonly FiberLocal $loopRunsHere;

    /**
     * First in, first out without renumbering on each dequeue (KC-PERF-003).
     *
     * @var \SplQueue<\Closure(): mixed>
     */
    private readonly \SplQueue $microtasks;

    private bool $drainingMicrotasks = false;

    private ?\Closure $errorHandler = null;

    /** @var array<string, float> Delay or interval of each timer callback */
    private array $seconds = [];

    /** @var array<string, resource|closed-resource> Stream of each stream callback */
    private array $streamOf = [];

    /** @var array<string, int> Signal of each signal callback */
    private array $signalOf = [];

    /** @var array<string, string> Scheduler timer of each armed delay or repeat */
    private array $timerOf = [];

    /** @var array<string, int> Activation of each armed defer; a tick queued by an older one is skipped */
    private array $deferral = [];

    private int $activations = 0;

    /**
     * @param LoopBackend|null $backend adapter and watchers built together; LoopBackend::native() when null
     */
    public function __construct(?LoopBackend $backend = null)
    {
        $backend ??= LoopBackend::native();
        $this->adapter = $backend->adapter;
        $this->timers = $backend->timers;
        $this->streams = $backend->streams;
        $this->signals = $backend->signals;
        $this->registry = new CallbackRegistry();
        $this->loopRunsHere = new FiberLocal();
        $this->microtasks = new \SplQueue();
    }

    // ── Lifecycle ────────────────────────────────────────────────────────

    #[\Override]
    public function run(): void
    {
        if ($this->running) {
            throw RunWhileRunningException::notReentrant();
        }

        $this->running = true;
        $this->loopRunsHere->assign(true);

        try {
            do {
                $this->drainMicrotasks();
                $this->adapter->tick($this->stopped ? 0.0 : self::TICK_TIMEOUT); // a microtask may have called stop()
                $this->cancelClosedStreams();
                // An unreferenced or disabled callback keeps the adapter busy, not the loop alive
            } while (!$this->stopped && ($this->registry->hasActiveWork() || !$this->microtasks->isEmpty()));
            // Every callback drains the microtasks it queued (invoke()), so none is left here
        } finally {
            $this->running = false;
            $this->stopped = false;
            $this->loopRunsHere->clear();
        }
    }

    #[\Override]
    public function stop(): void
    {
        if ($this->running && !$this->stopped) {
            $this->stopped = true;
            $this->adapter->enqueueTick(static fn(): null => null); // queued work ends the wait of the current tick
        }
    }

    #[\Override]
    public function isRunning(): bool
    {
        return $this->running;
    }

    // ── Registration ─────────────────────────────────────────────────────

    #[\Override]
    public function delay(float $seconds, callable $callback): string
    {
        $entry = $this->registry->register(CallbackType::Delay, $callback);
        $this->seconds[$entry->id] = $seconds;

        return $this->armNew($entry);
    }

    #[\Override]
    public function repeat(float $interval, callable $callback): string
    {
        $entry = $this->registry->register(CallbackType::Repeat, $callback);
        $this->seconds[$entry->id] = $interval;

        return $this->armNew($entry);
    }

    #[\Override]
    public function defer(callable $callback): string
    {
        return $this->armNew($this->registry->register(CallbackType::Defer, $callback));
    }

    #[\Override]
    public function queue(callable $callback): void
    {
        $this->microtasks->enqueue($callback(...));
    }

    #[\Override]
    public function onReadable($stream, callable $callback): string
    {
        $entry = $this->registry->register(CallbackType::Readable, $callback);
        $this->streamOf[$entry->id] = $stream;

        return $this->armNew($entry);
    }

    #[\Override]
    public function onWritable($stream, callable $callback): string
    {
        $entry = $this->registry->register(CallbackType::Writable, $callback);
        $this->streamOf[$entry->id] = $stream;

        return $this->armNew($entry);
    }

    #[\Override]
    public function onSignal(int $signal, callable $callback): string
    {
        $entry = $this->registry->register(CallbackType::Signal, $callback);
        $this->signalOf[$entry->id] = $signal;

        return $this->armNew($entry);
    }

    // ── Callback management ──────────────────────────────────────────────

    #[\Override]
    public function cancel(string $callbackId): void
    {
        if ($this->registry->has($callbackId)) {
            $this->disarm($this->registry->get($callbackId));
            $this->forget($callbackId);
        }
    }

    #[\Override]
    public function disable(string $callbackId): void
    {
        if (!$this->registry->has($callbackId)) {
            return; // it ran, was cancelled or lost its stream
        }

        $entry = $this->registry->get($callbackId);

        if ($entry->enabled) {
            $this->disarm($entry);
            $this->registry->disable($callbackId);
        }
    }

    #[\Override]
    public function enable(string $callbackId): void
    {
        $entry = $this->registry->get($callbackId);

        if ($entry->enabled) {
            return;
        }

        $this->arm($entry); // a stream closed meanwhile throws, and the callback stays disabled
        $this->registry->enable($callbackId);
    }

    #[\Override]
    public function unreference(string $callbackId): void
    {
        if ($this->registry->has($callbackId)) {
            $this->registry->unreference($callbackId);
        }
    }

    #[\Override]
    public function reference(string $callbackId): void
    {
        $this->registry->reference($callbackId);
    }

    #[\Override]
    public function createSuspension(): Suspension
    {
        return new Suspension(runLoop: $this->run(...), stopLoop: $this->stop(...), loopIsRunning: $this->isRunning(...), loopRunsHere: $this->loopRunsHere);
    }

    #[\Override]
    public function handleErrorsWith(?callable $handler): void
    {
        $this->errorHandler = $handler === null ? null : $handler(...);
    }

    // ── Internal ─────────────────────────────────────────────────────────

    private function armNew(CallbackEntry $entry): string
    {
        try {
            $this->arm($entry);
        } catch (\Throwable $refused) {
            $this->forget($entry->id); // an invalid delay, stream or signal leaves nothing behind

            throw $refused;
        }

        return $entry->id;
    }

    /** Put the callback on its watcher. */
    private function arm(CallbackEntry $entry): void
    {
        $id = $entry->id;
        $callback = $entry->callback;

        switch ($entry->type) {
            case CallbackType::Delay:
                $this->timerOf[$id] = $this->timers->addTimer($this->seconds[$id], fn() => $this->fireOnce($id, $callback));
                break;
            case CallbackType::Repeat:
                $this->timerOf[$id] = $this->timers->addPeriodicTimer($this->seconds[$id], fn() => $this->invoke($callback));
                break;
            case CallbackType::Defer:
                $this->adapter->enqueueTick($this->deferred($id, $callback));
                break;
            case CallbackType::Readable:
                $this->streams->addRead(stream: $this->streamOf[$id], key: $id, callback: fn(mixed $stream) => $this->invoke($callback, $stream));
                break;
            case CallbackType::Writable:
                $this->streams->addWrite(stream: $this->streamOf[$id], key: $id, callback: fn(mixed $stream) => $this->invoke($callback, $stream));
                break;
            case CallbackType::Signal:
                $this->signals->add(signal: $this->signalOf[$id], key: $id, callback: fn(int $signal) => $this->invoke($callback, $signal));
                break;
        }
    }

    /** Take the callback off its watcher; it stays registered. */
    private function disarm(CallbackEntry $entry): void
    {
        $id = $entry->id;

        if (isset($this->timerOf[$id])) {
            $this->timers->cancel($this->timerOf[$id]);
            unset($this->timerOf[$id]);
        }

        unset($this->deferral[$id]);
        $this->streams->remove($id);
        $this->signals->remove($id);
    }

    private function forget(string $callbackId): void
    {
        $this->registry->remove($callbackId);
        unset($this->seconds[$callbackId], $this->streamOf[$callbackId], $this->signalOf[$callbackId], $this->timerOf[$callbackId], $this->deferral[$callbackId]);
    }

    private function fireOnce(string $callbackId, \Closure $callback): void
    {
        $this->forget($callbackId); // unregistered before it runs: cancel() inside it is a no-op
        $this->invoke($callback);
    }

    /**
     * The tick callback of one activation of a defer.
     *
     * @return \Closure(): void
     */
    private function deferred(string $callbackId, \Closure $callback): \Closure
    {
        $activation = ++$this->activations;
        $this->deferral[$callbackId] = $activation;

        return function () use ($callbackId, $callback, $activation): void {
            // Disabled or cancelled since it was queued: a later enable() queued a new one
            if (($this->deferral[$callbackId] ?? null) === $activation) {
                $this->fireOnce($callbackId, $callback);
            }
        };
    }

    /** The disabled ones too: nothing else would ever remove them. */
    private function cancelClosedStreams(): void
    {
        foreach ($this->streamOf as $callbackId => $stream) {
            if (!\is_resource($stream)) {
                $this->cancel($callbackId);
            }
        }
    }

    private function invoke(\Closure $callback, mixed ...$arguments): void
    {
        try {
            $callback(...$arguments);
        } catch (\Throwable $error) {
            if ($this->errorHandler === null) {
                throw $error;
            }

            ($this->errorHandler)($error);
        } finally {
            // Microtask semantics: they run right after the callback that queued them
            $this->drainMicrotasks();
        }
    }

    private function drainMicrotasks(): void
    {
        if ($this->drainingMicrotasks) {
            return; // queued by a microtask: the drain in progress picks it up
        }

        $this->drainingMicrotasks = true;

        try {
            // One at a time, so the ones after a microtask that throws stay queued
            while (!$this->microtasks->isEmpty()) {
                $this->invoke($this->microtasks->dequeue());
            }
        } finally {
            $this->drainingMicrotasks = false;
        }
    }

    /** @psalm-suppress PropertyNotSetInConstructor Psalm takes a property with only a get hook for a stored one (E-077) */
    public int $activeSignalCount {
        get => $this->signals->count();
    }

    /** @psalm-suppress PropertyNotSetInConstructor Psalm takes a property with only a get hook for a stored one (E-077) */
    public int $activeStreamCount {
        get => $this->streams->count();
    }

    /** @psalm-suppress PropertyNotSetInConstructor Psalm takes a property with only a get hook for a stored one (E-077) */
    public int $activeTimerCount {
        get => $this->timers->count();
    }

    /** @psalm-suppress PropertyNotSetInConstructor Psalm takes a property with only a get hook for a stored one (E-077) */
    public string $adapterName {
        get => $this->adapter->name;
    }
}
