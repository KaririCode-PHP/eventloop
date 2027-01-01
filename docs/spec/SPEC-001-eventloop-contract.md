# SPEC-001 — Event Loop Contract

**Version:** 6.x
**Date:** 2026-12-28
**Status:** Normative
**Implements:** ARFA 1.3 P4 (Protocol Agnosticism); ADR-001 to ADR-004,
ADR-006 to ADR-008, ADR-010 to ADR-013

This specification replaces SPEC-001 to SPEC-005 of the 4.1 line. The key
words MUST, MUST NOT, SHOULD and MAY are used as in RFC 2119.

## 1. Scope

kariricode/eventloop runs callbacks on one thread when their time comes:
one-shot and periodic timers, stream readiness, POSIX signals, deferred
callbacks and microtasks. Fibers wait on it through suspensions, and
operations stop cooperatively through cancellation tokens. Application code
MUST depend on the `EventLoop` contract (§3), never on `LoopDriver` or an
adapter.

## 2. Types

| Namespace | Type | Role |
|---|---|---|
| `Contract` | `EventLoop` | The loop's public API (§3–§9) |
| `Contract` | `LoopAdapter` | The I/O backend SPI (§12) |
| (root) | `LoopDriver` | The `EventLoop` implementation |
| (root) | `LoopFactory` | `create()`: a `LoopDriver` on the native adapter |
| `Core\Adapter` | `LoopBackend` | An adapter with the watchers it drives |
| `Core\Adapter` | `NativeAdapter` | The adapter on `stream_select()` and `usleep()` |
| `Core\Timer` | `TimerScheduler` | Timers on the monotonic clock, in due order |
| `Core\Timer` | `TimerEntry` | One scheduled firing (internal) |
| `Core\Stream` | `StreamWatcher` | Readable and writable watchers, keyed by callback id |
| `Core\Signal` | `SignalWatcher` | Signal watchers, dispatched on the loop |
| `Core\Callback` | `CallbackRegistry` | Every callback and its two flags (internal) |
| `Core\Callback` | `CallbackEntry` | One registered callback (internal) |
| `Core\Callback` | `CallbackType` | What triggers a callback; prefixes its id |
| `Core\Fiber` | `Suspension` | A single-use wait (§10) |
| `Core\Fiber` | `FiberLocal` | A value per fiber (§10.4) |
| `Core\Cancellation` | `CancellationSource` | Cancels its token (§11) |
| `Core\Cancellation` | `CancellationToken` | What operations check and subscribe to |
| `Core\Cancellation` | `CompositeCancellation` | Cancelled when any of its tokens is |
| `Core\Cancellation` | `TimeoutCancellation` | Cancelled when a time runs out |
| `Integration` | `LoopMetricsBridge` | An `EventLoop` decorator that writes metrics (§13) |
| `Exception` | `EventLoopCode` | The EL codes 2000–2499 (§14) |
| `Exception` | `LoopMisuseException` | The interface of 2000–2004, 2100 and 2450 (Configuration) |
| `Exception` | `CancelledException` | The interface of 2400–2401 (Runtime) |
| `Exception` | `UnsupportedSignalException` | The interface of 2300–2301 (Configuration) |
| `Exception` | `SuspensionResumedTwiceException`, `SuspensionReusedException`, `MainSuspendedWhileRunningException`, `LoopEndedWhileSuspendedException`, `RunWhileRunningException`, `InvalidDelayException`, `CompositeTooSmallException` | Configuration family, one per code (§14) |
| `Exception` | `UnknownCallbackException` | NotFound family |
| `Exception` | `InvalidStreamException` | Configuration family |
| `Exception` | `SignalsUnavailableException`, `SignalNotCatchableException` | Configuration family |
| `Exception` | `OperationCancelledException`, `OperationTimedOutException` | Runtime family |

The public API is every type and member not marked `@internal`.

## 3. Lifecycle

- `run()` MUST throw `RunWhileRunningException` 2004 when the loop is already
  running; it is not reentrant. After `stop()` the loop is running until `run()`
  has returned.
- Each iteration of `run()` drains the microtasks, runs one adapter tick
  (§9) with a wait of at most 50 ms, and cancels the callbacks of streams that
  were closed. `run()` returns when no callback is both enabled
  and referenced and no microtask is queued, or after `stop()`.
- With nothing registered, `run()` MUST return without waiting.
- Microtasks queued before `run()` returns MUST run before it returns.
- `stop()` ends `run()` once the current tick is over; the rest of that tick
  still runs, but MUST NOT wait any more. Called when the loop is not running, it
  does nothing.
- `isRunning()` is true from the start of `run()` until it returns.

## 4. Timers

- `delay($seconds, $callback)` runs `$callback` once, `$seconds` from now;
  `repeat($interval, $callback)` runs it every `$interval` seconds until it
  is cancelled. Both MUST refuse a negative, infinite or NAN time with
  `InvalidDelayException` 2100 and leave nothing registered.
- Times are measured on the monotonic clock (`hrtime()`); a change of the
  wall clock MUST NOT move a timer.
- A finite time has no upper limit, and a timer that is far away MUST NOT hold
  back the others.
- Timers fire in due order and, for the same due time, in the order they
  were scheduled. A periodic timer fires at most once per tick; with
  interval 0 it fires once per tick.
- A delay MUST be unregistered before its callback runs: `cancel()` of its
  own id inside the callback is a no-op.
- `cancel()` MUST let go of the callback of a timer at once, not when the timer
  would have been due.
- Timer callbacks receive no arguments.

## 5. Deferred callbacks and microtasks

- `defer($callback)` runs `$callback` once on the next tick, before the wait
  for I/O. Callbacks deferred while deferred callbacks run wait for the next
  tick; a tick that has deferred callbacks queued when it reaches its wait
  MUST NOT wait for I/O (§9).
- `queue($callback)` queues a microtask: it runs right after the callback
  that queued it returns (or throws), before anything else; microtasks a
  microtask queues run in the same drain. A microtask has no id and cannot
  be cancelled.
- A deferred callback disabled after it was queued MUST NOT run; enabling
  it queues it again for the next tick.

## 6. Streams

- `onReadable($stream, $callback)` and `onWritable($stream, $callback)` run
  `$callback($stream)` each time the stream can be read or written without
  blocking. Both MUST refuse a value that is not an open stream resource
  with `InvalidStreamException` 2200 and leave nothing registered.
- Several callbacks MAY watch one stream; each has its own id.
- A stream that is closed has its callbacks cancelled at the end of the tick in
  which the loop sees it closed, the disabled ones too. A callback is never
  called with a closed stream.
- `enable()` of a stream callback whose stream was closed while it was
  disabled MUST throw `InvalidStreamException` 2200 until that tick, and
  `UnknownCallbackException` 2050 after it.
- Within one tick, readable callbacks run before writable ones.
- The native adapter cannot watch a stream without a descriptor, nor one whose
  descriptor is numbered at or above FD_SETSIZE (1024 on most builds) — a
  `stream_select()` limit (ADR-010). `onReadable()`, `onWritable()` and
  `enable()` MUST refuse such a stream with `InvalidStreamException` 2200; the
  streams already watched are still served.

## 7. Signals

- `onSignal($signal, $callback)` runs `$callback($signal)` on the loop, after
  the process receives `$signal`, never inside the pcntl handler. A signal
  received several times before the loop dispatches it runs its callbacks
  once.
- It MUST refuse every signal without ext-pcntl (`SignalsUnavailableException`
  2300), and SIGKILL, SIGSTOP and numbers outside the platform's range with
  `SignalNotCatchableException` 2301, leaving nothing registered.
- The first callback for a signal installs the loop's handler; when the last
  one is cancelled or disabled, the handler that was there before is put
  back. Asynchronous signals are never turned on.
- Signal handlers are process-wide: one loop per process watches signals
  (ADR-007).

## 8. Callback ids and their management

- Every registration returns an id `{type}_{n}`, where `type` is a
  `CallbackType` value (`delay`, `repeat`, `defer`, `readable`, `writable`,
  `signal`) and `n` counts the loop's registrations from 1.
- A callback is enabled and referenced when registered. The loop is alive
  while at least one callback is both.

  | Operation | Effect | Unknown id |
  |---|---|---|
  | `cancel($id)` | Removes the callback for good | ignored |
  | `disable($id)` | Takes it off its watcher; it neither runs nor keeps the loop alive | ignored |
  | `enable($id)` | Puts it back; a delay starts its full delay again | `UnknownCallbackException` 2050 |
  | `unreference($id)` | It still runs but does not keep the loop alive | ignored |
  | `reference($id)` | It keeps the loop alive again (the default) | `UnknownCallbackException` 2050 |

- One-shot callbacks (delay, defer) are unregistered before they run, and
  stream callbacks when their stream is closed (§6); that is why the
  operations that release a callback ignore an unknown id.

## 9. One tick

The native adapter's `tick($maxWait)` runs, in this order:

1. the callbacks deferred before the tick began;
2. the timers due now;
3. the pending signals;
4. a wait of `0` when deferred callbacks are queued, otherwise of at most
   the time to the next timer and at most `$maxWait`; no wait when no timer,
   stream or signal is watched. With streams watched the wait is
   `stream_select()`, otherwise `usleep()`, which a signal ends early. A wait
   of `0` without a stream calls neither;
5. the pending signals again.

A wait of `0` does not give the processor away. Until 6.1.0 it called
`usleep(0)`, which the kernel rounds up: a loop that only runs deferred
callbacks made 14,000 ticks a second at 28 % of a core. Without the call it makes
about 270,000 at 100 % (PHP 8.4.29, OPcache, Linux; median of three runs). Queued
work is work to do, and a loop with a stream watched never slept there. A callback
that always defers itself therefore keeps a core busy; `repeat()` and `delay()` are
the way to poll.

`stream_select()` runs under a scoped error handler instead of `@`; an
interrupted select ends the wait and is not retried (ADR-006). A select that
fails without a signal, or that leaves a watched stream out, MUST NOT be taken for
an interrupted one: PHP does either when a filter was added to the stream or its
descriptor was closed. The tick serves the streams that are ready, and then it, and
so `run()`, throws `InvalidStreamException` 2200. Its `$callbackIds` MUST name every
callback of the streams that can no longer be watched, and the caller cancels them
before the next `run()`.

An exception of a callback leaves the tick (§14) and MUST NOT lose another
callback: the deferred callbacks it kept from running stay queued ahead of
newer ones, the timers stay due, the signal callbacks receive their signal in
the next tick, and a ready stream is reported again. A periodic timer that
threw fires again after its interval. A stream callback that threw comes last in
its direction from then on, and the next dispatch begins with the other direction,
so one that always throws MUST NOT keep another from running.

## 10. Fibers

### 10.1 Suspension

`createSuspension()` returns a new single-use `Suspension`.

| Called in | `suspend()` | `resume($value)` / `throw($e)` |
|---|---|---|
| a fiber | parks the fiber | continues the fiber at once, inside the caller |
| {main} | runs the loop until resumed | stops the loop; `suspend()` returns or throws |

When an exception of a callback ends the run inside `suspend()`, it leaves
`suspend()`, and a later `resume()` or `throw()` does not stop the loop.

### 10.2 States

`waiting → suspended → settled → delivered`, or `waiting → settled →
delivered` when `resume()` or `throw()` comes first; `suspend()` then returns
or throws at once.

### 10.3 Misuse

| Situation | Code |
|---|---|
| `resume()` or `throw()` on a settled suspension | 2000 |
| `suspend()` on a suspension that is suspended or was used | 2001 |
| `suspend()` called directly by a loop callback, in {main} or in the fiber that runs the loop | 2002 |
| the loop stops before a {main} suspension is settled | 2003 |

### 10.4 FiberLocal

`new FiberLocal($initializer = null)` keeps one value per fiber, and one for
{main}. `current()` returns it, calling the initializer on first access in
that fiber; `assign()` replaces it; `isInitialized()` tells whether it is
set; `clear()` forgets it. Values are held in a `WeakMap` keyed by fiber and
go when the fiber does; the value of {main} stays until `clear()`.

## 11. Cancellation

- `CancellationSource::cancel($reason = '')` cancels its token with
  `OperationCancelledException` 2400, whose `$reason` is the reason given. `CancellationToken` offers `isCancelled()`,
  `throwIfCancelled()`, `onCancel($listener)` (returns a subscription id; runs
  at once if already cancelled) and `unsubscribe($id)`.
- The first cancellation wins. Cancelling runs every listener, in
  subscription order, even when one throws, then rethrows the first
  throwable.
- `new CompositeCancellation(...$tokens)` needs at least two tokens
  (`CompositeTooSmallException` 2450); its token is cancelled with the exception of
  the first source token cancelled, at once if one already is. `dispose()`
  unsubscribes from the sources.
- `new TimeoutCancellation($loop, $seconds)` cancels its token with
  `OperationTimedOutException` 2401 when the time runs out. Its timer is
  unreferenced, so it never keeps `run()` alive; `dispose()` cancels the
  timer and leaves the token as it is.

## 12. Adapter SPI

A `LoopAdapter` has a `$name`, a `tick(float $maxWait): void` that runs one
tick as in §9, exceptions included, and `enqueueTick(callable)`, which queues
a callback for the next tick. `LoopBackend` pairs an adapter with the `TimerScheduler`,
`StreamWatcher` and `SignalWatcher` it drives; `new LoopDriver($backend)`
registers callbacks on those same watchers. `LoopBackend::native()` builds
the native adapter. Other adapters belong in their own packages (ADR-010).

## 13. Metrics

`new LoopMetricsBridge($loop, $metrics)` forwards the 17 contract methods to
`$loop` and writes to a kariricode/async-primitives `MetricsCollector`:

| Metric | Type | Value |
|---|---|---|
| `eventloop.timer.active` | gauge | delays and repeats registered through the bridge and not yet run or cancelled |
| `eventloop.stream.active` | gauge | stream callbacks registered through the bridge |
| `eventloop.signal.active` | gauge | signal callbacks registered through the bridge |
| `eventloop.callback.registered` | counter | registrations |
| `eventloop.run.started` | counter | `run()` calls |

## 14. Exceptions

Every exception implements one kariricode/contract family and extends the
matching kariricode/exception base; its code is an `EventLoopCode` case
from block 2000–2499 (prefix EL). The table of codes is ADR-008's. Each code
MUST have one final class whose private constructor fixes it, and each rule
one named constructor whose message names the rule, never an id or a value
the caller gave; what varies is typed data on the failure (ADR-013,
`ExceptionShapeTest`, `ExceptionCatalogueTest`). `LoopMisuseException`,
`CancelledException` and `UnsupportedSignalException` are the interfaces of
their blocks. Without
an error handler (`handleErrorsWith()`), an exception thrown by a callback
leaves `run()`; with one, the handler receives it and the loop goes on, and
an exception the handler throws leaves `run()`. After an exception left it,
`run()` MAY be called again: it goes on with the callbacks still registered and
returns when none is left (§3).

## 15. Process model

One loop per process or worker, driven from one thread and passed
explicitly; there is no process-wide loop (ADR-007). None of the types is
safe to share between threads.
