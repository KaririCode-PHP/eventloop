# ADR-007 — No Process-Wide Loop

**Status:** Accepted (supersedes ADR-005; amended 2026-11-27)
**Date:** 2026-10-01

## Context

ADR-005 added a `Loop` static facade holding one driver for the process,
so libraries could call `Loop::delay()` without dependency injection.
KaririCode Spec V4.3.3 §12 (erratum E-029) prohibits mutable static and
global state: on persistent runtimes (FrankenPHP or RoadRunner workers, a
ReactPHP server) it outlives the request and couples code that never
declared the dependency. The facade was exactly that, and `Loop::reset()`
in every test tear-down showed the cost.

## Decision

- Remove `Loop`. A loop is built once per process or worker with
  `LoopFactory::create()` (the native adapter) or `new LoopDriver($backend)`,
  and passed to whatever needs it, typed as the `EventLoop` contract.
- The facade's code (`driverInUse`) goes with it.
- Libraries that need a loop take one as a parameter; none reaches for a
  global or builds a hidden one.

## Consequences

- Every dependency on the loop is visible in a constructor or a parameter.
- Tests build their own loop; there is nothing to reset between them.
- Signal handlers stay process-wide: two loops that watch the same signal
  take it from each other, so one loop per process is the supported setup.

## Alternatives Considered

- **Keep the facade with `reset()` (ADR-005).** Rejected: static state
  (§12), and a test that forgets the reset leaks callbacks into the next.
- **A facade that only reads a loop set at bootstrap.** Rejected: still
  global state, with an order-of-initialisation failure mode added.

## References

- KaririCode Spec V4.3.3 §12 and erratum E-029.
- ADR-005.
- https://github.com/revoltphp/event-loop
