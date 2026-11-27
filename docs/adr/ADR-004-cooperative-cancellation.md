# ADR-004: Cooperative Cancellation System

**Status:** Accepted
**Date:** 2026-03-01
**Related:** ADR-003, SPEC-003

## Context

Long-running async operations (database queries, HTTP requests, file processing) need cancellation for two scenarios:

1. **Timeout**: Operation exceeds a deadline.
2. **User/signal abort**: External event (SIGTERM, user cancel) should propagate to all in-flight operations.

Neither Revolt nor ReactPHP provide cancellation at the event loop layer. Amp v3 has `Cancellation` at the Future level, but it is not a loop primitive and cannot compose with arbitrary operations.

## Decision

### Token/Source Split

Mirrors the `Future/Deferred` pattern:

- `CancellationSource` (write side): The owner calls `cancel(?string $reason)`.
- `CancellationToken` (read side): Consumers call `isCancelled()`, `throwIfCancelled()`, or register `onCancel()` listeners.

The source creates and owns the token. Consumers receive only the token, preventing accidental cancellation from the wrong scope.

### TimeoutCancellation

Integrates with the event loop directly:

```php
$timeout = new TimeoutCancellation($loop, 5.0, 'Query timed out');
try {
    $result = fetchFromDb($timeout->token);
} finally {
    $timeout->dispose(); // Cancel the timer to prevent leaks
}
```

The timer is registered via `EventLoop::addTimer()`. `dispose()` cancels it. The destructor calls `dispose()` as a safety net.

### CompositeCancellation

Combines N tokens into one — triggers when ANY source fires. This is a KaririCode exclusive:

```php
$combined = new CompositeCancellation($timeout->token, $signal->token, $user->token);
```

### Trigger is @internal

`CancellationToken::trigger()` is marked `@internal`. Only `CancellationSource` should call it. This is enforced by convention, not visibility, because `CompositeCancellation` also needs to trigger composite tokens.

## Alternatives Considered

1. **Exception-based cancellation only**: Throwing into a suspended fiber works but provides no polling mechanism for non-fiber code. Rejected — `isCancelled()` polling is needed for long loops.
2. **Cancellation as part of Suspension**: Too coupled. Cancellation is orthogonal to suspension and should compose independently.
3. **PHP `true_async` Cancellation class**: Future-compatible. When the RFC lands, `CancelledException` can extend `\Cancellation`.

## Consequences

- Any async operation can accept `CancellationToken` as a parameter
- `TimeoutCancellation` provides fire-and-forget deadline enforcement
- `CompositeCancellation` enables "cancel on timeout OR signal OR user abort"
- Cancellation is cooperative: the operation must check `throwIfCancelled()` or register `onCancel()`
- Zero overhead when no cancellation is used — the system is entirely opt-in

## Amendment — 2026-10-01

The `Future`/`Deferred` pair this ADR compares the source/token split with was removed in 4.2.0;
the split stands on its own.
