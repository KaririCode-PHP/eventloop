# SPEC-005: Adapter Service Provider Interface

**Version:** 4.1.0
**Date:** 2026-03-01
**Status:** Normative
**Implements:** ADR-001

## 1. Overview

The `LoopAdapter` contract defines the Service Provider Interface for I/O backends. Each adapter wraps a platform-specific multiplexer while the `LoopDriver` orchestrates the high-level loop lifecycle.

## 2. Contract

| Method | Returns | Semantics |
|--------|---------|-----------|
| `name()` | `string` | Human-readable identifier: `"native"`, `"swoole"` |
| `isAvailable()` | `bool` | Whether the adapter can operate in the current environment |
| `tick(float $timeout)` | `bool` | Execute one iteration. `false` = no watchers remain |
| `supportsCoroutines()` | `bool` | Whether the adapter supports cooperative multitasking |
| `enqueueTick(callable)` | `void` | Schedule a callback for execution before the next I/O poll |

## 3. Tick Contract

A single `tick()` call MUST perform these steps in order:

1. Drain the future-tick queue (all callbacks registered via `enqueueTick()`)
2. Fire expired timers via `TimerScheduler::tick()`
3. Check `hasWork()` — return `false` if no watchers remain
4. Compute poll timeout: `min(nextTimerDelay, $timeout)`
5. Poll I/O via platform mechanism (stream_select, epoll, etc.)
6. Dispatch I/O callbacks for ready streams
7. Process pending signals via `SignalWatcher::processPending()`
8. Return `true` (work remains)

**INV-017:** Step 1 MUST drain completely before proceeding (no yielding mid-queue).
**INV-018:** If `stream_select()` is interrupted by EINTR, the adapter MUST retry.

## 4. Available Adapters

### NativeAdapter

- Backend: `stream_select()` (pure PHP, always available)
- Complexity: O(n) per tick where n = watched file descriptors
- Practical limit: ~5,000 concurrent streams
- EINTR handling: Retry loop checking `pcntl_get_last_error() === PCNTL_EINTR`

### SwooleAdapter

- Backend: Swoole 5.0+ (epoll/kqueue)
- Complexity: O(ready) per tick — only ready descriptors are scanned
- Practical limit: 100,000+ concurrent streams
- Falls back to `stream_select()` for standalone mode (Swoole event loop not running)
- Uses `Swoole\Coroutine::sleep()` when no streams but timers pending

## 5. Adapter Selection

`AdapterFactory::create()` selects the best available adapter and returns it, with the scheduler and watchers it was built with, as one `LoopBackend` (4.2.0; previously an array):

| Priority | Adapter | Condition |
|----------|---------|-----------|
| 1 | Swoole | `extension_loaded('swoole') && SWOOLE_VERSION >= 5.0.0` |
| 2 | Native | Always available (fallback) |

## 6. Shared Dependencies

Adapters receive `TimerScheduler`, `StreamWatcher`, and `SignalWatcher` via constructor injection. The `LoopDriver` also holds references to these same instances for registration operations. This shared-dependency model eliminates the need for adapters to expose timer/stream/signal registration methods.

```
LoopDriver ──┬──► TimerScheduler  ◄──── NativeAdapter
             ├──► StreamWatcher   ◄────┘
             └──► SignalWatcher   ◄────┘
```
