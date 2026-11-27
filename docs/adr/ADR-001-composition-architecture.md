# ADR-001 — Composition-Based Loop Architecture

**Status:** Accepted (amended 2026-03-01, 2026-10-01 and 2026-11-27)
**Date:** 2025-12-01

## Context

The 3.1 loop had an adapter hierarchy (`AbstractAdapter → NativeAdapter /
SwooleAdapter`), timer and stream logic duplicated in each adapter and a
driver that mixed registration, dispatch and I/O. Timers, streams and
signals could only be tested through a running adapter.

## Decision

- The loop is composed, not inherited: `TimerScheduler` (a min-heap by due
  time), `StreamWatcher`, `SignalWatcher`, a `CallbackRegistry` (ADR-002)
  and a `LoopAdapter` that waits for I/O. `LoopBackend` hands the adapter
  and the watchers it was built with to `LoopDriver` as one value.
- `LoopDriver` registers callbacks on the watchers and decides when `run()`
  ends, from the registry. The adapter's `tick()` runs the deferred
  callbacks, the due timers and the pending signals, then waits for stream
  readiness no longer than `LoopDriver` allows (50 ms per tick).
- Timers fire in due order and, for the same due time, in the order they
  were scheduled; a periodic timer is put back at most once per tick.
- Deferred callbacks queued while a tick runs wait for the next tick, and
  that tick does not wait for I/O.

## Consequences

- Every adapter is a final class over the same watchers; timers, streams
  and signals are tested without a loop.
- A new watcher type is a `CallbackType` case, a watcher and the arming code
  in `LoopDriver`.
- The 50 ms limit wakes an idle loop 20 times a second; it bounds how late a
  signal that arrives just before a wait is seen (ADR-006).

## Alternatives Considered

- **Adapter inheritance (3.1).** Rejected: duplicated logic and no way to
  test a watcher alone.
- **Draining deferred callbacks until none are left (the 4.2 review).**
  Rejected: a callback that defers itself held the loop in one tick and
  starved I/O and timers.
- **`Future`/`Deferred` types here.** Removed in 4.2.0: nothing used them,
  and kariricode/async's `Promise` is the ecosystem's promise.

## References

- ADR-002, ADR-006, ADR-010.
- Revolt event loop, the driver design this follows.
- https://github.com/revoltphp/event-loop
