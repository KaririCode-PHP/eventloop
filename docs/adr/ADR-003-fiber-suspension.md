# ADR-003: Fiber-Based Suspension API

**Status:** Accepted
**Date:** 2026-03-01
**Related:** ADR-001, SPEC-004

## Context

PHP 8.1 introduced Fibers as a native cooperative multitasking primitive. The PHP async ecosystem has since migrated from callbacks/promises to fiber-based synchronous-style async code. Revolt (adopted by Drupal core, Amp v3) solved the "What Color Is Your Function?" problem — with `$suspension->suspend()`, async code has the same signature as synchronous code.

KaririCode V4.0 used callback + Future/Deferred (equivalent to the ReactPHP 2019 model). This created a "color split": any function using the event loop required callbacks, making it incompatible with synchronous interfaces. Since KaririCode targets PHP 8.4+, being fiber-first is not optional — it is mandatory for competitive positioning.

## Decision

### Suspension Object

A `Suspension` class that bridges callback-based event loops with Fiber-based cooperative multitasking. It detects the execution context automatically:

- **From `{main}`**: `suspend()` starts the event loop (via `$runLoop` closure) and blocks until `resume()` or `throw()` is called, which triggers `$stopLoop`.
- **From a Fiber**: `suspend()` calls `\Fiber::suspend()`, returning control to the loop. `resume()` calls `$fiber->resume()`.

### Factory Method

`EventLoop::createSuspension()` creates a new `Suspension` wired to the loop's `run()` and `stop()` methods. Each `Suspension` is single-use (one suspend/resume cycle), matching Revolt's semantics.

### Why Standalone Object

Revolt embeds suspension logic inside `DriverSuspension` which is tightly coupled to `AbstractDriver`. By extracting `Suspension` as a standalone class:

1. It can be tested without a running event loop
2. It can be composed with cancellation tokens
3. It can be used by libraries that receive the loop via DI

## Alternatives Considered

1. **Await/Async functions** (PHP RFC `true_async`): Not yet in PHP core. When it lands, `Suspension` will wrap it transparently.
2. **Generator-based coroutines**: Obsolete since PHP 8.1 Fibers.
3. **Implicit suspension** (Revolt's `EventLoop::createSuspension()`): We provide the same factory but as an instance method, not a static global.

## Consequences

- Synchronous-style async code: `$result = $suspension->suspend()` instead of `$future->then(fn($v) => ...)`
- No "color split" — async functions have the same signature as sync functions
- Single-use: `resume()` or `throw()` can only be called once per `Suspension`
- `LogicException` on double-resume protects against race conditions
- The `Future/Deferred` system is preserved for callback-based patterns but `Suspension` is the recommended primitive

## Amendment — 2026-10-01

The `Future`/`Deferred` types were removed in 4.2.0, before the first release: nothing in the stack used
them, `kariricode/async`'s `Promise` is the ecosystem's promise, and two `Deferred` classes with opposite
settlement semantics (synchronous here, loop-deferred there) invited reentrancy bugs. `Suspension` is the way to wait.
