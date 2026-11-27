# SPEC-004: Fiber Integration

**Version:** 4.1.0
**Date:** 2026-03-01
**Status:** Normative
**Implements:** ADR-003

## 1. Suspension

### Lifecycle

```
  new Suspension($run, $stop)
     │
     ▼
  ┌─────────┐  suspend()  ┌───────────┐  resume(v)/throw(e)  ┌──────────┐
  │ PENDING │─────────────►│ SUSPENDED │──────────────────────►│ RESOLVED │
  │         │              │           │                       │          │
  └─────────┘              └───────────┘                       └──────────┘
```

- `PENDING → SUSPENDED`: `suspend()` called
- `SUSPENDED → RESOLVED`: `resume()` or `throw()` called
- `PENDING → RESOLVED`: `resume()`/`throw()` called before `suspend()` (pre-resolution)

### Context Detection

| Context | `suspend()` behavior | `resume()` behavior |
|---------|---------------------|---------------------|
| `{main}` | Calls `$runLoop()` (starts loop) | Calls `$stopLoop()` (stops loop) |
| `Fiber` | Calls `\Fiber::suspend()` | Calls `$fiber->resume($value)` |

Detection: `\Fiber::getCurrent() !== null` means we are inside a Fiber.

### Error Semantics

- `resume()` after `resume()` → `LogicException`
- `throw()` after `resume()` → `LogicException`
- `suspend()` after `resume()` → `LogicException`
- Pre-resolution: `resume()` before `suspend()` stores the value; `suspend()` returns immediately

### Single-Use Invariant

Each `Suspension` instance supports exactly one suspend/resume cycle. For multiple operations, create multiple suspensions via `$loop->createSuspension()`.

## 2. FiberLocal

Per-fiber scoped storage using `WeakMap<\Fiber, mixed>`:

### Context Isolation

| Storage | `{main}` context | Fiber A | Fiber B |
|---------|-----------------|---------|---------|
| `$local->get()` | Main value | Fiber A value | Fiber B value |

Each context sees its own value. The `{main}` context uses a separate field (no Fiber object exists for `{main}`).

### Lazy Initialization

```php
$traceId = new FiberLocal(fn() => Uuid::uuid4()->toString());

// First access in any context calls the initializer
$id = $traceId->get();  // "550e8400-e29b-..."

// Subsequent accesses return the cached value
$id2 = $traceId->get(); // Same: "550e8400-e29b-..."
```

### Garbage Collection

`WeakMap` ensures that when a Fiber is garbage-collected, its associated `FiberLocal` values are automatically freed. No manual cleanup required.

### API

| Method | Behavior |
|--------|----------|
| `get()` | Returns value for current context. Calls initializer on first access. |
| `set(mixed $value)` | Sets value for current context. |
| `isInitialized()` | Whether `get()` or `set()` has been called in the current context. |
| `clear()` | Removes the value for the current context. Next `get()` re-initializes. |

## 3. Interaction with Event Loop

### Suspension Factory

```php
// LoopDriver implementation
public function createSuspension(): Suspension
{
    return new Suspension(
        runLoop: $this->run(...),
        stopLoop: $this->stop(...),
    );
}
```

Each `Suspension` captures the loop's `run()` and `stop()` as closures. This allows the suspension to start/stop the loop without coupling to the `LoopDriver` class.

### Usage Pattern

```php
// Synchronous-style async read
function readAsync(EventLoop $loop, $stream): string
{
    $suspension = $loop->createSuspension();

    $id = $loop->onReadable($stream, function ($s) use ($suspension, $loop, &$id) {
        $loop->cancel($id);
        $suspension->resume(fread($s, 65536));
    });

    return $suspension->suspend();
}

// Caller sees a synchronous function signature
$data = readAsync($loop, $socket);
```
