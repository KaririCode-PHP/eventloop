# ADR-010 — The Native Adapter Only

**Status:** Accepted
**Date:** 2026-11-27

## Context

The 4.2 review shipped a Swoole adapter next to the native one and an
adapter factory that chose between them by extension. The Swoole adapter
waited with `Swoole\Coroutine::sleep()`, which fails outside a coroutine —
and `run()` is called outside one — and it still polled streams with
`stream_select()`, so it gave no Swoole I/O at all. CI has no Swoole, so
none of it was tested.

## Decision

- Remove the Swoole adapter and the adapter factory. `LoopBackend::native()`
  builds the one adapter, `NativeAdapter`, on `stream_select()` and
  `usleep()`.
- Keep `LoopAdapter` as a service-provider interface: an adapter is a
  `tick()` that runs deferred callbacks, due timers and pending signals and
  waits for stream readiness, plus `enqueueTick()`. `LoopBackend` pairs an
  adapter with the watchers it drives, so `LoopDriver` cannot be given one
  without the other.
- Another backend (ext-uv, ext-ev, Swoole) is a separate package that
  implements `LoopAdapter` and is tested where its extension exists.

## Consequences

- Everything in this package runs and is tested on stock PHP.
- `stream_select()` cannot watch a descriptor numbered FD_SETSIZE or above
  (1024 on most builds), so a process with more open descriptors than that
  needs an adapter on epoll or kqueue, which this package does not provide.

## Alternatives Considered

- **Fix the Swoole adapter.** Rejected: a correct one replaces the scheduler
  with Swoole's own and needs its own test matrix; it belongs in its own
  package.
- **Drop the adapter interface too.** Rejected: it costs nothing, and it is
  the seam an epoll or uv adapter needs.

## References

- PHP manual, `stream_select()`.
- ADR-001.
- https://www.php.net/manual/en/function.stream-select.php

## Amendment — 6.1.0 (2026-12-28)

6.0.1 accepted every open stream, and one that `stream_select()` cannot watch
was never served. Since 6.1.0 the native adapter tries a stream when its
callback is registered or enabled, and refuses such a one with code 2200
(ADR-008). The loop goes on with the others.

KaririCode Specification 4.11.0 §32.3 does not allow a minor version to narrow
what it accepts, and makes no exception for security. It is therefore an
exception of this package, and the README names it under *Compatibility*. It
does not wait for 7.0, because until then one stream could stop the callbacks
of all the others. The application closes the connection that was refused.
Only the native adapter tries the stream: a loop on another adapter has the
limits of that adapter.

## Amendment — 6.2.0 (2027-01-01): a stream that can no longer be watched

The check of 6.1.0 runs when a stream is registered. A filter added later makes PHP leave the
stream out of `stream_select()` with a warning, or answer with a `ValueError` when it is the
only one. The adapter now looks at the streams after every warning that is not an interrupted
call, serves the ones that are ready, and throws `InvalidStreamException` (2200) with the ids
of the callbacks to cancel in `$callbackIds`.

A tick with work queued and no stream watched no longer calls `usleep(0)`; SPEC-001 §9 has the
measurement and the reason.
