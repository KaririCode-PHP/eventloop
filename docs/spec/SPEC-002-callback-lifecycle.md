# SPEC-002: Callback Lifecycle

**Version:** 4.1.0
**Date:** 2026-03-01
**Status:** Normative
**Implements:** ADR-002

## 1. State Machine

Every registered callback transitions through these states:

```
  register()
     │
     ▼
  ┌──────────────────────┐
  │ ENABLED + REFERENCED │◄──── enable() / reference()
  │   (active work)      │
  └──────────┬───────────┘
             │
    disable() │  unreference()
             ▼
  ┌──────────────────────┐
  │ DISABLED or          │
  │ UNREFERENCED         │──── Not counted as active work
  │   (still registered) │
  └──────────┬───────────┘
             │
     cancel() │
             ▼
  ┌──────────────────────┐
  │ CANCELLED            │──── Permanently removed
  │   (not registered)   │
  └──────────────────────┘
```

## 2. CallbackEntry Fields

| Field | Type | Default | Mutable | Description |
|-------|------|---------|---------|-------------|
| `id` | `string` | Auto-generated | No | `{type}_{counter}` format |
| `type` | `CallbackType` | Required | No | Watcher classification |
| `callback` | `\Closure` | Required | No | User callback normalized to Closure |
| `value` | `mixed` | `null` | No | Context: timer ID, stream resource, signal number |
| `enabled` | `bool` | `true` | Yes | `false` → callback skipped on dispatch |
| `referenced` | `bool` | `true` | Yes | `false` → callback doesn't keep loop alive |

**Design Note:** `enabled` and `referenced` are intentionally mutable (`public bool`) for performance. Immutable replacement would require O(n) map operations on every toggle. Since these fields are only modified by the registry's own methods, encapsulation is maintained at the registry level.

## 3. Active Work Definition

```php
hasActiveWork(): bool
{
    foreach ($callbacks as $entry) {
        if ($entry->enabled && $entry->referenced) {
            return true;
        }
    }
    return false;
}
```

The loop terminates when:
- `adapter.tick()` returns `false` (no low-level work)
- `registry.hasActiveWork()` returns `false`
- Microtask queue is empty

## 4. CallbackType Enum

| Case | Value | Usage |
|------|-------|-------|
| `Defer` | `"defer"` | Next-tick callbacks |
| `Delay` | `"delay"` | One-shot timers |
| `Repeat` | `"repeat"` | Periodic timers |
| `Readable` | `"readable"` | Stream read watchers |
| `Writable` | `"writable"` | Stream write watchers |
| `Signal` | `"signal"` | POSIX signal handlers |
| `Microtask` | `"microtask"` | Within-tick queue callbacks |

## 5. Dual Registration

The `LoopDriver` registers every watcher in two places:

1. **CallbackRegistry**: For lifecycle management (enable/disable/reference/cancel)
2. **Subsystem** (TimerScheduler, StreamWatcher, SignalWatcher): For actual dispatch

On `cancel()`, both registrations are cleaned up. On `disable()`, only the registry flag changes — the subsystem watcher remains but the `LoopDriver` wraps callbacks to check `entry.enabled` before invocation.

## 6. Ordering Guarantees

1. `defer()` callbacks execute before I/O poll (guaranteed by adapter's future-tick queue)
2. `queue()` microtasks execute before the next `adapter.tick()` call
3. Timer callbacks execute in fire-time order (guaranteed by min-heap)
4. Stream callbacks execute in the order returned by `stream_select()`
5. Signal callbacks execute in registration order per signal number
