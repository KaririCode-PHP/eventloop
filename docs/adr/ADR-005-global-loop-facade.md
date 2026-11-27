# ADR-005 — Global Loop Singleton Facade

**Status:** Superseded by ADR-007 (2026-10-01)
**Date:** 2026-03-01

## Context

Libraries that need a loop could not receive one through a constructor when
used standalone. Revolt (`EventLoop::delay()`) and ReactPHP (`Loop::get()`)
answer with a global accessor.

## Decision

A `Loop` static facade created a `LoopDriver` on first use, forwarded the
contract's methods as static calls, let `setDriver()` replace it while not
running and `reset()` clear it for tests.

## Consequences

- Libraries could call `Loop::delay()` without dependency injection.
- Every test needed `Loop::reset()` in its tear-down; the facade was mutable
  static state, which Spec V4.3.3 §12 later prohibited (ADR-007).

## Alternatives Considered

- **No global accessor (4.0).** Rejected here; ADR-007 returned to it.
- **A service locator.** Rejected: heavier than a static class.

## References

- ADR-007.
- Revolt `EventLoop` facade.
- https://github.com/revoltphp/event-loop
