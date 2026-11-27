# ADR-003 — Fiber-Based Suspension API

**Status:** Accepted (amended 2026-11-27)
**Date:** 2026-03-01

## Context

PHP 8.1 fibers let asynchronous code read like synchronous code: a function
waits with `$suspension->suspend()` and keeps an ordinary signature. Revolt
made this the PHP standard. The 4.2 review's `Suspension` had three
faults: a suspension resumed before `suspend()` was called threw "already
resumed" instead of returning the value; `suspend()` in {main} from inside a
loop callback ran the loop a second time, which ends the outer `run()`; and
when the loop ran out of work before `resume()`, `suspend()` returned null as
if it had been resumed.

## Decision

- `EventLoop::createSuspension()` builds a single-use `Suspension`. In a
  fiber, `suspend()` parks the fiber and `resume()`/`throw()` continue it at
  once; in {main}, `suspend()` runs the loop and `resume()`/`throw()` stop it.
- States: waiting, suspended, settled, delivered. A suspension settled
  before `suspend()` returns (or throws) at once; settling twice throws
  `LoopMisuseException` 2000; suspending a used or already suspended
  suspension throws 2001.
- `suspend()` in {main} while the loop runs throws 2002 — code inside a
  callback suspends from a fiber. A loop that stops before the {main}
  suspension is settled throws 2003 instead of returning null.
- `FiberLocal` gives each fiber its own value (a WeakMap), for context such
  as a trace id; its accessors are `current()` and `assign()` (Spec V4.3.3
  §18: no zero-argument `get()`).

## Consequences

- `Promise::await()` in kariricode/async works whether the promise settles
  before or after the wait.
- A wait that can never end is reported where it happens.
- `resume()` from a loop callback runs the parked fiber inside that
  callback, until the fiber suspends again or ends.

## Alternatives Considered

- **Queueing the fiber's continuation as a microtask (Revolt).** Rejected
  for now: resuming at once keeps the order visible in tests; a queue can be
  added behind the same API.
- **Generator coroutines.** Obsolete since fibers.
- **Waiting with callbacks only.** Rejected: it splits functions into two
  colours.

## References

- PHP manual, Fibers; Revolt `Suspension`.
- ADR-007, ADR-008.
- https://www.php.net/manual/en/language.fibers.php
