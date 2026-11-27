# SPEC-003: Cancellation Protocol

**Version:** 4.1.0
**Date:** 2026-03-01
**Status:** Normative
**Implements:** ADR-004

## 1. Overview

The cancellation system provides cooperative cancellation propagation for async operations. It consists of four components:

| Component | Role | Pattern |
|-----------|------|---------|
| `CancellationToken` | Read side — consumers check/subscribe | Observer |
| `CancellationSource` | Write side — owner triggers cancellation | Command |
| `TimeoutCancellation` | Auto-triggers after deadline via loop timer | Decorator |
| `CompositeCancellation` | Triggers when ANY of N tokens fires | Composite |

## 2. CancellationToken

### State Machine

```
  ┌────────────┐  trigger()  ┌────────────┐
  │ ACTIVE     │────────────►│ CANCELLED  │
  │            │             │            │
  └────────────┘             └────────────┘
```

- Transition is one-way and irreversible
- `trigger()` is idempotent — second call is a no-op
- Listeners registered after cancellation fire immediately (synchronous)

### API

| Method | Behavior |
|--------|----------|
| `isCancelled()` | Polling check. O(1). |
| `throwIfCancelled()` | Throws `CancelledException` if cancelled. |
| `onCancel(callable)` | Registers listener. Fires immediately if already cancelled. |
| `trigger(?CancelledException)` | **@internal** — fires all listeners, clears listener array. |

### Listener Semantics

- Listeners receive the `CancelledException` as argument
- Listeners fire synchronously in registration order
- After firing, the listener array is cleared (GC-friendly)
- If already cancelled, new listeners fire immediately on registration

## 3. CancellationSource

The source is the only object that should trigger cancellation. It splits writing from reading: only the source cancels, and operations receive the token.

## 4. TimeoutCancellation

Integrates with the event loop to auto-cancel after a deadline:

```php
$timeout = new TimeoutCancellation($loop, 5.0, 'DB query timed out');
try {
    $result = doWork($timeout->token);
} finally {
    $timeout->dispose();  // Cancel the timer, prevent leaks
}
```

### Resource Management

- `dispose()` cancels the loop timer. Idempotent.
- The destructor calls `dispose()` as a safety net.
- Callers SHOULD call `dispose()` explicitly in a `finally` block.

## 5. CompositeCancellation

Combines N tokens — triggers when ANY fires:

```php
$composite = new CompositeCancellation($timeout->token, $signal->token);
$token = $composite->token;
```

### Invariants

- Requires at least 2 tokens (`InvalidArgumentException` otherwise)
- If any source is already cancelled at construction time, the composite token fires immediately
- The composite token is independent — cancelling it does not propagate back to source tokens

## 6. Integration with Suspension

```php
$suspension = $loop->createSuspension();
$timeout = new TimeoutCancellation($loop, 5.0);

$timeout->token->onCancel(fn() => $suspension->throw(new CancelledException()));

$loop->onReadable($stream, fn() => $suspension->resume(fread($stream, 8192)));

try {
    $data = $suspension->suspend();
} finally {
    $timeout->dispose();
}
```
