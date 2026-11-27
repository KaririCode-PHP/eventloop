# ADR-006: EINTR Retry and Global Error Handler

**Status:** Accepted
**Date:** 2026-03-01
**Related:** ADR-001

## Context

### EINTR Problem

When a POSIX signal arrives while `stream_select()` is blocking, the syscall returns `false` with `errno = EINTR`. PHP's `@stream_select()` suppresses the warning but does not retry. This causes the event loop to interpret the interruption as "no I/O activity" and potentially miss events. ReactPHP handles this with a retry loop; Revolt handles it at the driver level.

### Uncaught Callback Exceptions

In V4.0, an exception thrown inside a timer/stream/signal callback propagated directly through the loop's `run()` method, crashing the entire loop. This is the correct behavior for development but catastrophic in production where a single misbehaving callback should not kill the process.

## Decision

### EINTR Retry Loop

Both `NativeAdapter` and `SwooleAdapter` wrap `stream_select()` in a retry loop:

```php
do {
    $changed = @stream_select($read, $write, $except, $seconds, $microseconds);
} while (
    $changed === false
    && \defined('PCNTL_EINTR')
    && \function_exists('pcntl_get_last_error')
    && pcntl_get_last_error() === \PCNTL_EINTR
);
```

The guards (`defined()`, `function_exists()`) ensure the code works on systems without ext-pcntl (Windows, restricted environments).

### Global Error Handler

`EventLoop::setErrorHandler(?callable $handler)` registers a callback invoked when any watcher callback throws. If set, the exception is caught and forwarded to the handler; the loop continues running. If null (default), exceptions propagate and crash the loop (fail-fast for development).

Implementation: `LoopDriver::invokeCallback()` wraps every callback invocation in try-catch. This is the single point where callbacks execute, so the error handler is guaranteed to catch all watcher exceptions.

## Consequences

- Signal-heavy applications (SIGCHLD from child processes, SIGUSR1 for log rotation) no longer experience spurious `stream_select()` failures
- Production deployments can install an error handler that logs and continues
- Development deployments get fail-fast behavior by default (no handler)
- The retry loop adds negligible overhead (EINTR is rare, typically 0-1 times per minute)
