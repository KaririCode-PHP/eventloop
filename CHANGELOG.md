# Changelog

All notable changes to this package are documented here. The format
follows Keep a Changelog 1.1 and the package uses Semantic Versioning.

## [4.2.0] — 2026-09-30

### Changed (breaking for code that catches the old types)
- Property-based tests (Spec V4.3.3 §19.3) run on Eris (`giorgiosironi/eris`, require-dev only, §19.6);
  each property runs over generated inputs, shrinks a failure to its smallest counterexample, and
  `ERIS_SEED` reproduces a run. Property: every timer fires exactly once, earliest deadline first.
- **Breaking:** `Future`, `Deferred` and `FutureState` are removed (YAGNI): nothing in the stack used them,
  `kariricode/async`'s `Promise` is the ecosystem's promise, and two `Deferred` classes with opposite settlement
  semantics invited reentrancy bugs. ADR-001, ADR-003 and ADR-004 record the amendment.
- Contract interfaces and stateful classes state their non-obvious preconditions and thread-safety
  (Spec V4.3.3 §17, C2), read from the code: `run()` is not reentrant (a nested run ends the outer one),
  `TimeoutCancellation` keeps `run()` alive until it is disposed or fires, a second `addRead()` on a stream
  replaces the first callback. `DocumentationConformanceTest` checks both
  paragraphs.
- Every public class and interface carries an `Example:` (Spec V4.3.3 §17, C4). `ExampleConformanceTest`
  checks that each example parses and that every class it imports exists.
- ADR-005 is now marked superseded by ADR-007; the file still said Accepted.
- The public API is everything not marked `@internal`; internal types are implementation details outside the
  semantic-versioning promise. Types an accepted ADR discusses reference it (Spec V4.3.3 §17, C5), checked by
  `DocumentationConformanceTest`.
- Every type whose code writes, publishes events or metrics, schedules work, blocks or touches process
  state, and every contract interface with operations, documents it in a "Side effects:" paragraph
  (Spec V4.3.3 §17, criterion C3); `DocumentationConformanceTest` enforces it.
- `ClockAndRandomnessConformanceTest` (Spec V4.3.3 §19.2): code reads "now" only through an injected
  PSR-20 clock and randomness only through `Random\Randomizer`; `hrtime()` stays for durations, deadlines
  and timers, which need a monotonic clock that PSR-20 does not provide.
- **Fixed:** timers ran on the wall clock (`microtime()`), so an NTP adjustment could hold every
  timer or fire them all at once; they now use the monotonic clock (`TimerScheduler::now()`).
- **Breaking:** the global `Loop` facade is removed (Spec V4.3.3 §12; ADR-007 supersedes
  ADR-005). Create a loop with `LoopFactory::create()` and pass it; code 2001 (`driverInUse`) is
  retired.
- **Breaking:** accessors became properties: `LoopAdapter::$name`; `LoopDriver::$adapterName`,
  `$callbackRegistry`, `$active*Count`; `LoopMetricsBridge::$active*`; the cancellations' `$token`;
  `Future` and `Deferred` `$state` / `$value` / `$reason`; `TimerEntry::$nextFireTime`;
  `StreamWatcher::$readStreams` / `$writeStreams`; `CallbackRegistry::$callbacks` (was `all()`).
  The registry, watchers and scheduler implement `\Countable`.
- **Breaking:** `EventLoop::getSuspension()` is `createSuspension()`: it builds a new
  `Suspension` on every call, so it is named as the action it is, not as a getter
  (Spec V4.3.3 §8.2, `verbNoun()`).
- Every exception implements one `kariricode/contract` 2.11 family; `EventLoopException` is
  abstract and its factories return `LoopMisuseException` (Configuration).
  `InvalidCallbackException` is NotFound, `CancelledException` Runtime.
  `kariricode/contract` ^2.11 is a runtime dependency.
- **Breaking:** `AdapterFactory::create()` and `createByName()` return a `LoopBackend` instead of
  an array, and `LoopDriver` takes `(?LoopBackend, ?CallbackRegistry)`. Passing only an adapter
  could previously pair it with new watchers it did not drive; the backend keeps them together.
- `composer complexity` exempts constructors of readonly DPO/VO classes from the parameter
  budget and counts a flat `switch`/`match` once (Spec V4.3.3 §5.1, §13, E-025).
- Tooling follows Spec V4.3.3 §29.1, §31 and §32, replacing the Devkit-only setup of
  the previous delivery: root configuration (PHPUnit, PHPStan `max`, Psalm level 1,
  Infection, PHP CS Fixer), quality-gate Composer scripts, `tools/complexity.php`
  (§13 budgets), `tools/sbom.php` (CycloneDX 1.5), CI with SHA-pinned actions,
  `composer.lock` versioned and export-ignored, `extra.asvs` declared (G4).
- PER Coding Style 2.0 applied; `#[\Override]` on every overriding method.
- Exceptions are created only through factories (Spec V4.0), guarded by a conformance test:
  - resuming a `Suspension` twice throws `EventLoopException::suspensionAlreadyResumed()`
    (2002) instead of `LogicException`;
  - `Loop::setDriver()` while the loop runs throws `EventLoopException::driverInUse()`
    (2001) instead of `LogicException`;
  - `CompositeCancellation` with fewer than two tokens throws
    `EventLoopException::invalidComposite()` (2061) instead of `InvalidArgumentException`.

## [4.1.1] — 2026-09-30

### Fixed
- `LoopDriver::run()` spun forever when only unreferenced watchers remained;
  liveness now comes from the callback registry after each tick.
- Microtasks drain after every callback and once more after `stop()`, with a
  re-entrancy guard.
- A periodic timer with interval 0 starved the loop; periodic timers are
  rescheduled after the tick.
- `CancellationSource` and `CompositeCancellation` created `CancelledException`
  through its private constructor.

### Changed
- `Integration\LoopMetricsBridge` implements the full `EventLoop` contract and
  keeps exact gauges across fired, cancelled and removed watchers;
  `snapshot()` is replaced by `activeTimers()`, `activeStreams()`,
  `activeSignals()`.
- Tooling through `kariricode/devkit`; `@package`/`@author`/`@license` tags
  removed; the base exception lists the ecosystem error-code map.

- Type documentation corrected for PHPStan level 9: `CallbackEntry::$value` includes the
  timer ID stored for delay/repeat callbacks; the `CancellationToken` listener type named
  a non-existent global class; Swoole detection reads `phpversion('swoole')`.

### Added
- Integration test for `LoopMetricsBridge`.
