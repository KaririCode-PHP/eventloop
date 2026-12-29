# ADR-002 — Unified Callback Registry

**Status:** Accepted (amended 2026-11-27)
**Date:** 2026-03-01

## Context

In 4.0 timers returned ids and streams and signals did not, so there were
three ways to stop a callback, none to pause one and no way to keep a
background timer from holding the loop. The 4.2 review added a registry
with enable, disable, reference and unreference, but `disable()` only
flipped a flag: timer, stream and signal callbacks kept running while
disabled. Streams kept one callback per stream, so a second `onReadable()`
on the same stream replaced the first in the watcher while its registry
entry stayed, referenced, and `run()` never returned; `cancel()` of a stream
callback left it on the watcher.

## Decision

- `CallbackRegistry` holds every callback under an id prefixed by its type
  (`delay_1`, `readable_7`) with two flags, enabled and referenced, and
  counts the entries that have both — `run()` ends when that count is 0 and
  no microtask is queued.
- `LoopDriver` arms an entry (puts it on its watcher, keyed by the callback
  id) when it is registered or enabled, and disarms it (takes it off) when
  it is disabled or cancelled. A disabled callback does not run at all; an
  enabled delay starts its full delay again; a deferred callback disabled
  after it was queued is skipped and queued again on enable.
- One-shot callbacks (delay, defer) are unregistered before they run.
- Several callbacks may watch one stream; each has its own id. A stream that
  is closed while watched has its callbacks cancelled at the next tick.
- A registration the watcher refuses (an invalid delay, stream or signal)
  leaves no entry behind.

## Consequences

- `cancel()`, `disable()`, `enable()`, `reference()` and `unreference()` mean
  the same thing for every kind of callback; backpressure is `disable()` on
  a readable callback.
- `hasActiveWork()` is O(1).
- The registry is internal to `LoopDriver` (it is no longer exposed), so
  nothing can change an entry without the watcher following.

## Alternatives Considered

- **A flag checked when the callback fires (the 4.2 review).** Rejected: a
  one-shot timer that fired while disabled was lost, and the watcher kept
  polling a stream nobody would read.
- **Watcher objects instead of string ids.** Rejected: string ids are cheap,
  loggable and what Revolt uses.
- **One registry per callback type.** Rejected: the five operations would be
  written five times.

## References

- ADR-001, ADR-011.
- Revolt, `EventLoop::enable()`, `disable()`, `reference()`, `unreference()`.
- https://github.com/revoltphp/event-loop

## Amendment — 6.1.0 (2026-12-28)

A stream that is closed while its callback is disabled now has the callback
cancelled at the next tick, like a stream that is watched. In 6.0.1 the entry
stayed until the application cancelled it. After that tick the id is unknown:
`enable()` throws `UnknownCallbackException` (2050), where it threw code 2200,
and so does `reference()`, which accepted the id.

KaririCode Specification 4.11.0 §32.3 does not allow a minor version to narrow
what it accepts. It is therefore an exception of this package, to correct a
wrong result, and the README names it under *Compatibility*. It does not wait
for 7.0, because until then a process kept the callbacks of connections that
were gone. An application catches both exceptions where it enables a callback
whose stream may be closed.
