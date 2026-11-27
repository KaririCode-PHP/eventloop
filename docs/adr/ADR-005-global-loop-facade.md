# ADR-005: Global Loop Singleton Facade

**Status:** Superseded by ADR-007 (2026-10-01)
**Date:** 2026-03-01
**Related:** ADR-001

## Context

Third-party libraries that depend on an event loop face a bootstrapping problem: they need a loop instance but cannot require it via constructor injection when used as standalone packages. Both Revolt (`EventLoop::delay()`) and ReactPHP (`Loop::addTimer()`) solve this with a global static accessor.

KaririCode V4.0 required explicit instantiation (`new LoopDriver()`) and `$loop->run()`. This was correct for DI-first design but created friction for library authors.

## Decision

Provide a `Loop` static facade that:

1. Auto-creates a `LoopDriver` with the best adapter on first access
2. Forwards all `EventLoop` contract methods as static calls
3. Allows replacement via `setDriver()` (must not be running)
4. Provides `reset()` for test isolation (marked `@internal`)

### DI-First, Facade-Second

The `Loop` facade is a convenience layer for composition roots and library code. Application code should prefer injecting the `EventLoop` contract via DI. The facade exists for interoperability, not as the primary API.

### Single Instance Invariant

Only one event loop can run per process (cooperative multitasking requires a single scheduler). `setDriver()` enforces this by throwing `LogicException` if the current driver is running.

## Alternatives Considered

1. **No global accessor** (V4.0 approach): Pure DI but breaks library interop. Rejected.
2. **Service locator pattern**: More flexible but heavier. A static class is simpler and matches industry convention.
3. **PSR interface for loop access**: No such PSR exists. Revolt's pattern is the de facto standard.

## Consequences

- Libraries can use `Loop::delay()` without requiring DI
- `Loop::get()` returns `LoopDriver` (concrete), not `EventLoop` (contract) — intentional, as the facade is already non-portable
- Test isolation via `Loop::reset()` in `tearDown()`
- The private constructor prevents instantiation
