# ADR-002: Unified Callback Registry

**Status:** Accepted
**Date:** 2026-03-01
**Supersedes:** None
**Related:** ADR-001, SPEC-002

## Context

In V4.0, timers returned string IDs but streams and signals did not. This created three problems:

1. **Inconsistent cancellation**: `cancelTimer($id)` vs `removeReadStream($stream)` vs `removeSignal($signal, $callback)` — three different shapes for the same operation.
2. **No pause/resume**: Once registered, a watcher could only be removed. There was no way to temporarily disable it (critical for backpressure — pause a read-stream when the buffer is full).
3. **No reference counting**: All watchers kept the loop alive. Background tasks (health-check timers, metrics collectors) could not be marked as "don't keep the loop running."

Both Revolt and ReactPHP solve (1) with string identifiers for all watcher types. Revolt solves (2) with `enable()/disable()` and (3) with `reference()/unreference()`. However, both embed these operations inside the driver — they are not testable or composable independently.

## Decision

Extract a first-class `CallbackRegistry` object with these operations:

```
register(type, callback, value?) → CallbackEntry
cancel(id)
disable(id) / enable(id)
unreference(id) / reference(id)
has(id), get(id), isEnabled(id), isReferenced(id)
idsByType(type), hasActiveWork(), count(), all()
```

### Identifier Format

IDs are prefixed by type: `{type}_{counter}` (e.g., `delay_1`, `readable_7`, `signal_3`). This gives instant O(1) type inference from the string without lookup, which is useful for debugging and logging.

### LoopDriver Integration

The `LoopDriver` registers every watcher in both the `CallbackRegistry` AND the underlying subsystem (`TimerScheduler`, `StreamWatcher`, `SignalWatcher`). On `cancel()`, it cleans up both. On `disable()`, only the registry flag changes — the underlying subsystem still has the watcher, but the `LoopDriver` wraps callbacks to check `entry.enabled` before invocation.

### hasActiveWork() Semantics

The loop's termination condition becomes: `adapter.tick()` returns false AND `registry.hasActiveWork()` returns false AND microtask queue is empty. A watcher that is unreferenced or disabled does not count as "active work."

## Alternatives Considered

1. **Embed in driver** (Revolt approach): Simpler but untestable and non-composable. Rejected because KaririCode's philosophy requires all subsystems to be independently testable.
2. **Return watcher objects instead of strings**: Richer API but heavier allocation. Rejected — string IDs are lightweight and serializable.
3. **Separate registries per type**: Would duplicate enable/disable logic. Rejected in favor of a single polymorphic registry with `CallbackType` enum.

## Consequences

- All `EventLoop` contract methods that register watchers now return `string` callback IDs
- `cancel()` works uniformly on any watcher type
- `disable()/enable()` enables backpressure patterns without watcher removal
- `unreference()` enables background tasks that don't keep the loop alive
- The registry is injectable for testing — no loop required to test callback lifecycle
- `CallbackEntry.enabled` and `CallbackEntry.referenced` are mutable (intentional trade-off for performance over immutability)
