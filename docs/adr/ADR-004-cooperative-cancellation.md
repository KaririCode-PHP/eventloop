# ADR-004 — Cooperative Cancellation System

**Status:** Accepted (amended 2026-11-27)
**Date:** 2026-03-01

## Context

Long operations need to stop on a deadline or on an outside request (a
user abort, SIGTERM). The 4.2 review offered a source/token pair, a
timeout and a composite, with four faults: a composite subscribed to its
source tokens for good, so a long-lived shutdown token gained a listener per
request; a composite over an already cancelled token used a new reason
instead of that token's; the timeout's timer kept `run()` alive for the
whole timeout after the operation was done, and its destructor never ran
while the timer held it; and a listener that threw stopped the others.

## Decision

- `CancellationSource` cancels; operations receive its `CancellationToken`
  and call `isCancelled()`, `throwIfCancelled()` or `onCancel()`.
  `onCancel()` returns a subscription id for `unsubscribe()`.
- Cancellation runs every listener, in subscription order, even when one
  throws, and then rethrows the first throwable. The first cancellation
  wins.
- `CompositeCancellation` is cancelled with the reason of the first source
  token that is; `dispose()` unsubscribes from the sources. It needs at
  least two tokens (2450).
- `TimeoutCancellation` registers an unreferenced delay, cancels its token
  with `CancelledException::timedOut()` (2401) and is ended by `dispose()`;
  there is no destructor (Spec V4.3.3: no magic methods).
- `CancellationToken::trigger()` is public and `@internal`: PHP has no
  friend classes, and the source, the composite and the timeout need it.

## Consequences

- A token can be passed through any operation; checking it is cooperative.
- A pending timeout never holds `run()` on its own.
- Callers must `dispose()` composites built on long-lived tokens.

## Alternatives Considered

- **Cancellation inside `Suspension`.** Rejected: cancellation applies to
  code that never suspends.
- **A destructor that disposes.** Rejected: the timer's closure keeps the
  object alive until the timer fires, so the destructor came too late.
- **Weak listeners instead of subscription ids.** Rejected: closures are
  usually the only reference to the listener.

## References

- Microsoft, "Cancellation in Managed Threads"; Amp `Cancellation`.
- ADR-003, ADR-008.
- https://learn.microsoft.com/en-us/dotnet/standard/threading/cancellation-in-managed-threads
