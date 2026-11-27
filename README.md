# KaririCode\EventLoop

> Part of the KaririCode Framework — ARFA 1.3, Spec V4.0 (conformance level 1).

Event loop for PHP 8.4: timers, stream and signal watchers, fiber-aware
suspensions and cooperative cancellation, behind one `EventLoop` contract.
The native adapter uses `stream_select()`; a Swoole adapter is used when the
extension (5.0 or later) is loaded.

## Why KaririCode\EventLoop

- **One callback registry** — every watcher gets an ID that can be
  cancelled, disabled, re-enabled, referenced or unreferenced; `run()`
  returns when only unreferenced watchers remain.
- **Suspensions inside and outside fibers** — inside a fiber, `suspend()`
  yields to the loop; in `{main}` it runs the loop until the suspension is
  resumed.
- **Cancellation as a value** — `CancellationSource`, `TimeoutCancellation`
  and `CompositeCancellation` produce tokens that other components listen to.
- **No runtime dependencies**, with an optional metrics decorator for
  `kariricode/async-primitives`.

### When not to use it

If your application already runs on Revolt or ReactPHP, keep their loop:
libraries of those ecosystems expect it.

## Installation

```bash
composer require kariricode/eventloop
```

Optional: `ext-pcntl` for signal watchers, `ext-swoole` for the Swoole
adapter, `kariricode/async-primitives` for `LoopMetricsBridge`.

## Quick Start

```php
use KaririCode\EventLoop\LoopFactory;

$loop = LoopFactory::create(); // one per process or worker, passed to what needs it

$loop->delay(0.5, static function (): void {
    echo "half a second later\n";
});

$tick = $loop->repeat(1.0, static fn () => print "tick\n");
$loop->delay(3.5, static fn () => $loop->cancel($tick));

$loop->run(); // returns when no referenced watcher is left
```

There is no process-wide loop: state kept in statics leaks across requests
on persistent runtimes (Spec V4.3.3 §12), so the loop is created once and
passed explicitly. Type against `EventLoop` (the contract) for testability.

## Suspensions

```php
$suspension = $loop->createSuspension();

$loop->delay(0.1, static fn () => $suspension->resume('socket ready'));

echo $suspension->suspend(); // "socket ready"
```

## Cancellation

```php
use KaririCode\EventLoop\Cancellation\CancellationSource;

$source = new CancellationSource();
$source->token->onCancel(static function (\Throwable $reason): void {
    echo $reason->getMessage(); // "shutdown requested"
});

$source->cancel('shutdown requested');
```

`TimeoutCancellation($loop, 2.0)` cancels its token after two seconds.

## Metrics

`Integration\LoopMetricsBridge` decorates any `EventLoop` and publishes the
`eventloop.timer.active`, `eventloop.stream.active` and
`eventloop.signal.active` gauges plus registration counters to an
AsyncPrimitives `MetricsCollector`. It implements the full contract, so it can be
passed wherever a loop is expected.

## Error Codes

| Code | Exception | Factories |
|---|---|---|
| 2000 | `LoopNotRunningException` | `notRunning()` |
| 2002 | `EventLoopException` | `suspensionAlreadyResumed()` |
| 2050 | `InvalidCallbackException` | `notFound()` |
| 2060 | `CancelledException` | `cancelled()` |
| 2061 | `EventLoopException` | `invalidComposite()` |
| 2200 | `InvalidStreamException` | `invalid()` |
| 2400 | `AdapterUnavailableException` | `unavailable()` |

Ranges: 2000–2009 lifecycle, 2050–2059 callbacks, 2060–2069 cancellation,
2100–2199 timers, 2200–2299 streams, 2300–2399 signals, 2400–2499 adapters.

## Ecosystem Position

```
kariricode/eventloop ◄── kariricode/async  (require)
                     ◄── kariricode/queue  (suggest: EventLoopWorker, CancellationBridge)
         └─────────► kariricode/async-primitives (suggest: LoopMetricsBridge)
```

## Architecture

```
src/
├──               LoopDriver, LoopFactory
├── Adapter/      AdapterFactory, LoopBackend, NativeAdapter, SwooleAdapter
├── Callback/     CallbackEntry, CallbackRegistry, CallbackType
├── Cancellation/ CancellationSource, CancellationToken, CompositeCancellation, TimeoutCancellation
├── Contract/     EventLoop, LoopAdapter
├── Exception/    AdapterUnavailableException, CancelledException, EventLoopException, InvalidCallbackException, InvalidStreamException, LoopMisuseException, LoopNotRunningException
├── Fiber/        FiberLocal, Suspension
├── Integration/  LoopMetricsBridge
├── Signal/       SignalWatcher
├── Stream/       StreamWatcher
├── Timer/        TimerEntry, TimerScheduler
```

Design decisions: `docs/adr/`. Specifications: `docs/spec/SPEC-001` … `SPEC-005`.

## Errors

Every exception implements exactly one family of `kariricode/contract`
(Spec V4.3.3 §8.4): `Configuration` (6), `Runtime` (1), `NotFound` (1); codes stay in 2000–2499. Catch the family to
decide a response or a retry: only `Runtime` failures may succeed when
repeated, and the default retry predicate repeats nothing else.

## Development

Tool configuration lives at the repository root (Spec V4.3.3 §31), and every
quality-gate check is a Composer script (§29.1):

```bash
composer install
composer check       # PER-CS, PHPStan max, Psalm level 1, complexity, tests, conformance
composer infection   # mutation testing, MSI >= 80% (needs pcov or xdebug)
composer security    # composer audit --locked
composer sbom        # CycloneDX 1.5 SBOM from composer.lock
```

- `composer.lock` is committed once `kariricode/contract` 2.11 and `kariricode/async-primitives` are published; until then Composer cannot resolve them.
- Psalm runs at level 1 against a baseline of 21 known issues
  (`psalm-baseline.xml`); the gate is met when the baseline is empty.
- Types marked `@internal` are implementation details, outside the SemVer promise.
- CI pins every action to a full commit SHA (`.github/workflows/ci.yml`).

## Metrics

Measured on 2026-09-30 (PHP 8.4.23):

| Item | Value |
|---|---|
| Source | 33 files, 2,796 non-blank lines |
| Tests | 450 tests, 8060 assertions |
| Static analysis | PHPStan level max: 0 errors · Psalm level 1: 21 baseline issues |
| Runtime dependencies | none |
| Error codes | 8 exception types/factories, range 2000–2499 |

## License

MIT
