# SPEC-001: EventLoop Contract

**Version:** 4.1.0
**Date:** 2026-03-01
**Status:** Normative
**Implements:** ARFA 1.3 P4 (Protocol Agnosticism)

## 1. Overview

The `EventLoop` contract defines the public API for non-blocking I/O multiplexing. All application code MUST depend on this contract, never on concrete implementations.

## 2. Method Groups

### 2.1 Lifecycle

| Method | Behavior |
|--------|----------|
| `run()` | Blocks until `stop()` is called or no active work remains. Re-entrant from `{main}` via `Suspension`. |
| `stop()` | Signals the loop to exit after the current tick completes. Idempotent. |
| `isRunning()` | Returns `true` between `run()` entry and exit. |

**INV-001:** `run()` MUST drain microtasks before each tick.
**INV-002:** The loop MUST terminate when `hasActiveWork()` returns `false` and no microtasks are pending.

### 2.2 Timers

| Method | Returns | Alias |
|--------|---------|-------|
| `delay(float $seconds, callable $callback)` | `string` callback ID | Primary |
| `repeat(float $interval, callable $callback)` | `string` callback ID | Primary |
| `addTimer(float, callable)` | `string` | Alias → `delay()` |
| `addPeriodicTimer(float, callable)` | `string` | Alias → `repeat()` |
| `cancelTimer(string $timerId)` | `void` | Alias → `cancel()` |

**INV-003:** `delay()` callbacks MUST fire exactly once, then self-cancel from the registry.
**INV-004:** `repeat()` callbacks MUST fire at each interval until explicitly cancelled.
**INV-005:** Timer resolution is subject to tick granularity (default 50 ms). Sub-millisecond precision is not guaranteed.

### 2.3 Immediate Callbacks

| Method | Returns | Semantics |
|--------|---------|-----------|
| `defer(callable)` | `string` callback ID | Executes before I/O poll on next tick |
| `queue(callable)` | `void` | Executes as microtask within current tick |
| `futureTick(callable)` | `void` | Alias → `defer()` (ReactPHP compat) |

**INV-006:** `defer()` callbacks MUST execute before any I/O poll in the next tick.
**INV-007:** `queue()` callbacks MUST execute before the next `adapter.tick()` call.
**INV-008:** `defer()` callbacks are one-shot — they self-cancel after execution.

### 2.4 Streams

| Method | Returns | Semantics |
|--------|---------|-----------|
| `onReadable($stream, callable)` | `string` callback ID | Fires when data is available |
| `onWritable($stream, callable)` | `string` callback ID | Fires when buffer space is available |
| `addReadStream($stream, callable)` | `void` | Alias → `onReadable()` |
| `addWriteStream($stream, callable)` | `void` | Alias → `onWritable()` |
| `removeReadStream($stream)` | `void` | Cancels by resource handle |
| `removeWriteStream($stream)` | `void` | Cancels by resource handle |

**INV-009:** Stream callbacks receive the stream resource as first argument.
**INV-010:** Closing a resource locally MAY NOT invoke the callback. Callers MUST cancel watchers before closing resources.

### 2.5 Signals

| Method | Returns |
|--------|---------|
| `onSignal(int $signal, callable)` | `string` callback ID |
| `addSignal(int, callable)` | `void` (ReactPHP compat) |
| `removeSignal(int, callable)` | `void` |

**INV-011:** Signal handling degrades to no-op when ext-pcntl is unavailable.

### 2.6 Unified Callback Management

| Method | Behavior |
|--------|----------|
| `cancel(string $id)` | Permanent removal. No-op if ID is unknown. |
| `disable(string $id)` | Pause without removal. Callback remains registered. |
| `enable(string $id)` | Resume a disabled callback. |
| `unreference(string $id)` | Callback no longer keeps the loop alive. |
| `reference(string $id)` | Callback keeps the loop alive (default). |

**INV-012:** `cancel()` on an unknown ID MUST NOT throw. It is a no-op.
**INV-013:** `disable()/enable()/unreference()/reference()` on an unknown ID MUST throw `InvalidCallbackException`.

### 2.7 Fiber Integration

| Method | Returns |
|--------|---------|
| `createSuspension()` | `Suspension` wired to `run()` and `stop()` |

**INV-014:** Each call to `createSuspension()` MUST return a new `Suspension` instance.

### 2.8 Error Handling

| Method | Behavior |
|--------|----------|
| `setErrorHandler(?callable)` | Install or clear the global error handler. |

**INV-015:** If an error handler is set, callback exceptions MUST be caught and forwarded to the handler. The loop MUST continue.
**INV-016:** If no error handler is set, callback exceptions MUST propagate through `run()`.

## 3. Callback ID Format

All callback IDs follow the pattern: `{type}_{counter}` where type is one of: `defer`, `delay`, `repeat`, `readable`, `writable`, `signal`, `microtask`.

## 4. Thread Safety

The `EventLoop` contract is NOT thread-safe. All calls MUST originate from the same thread/fiber that called `run()`. Swoole coroutines within the same event loop are safe.
