# ADR-011 — One Name per Operation

**Status:** Accepted
**Date:** 2026-11-27

## Context

The 4.2 review's contract offered Revolt names (`delay`, `repeat`,
`onReadable`, `onSignal`) and ReactPHP aliases for the same operations
(`addTimer`, `addPeriodicTimer`, `cancelTimer`, `futureTick`,
`addReadStream`, `removeReadStream`, `addSignal`, `removeSignal`, and the
write-stream pair). The aliases looked compatible and were not: ReactPHP's
`addTimer()` returns a `TimerInterface` and `cancelTimer()` takes one, where
these used a string id, so ReactPHP code failed with a type error. They
also kept a second way to remove a callback — by stream, by listener
identity — with its own bookkeeping beside the callback ids. The contract
also had `setErrorHandler()`, a `set*` method that Spec V4.3.3 §18
prohibits.

## Decision

- The `EventLoop` contract has one name per operation, Revolt's:
  `delay`, `repeat`, `defer`, `queue`, `onReadable`, `onWritable`,
  `onSignal`, `cancel`, `disable`, `enable`, `reference`, `unreference`,
  `createSuspension`, plus `run`, `stop` and `isRunning`.
- `handleErrorsWith(?callable)` replaces `setErrorHandler()`; null removes
  the handler.
- Unknown callback ids follow Revolt: `cancel()`, `disable()` and
  `unreference()` ignore one (the callback may have run, or lost its stream);
  `enable()` and `reference()` throw (2050).

## Consequences

- Code moving from Revolt keeps its method names, not its callback
  signatures: Revolt passes the callback id to every callback and returns it
  from `enable()` and its siblings; here timer and deferred callbacks receive
  nothing, stream callbacks the stream, signal callbacks the signal number,
  and those methods return nothing. `handleErrorsWith()` and
  `createSuspension()` stand for Revolt's `setErrorHandler()` and
  `getSuspension()`.
- ReactPHP code needs an adapter of its own; it no longer appears to work.
- `LoopMetricsBridge` decorates the 17 methods and nothing else.

## Alternatives Considered

- **Make the aliases truly compatible.** Rejected: matching ReactPHP's
  return types means a second callback model inside the loop.
- **ReactPHP names only.** Rejected: the ecosystem's async code (fibers,
  suspensions) follows Revolt.

## References

- Revolt `EventLoop` API; ReactPHP `LoopInterface`.
- KaririCode Spec V4.3.3 §8.2, §18.
- https://github.com/revoltphp/event-loop
