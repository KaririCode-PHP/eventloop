# ADR-001: Composition-Based Loop Architecture

**Status:** Accepted (V4.0), Amended (V4.1)
**Date:** 2025-12-01
**Amended:** 2026-03-01

## Context

KaririCode\EventLoop V3.1 suffered from deep adapter inheritance (`AbstractAdapter → NativeAdapter/SwooleAdapter`), mixed concerns in the loop driver, and duplicated timer/stream logic across adapters. The redesign targets ARFA 1.3 conformance with clean separation of concerns.

## Decision

### Composition Over Inheritance

Adapters receive shared dependencies (`TimerScheduler`, `StreamWatcher`, `SignalWatcher`) via constructor injection rather than inheriting from `AbstractAdapter`. The `LoopDriver` accesses the same instances directly for registration operations.

### Adapter SPI

The `LoopAdapter` contract exposes a single `tick(float $timeout): bool` method. The adapter orchestrates future-tick draining, timer firing, I/O polling, and signal dispatch internally. The `LoopDriver` only calls `tick()` in a loop until it returns `false` or `stop()` is called.

### Min-Heap Timer Scheduler

Timers use `SplPriorityQueue` with negated timestamps (max-heap → min-heap conversion) and lazy cancellation via a `cancelled` set. Complexity: O(log n) insert, O(1) cancel amortized, O(k log n) tick.

### Future/Deferred Split

`Deferred` (write side) owns resolve/reject controls. `Future` (read side) exposes `then/catch/finally`. This prevents accidental settlement from consumer code.

### Error Code Ranges

All exceptions extend `EventLoopException` with structured, non-overlapping codes:

| Range | Domain |
|-------|--------|
| 2000–2049 | Loop lifecycle |
| 2050–2059 | Callback registry |
| 2060–2069 | Cancellation |
| 2100–2199 | Timer |
| 2200–2299 | Stream |
| 2300–2399 | Signal |
| 2400–2499 | Adapter |

## V4.1 Amendment

Added `CallbackRegistry` as sixth composed dependency in `LoopDriver` (see ADR-002). The `LoopDriver` constructor now accepts an optional `?CallbackRegistry $registry` parameter. The adapter SPI is unchanged — adapters remain unaware of the callback registry.

## Consequences

- Zero adapter inheritance — all adapters are `final class`
- `LoopDriver` depends only on contracts and shared value types
- Timer/stream/signal logic tested independently of any adapter
- New adapters require only implementing `LoopAdapter::tick()` + `enqueueTick()`
- Adding new watcher types requires only a `CallbackType` enum case + `LoopDriver` method

## Amendment — 2026-10-01

The `Future`/`Deferred` types were removed in 4.2.0, before the first release: nothing in the stack used
them, `kariricode/async`'s `Promise` is the ecosystem's promise, and two `Deferred` classes with opposite
settlement semantics (synchronous here, loop-deferred there) invited reentrancy bugs. The rest of the composition stands.
