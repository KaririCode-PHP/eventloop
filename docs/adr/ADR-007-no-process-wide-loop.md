# ADR-007: No Process-Wide Loop

## Status: Accepted (supersedes ADR-005)
## Date: 2026-10-01

## Context

ADR-005 added a `Loop` static facade holding one `LoopDriver` for the
process, so libraries could call `Loop::delay()` without dependency
injection. Spec V4.3.3 §12 (erratum E-029) prohibits mutable static and
global state: on persistent runtimes (Swoole, FrankenPHP workers, ReactPHP)
it outlives the request and couples code that never declared the
dependency. The facade was exactly that, and `Loop::reset()` in test
teardowns showed the cost.

## Decision

- Remove `Loop`. A loop is built with `LoopFactory::create()` (or
  `createWith()`), once per process or worker, and passed to what needs it,
  typed as the `EventLoop` contract.
- Retire code 2001 (`driverInUse`), which only guarded `Loop::setDriver()`.
- Dependants never reach for a global: `kariricode/async`'s provider falls
  back to a loop it owns, and `Promise` without a loop runs handlers
  synchronously.

## Consequences

- Every dependency on the loop is visible in a constructor or a parameter.
- Tests build their own loop; there is nothing to reset between them.
- Breaking for code that used the facade; 4.2.0 is unreleased.

## References
- KaririCode Spec V4.3.3 §12 and erratum E-029.
