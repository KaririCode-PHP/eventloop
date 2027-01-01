# Changelog

All notable changes to this package are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the package
follows [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- `InvalidStreamException::$callbackIds` names the callbacks of the streams that `run()` can no longer watch. Cancel
  them and call `run()` again; before, an application had to try its streams one by one.

### Changed

- A tick with deferred work queued and no stream watched no longer gives the processor away with `usleep(0)`. A loop
  that only runs deferred callbacks makes about 270,000 ticks a second, where it made 14,000. A callback that always
  defers itself now keeps a core busy: poll with `repeat()` or `delay()`.
- A stream callback that threw comes last from then on, and the next dispatch begins with the other direction. One
  that always threw kept the streams registered after it from being served when no error handler was set.

### Fixed

- A stream that gets a filter while it is watched ends `run()` with `InvalidStreamException` (2200). Its callbacks
  never ran again, without a word, or `run()` ended with PHP's `ValueError` when it was the only one.
- Cancelled timers leave the heap when they outnumber the live ones. About 300 bytes of each stayed until its time
  would have come: a process that set and cancelled 100,000 timeouts of an hour kept 30 MB.

### Documentation

- The README, under *Compatibility*, ADR-002, ADR-003, ADR-006 and ADR-010 name what
  6.1.0 refuses, or does in another way than 6.0.1, as exceptions to the compatibility
  promise: with streams, after `stop()`, for a callback that suspends directly, and
  after an exception has left `run()`.
- SECURITY.md describes the supply chain: why each runtime dependency is needed, how
  the locks are audited, how the SBOM is written and how releases are signed.

## [6.1.0] — 2026-12-28

### Security

- One connection too many could stop a whole server. A stream whose descriptor is
  numbered 1024 or above on most builds made `stream_select()` fail for every
  stream: no stream callback ran any more, nothing was reported, and the loop
  used a whole core. `onReadable()`, `onWritable()` and `enable()` now refuse
  that stream with `InvalidStreamException` (2200), and the others are still
  served. In a server, catch the exception where you register a connection, and
  close that connection ([Streams](README.md#streams)). A process that may not
  open more than 1024 files (`ulimit -n`) was not affected.
- A delay, interval or timeout of about 9.2e12 seconds or more could stop every
  other timer of the loop. A finite time, however large, no longer holds back
  the others. A program that takes such a time from outside, for example from a
  response header, needs only the update.

### Fixed

- A stream without a descriptor, such as `php://memory`, is refused with
  `InvalidStreamException` (2200) when you register it. Alone it ended `run()`
  with a `ValueError`; next to a socket its callback never ran.
- After the exception of a callback left `run()`, the loop can run again. The
  other callbacks deferred for the same tick were lost, and the next `run()`
  used a whole core and never returned; a `repeat()` that threw never ran
  again; and other callbacks missed a signal that had arrived. Nothing is lost
  now.
- A suspension of {main} whose wait an exception ended no longer stops a later
  `run()` when it is resumed.
- A cancelled timer lets go of its callback at once. It kept the callback, and
  what the callback used, until its time came: a server that gives each request
  a timeout of 30 s held the requests of the last 30 s, although all were done.
- A stream callback that is disabled when its stream closes is cancelled at the
  next tick, like an enabled one. It stayed registered for ever: a server that
  disables the callback of a slow client kept each connection that closed
  meanwhile in memory. After that tick `enable()` throws
  `UnknownCallbackException` (2050) for it; before, as ever,
  `InvalidStreamException` (2200). Catch both where you enable a callback whose
  stream may be gone.
- After `stop()`, a callback could start the loop again, with `run()` or with a
  suspension in {main}, before the first `run()` had returned; with a repeat as
  the only work the loop then never ended and used a whole core. Both are refused
  as they are before `stop()`: `RunWhileRunningException` (2004) and
  `MainSuspendedWhileRunningException` (2002). `isRunning()` is true until `run()`
  has returned; it was false right after `stop()`, so code that asks it to learn of
  a `stop()` needs a flag of its own.
- `stop()` ends the wait of the current tick. When another timer or stream was
  registered, a suspension in {main} came back up to 50 ms after it had been
  resumed, each time. A program that calls `run()` over and over, with a `stop()`
  in each turn, and rested in that wait now has to wait by itself; otherwise it
  uses a whole core.
- When `run()` itself was called in a fiber, a callback that called `suspend()`
  directly parked the loop, and none of its callbacks ran until something outside
  the loop resumed that suspension. It is refused with
  `MainSuspendedWhileRunningException` (2002): start a fiber in the callback and
  suspend there.

### Added

- `Suspension` takes an optional fourth argument, `$loopRunsHere`. An `EventLoop`
  of your own that passes it gets the refusal of a callback that would park the
  fiber the loop runs in.

### Changed

- **`kariricode/exception` ^3.0 is required.** 2.x is no longer accepted, because its support ends.
  Exception 3.0 changes no class, family, code or message of the exceptions of this package. Only code that
  uses `InvalidCodeBlockException`, `InvalidErrorCodeTableException` or `InvalidFailureException` of
  `kariricode/exception` may have to change: 3.0 replaces the last two by six classes, and every one is
  built by a named constructor. See its
  [upgrade guide](https://github.com/KaririCode-PHP/exception/blob/main/UPGRADE.md#upgrading-from-2x-to-30).
- The tests that expect a refusal form the `fail-closed` group, which
  `composer security` runs.
- Adopt KaririCode DevKit 1.15.0 and its first-party cognitive
  complexity checks (Specification 4.10.1, E-099), replacing the abandoned
  external rule. CI PHAR pins and the tool lock are updated; the analysis
  scope and complexity limits are unchanged.
- The package declares KaririCode Specification 4.11.0 (`extra.kariricode.spec`), and its quality
  record is [QD-V4110-COMPLIANCE](docs/quality/QD-V4110-COMPLIANCE.md). CI runs the gates with
  KaririCode DevKit 1.15.0, pinned by version and SHA-256.

### Documentation

- The README opens with what the library is for, its use cases and its feature
  families (Specification 4.11.0 §17.2, E-101).
- README, SPEC-001 and SECURITY.md say that a `FiberLocal` value assigned outside
  a fiber stays until `clear()`: a worker that handles its requests there must
  call it between them.
- The README says that a stream callback the loop cancelled stays in the gauge
  `eventloop.stream.active` until you `cancel()` it through the metrics bridge.

## [6.0.1] — 2026-12-20

### Documentation

- Route private vulnerability reports to security@kariricode.org and clarify the
  support boundaries in `SECURITY.md`. No runtime changes.

## [6.0.0] — 2026-12-18

Conformance with KaririCode Specification 4.8.1: one final class per
failure, one named constructor per rule, and no message that repeats an id
or a value the caller gave (ADR-013). Codes and families keep their
meaning.

### Changed

- **Breaking:** each `EventLoopCode` case has its own final class, whose
  private constructor fixes the code: `LoopMisuseException` (2000–2004,
  2100, 2450), `CancelledException` (2400–2401) and
  `UnsupportedSignalException` (2300–2301) become the interfaces of their
  blocks, so a `catch` of them keeps working, and 11 classes take their
  codes, such as `RunWhileRunningException::notReentrant()` and
  `OperationTimedOutException::after($seconds)`. The README maps each code
  to its class and named constructor.
- **Breaking:** the reason of a cancellation, the id of an unknown callback,
  a signal and the tokens of a composite are typed data on the failure
  (`$reason`, `$callbackId`, `$signal`, `$tokens`), no longer text of the
  message (E-047).
- The inline overrides of `src/` name the tool limitation they work around
  (E-077).
- Tests carry `#[Test]` and no `test` prefix (§19.8); `ExceptionShapeTest`
  and `TestNamesTest` check §8.4 and §19.8.

### Added

- Devkit 1.9.0 in CI, pinned by its SHA-256.

## [5.0.0] — 2026-12-17

The folders of `src/` follow the project structure of the KaririCode
Specification (§31). No behaviour changes: the moved classes keep their
names and their code, and only their namespaces change.

### Changed

- **Breaking:** only the roles of §31 stay at the top of `src/`
  (`Contract`, `ValueObject`, `Core`, `Configuration`, `Exception`,
  `Event`, `Integration`, `Provider`, plus `Enum` and `Attribute`); the
  folders of the domain move under `Core/`. Update the imports:

  | 4.x | 5.0 |
  |---|---|
  | `KaririCode\EventLoop\Adapter\` | `KaririCode\EventLoop\Core\Adapter\` |
  | `KaririCode\EventLoop\Callback\` | `KaririCode\EventLoop\Core\Callback\` |
  | `KaririCode\EventLoop\Cancellation\` | `KaririCode\EventLoop\Core\Cancellation\` |
  | `KaririCode\EventLoop\Fiber\` | `KaririCode\EventLoop\Core\Fiber\` |
  | `KaririCode\EventLoop\Signal\` | `KaririCode\EventLoop\Core\Signal\` |
  | `KaririCode\EventLoop\Stream\` | `KaririCode\EventLoop\Core\Stream\` |
  | `KaririCode\EventLoop\Timer\` | `KaririCode\EventLoop\Core\Timer\` |

- The tests mirror the new folders.
- Every method call, static call and `new` with three or more arguments
  in `src/` names them (§30): 11 calls.
- Requires kariricode/async-primitives ^5.0, which moved its folders the
  same way.
- The lock moves to kariricode/async-primitives 5.0.0,
  kariricode/contract 2.16.1 and kariricode/exception 2.1.12.

### Added

- `tests/Conformance/ProjectStructureTest.php` keeps the folders of
  `src/` and `tests/` to §31, and `NamedArgumentsTest.php` keeps the calls
  to §30, on every run.

## [4.2.1] — 2026-12-16

Declares KaririCode Specification 4.6.0, with one fix inside the loop.
Nothing in the public API is added, removed or renamed.

### Changed

- `composer.json` declares KaririCode Specification 4.6.0
  (`extra.kariricode.spec`), and `docs/quality/QD-V460-COMPLIANCE.md`
  records the gates it asks for.
- Every public type carries one tier of Specification §32.3 (`@api` or
  `@internal`); the README gains the Compatibility and Limits sections.
- The PHP examples of the README run in CI (`kcode docs:examples:run`).
- CI runs KaririCode Devkit 1.8.0 with the Specification 4.6 gates
  (`spec:check`, `perf:audit`), installs kcode with a verified checksum
  and pins every action by commit SHA.
- The README follows the KaririCode layout, with one license line.
- The composer scripts run kcode's shared checks (complexity, secret scan
  with its self-test, SBOM) in place of the copies under `tools/`.
- `SECURITY.md` maps the package to OWASP ASVS 5.0.

### Fixed

- Draining the microtask queue costs time linear in its length: the queue
  is an `SplQueue`, no longer an array shifted from the front
  (KC-PERF-003).

## [4.2.0] — 2026-11-27

First published release. The code is the reviewed 4.2.0 (2026-09-30),
which was delivered but never published, brought to KaririCode Spec V4.3.3
before publication; the changes below are relative to it. The earlier
history is summarised under "Before publication".

### Fixed

- **`disable()` did not stop a callback.** It only flipped a flag, so a
  disabled timer, stream or signal callback kept running. A disabled
  callback is now taken off its watcher and put back by `enable()`; an
  enabled delay starts its full delay again (ADR-002).
- **A second callback on one stream hung `run()`.** The stream watcher kept
  one callback per stream: a second `onReadable()` replaced the first, whose
  entry stayed registered and referenced, so `run()` never returned, and
  `cancel()` of a stream callback left it on the watcher. Watchers are keyed
  by callback id, and several callbacks may watch one stream.
- **A stream closed while watched made `run()` throw** a `ValueError` from
  `stream_select()`. The callbacks of a closed stream are cancelled at the
  end of the tick, and no callback is called with a closed stream.
- **Suspensions.** One resumed before `suspend()` threw "already resumed"
  instead of returning the value; `suspend()` in {main} from inside a loop
  callback ran the loop a second time; and when the loop ran out of work
  before `resume()`, `suspend()` returned null as if resumed. The first now
  returns the value, the others throw 2002 and 2003 (ADR-003).
- **`TimeoutCancellation` held `run()`** for its whole timeout after the work
  was done; its timer is unreferenced. A `CompositeCancellation` subscribed
  to its tokens for good, so a long-lived shutdown token gained a listener
  per request; `dispose()` unsubscribes. A composite over an already
  cancelled token now carries that token's reason, and a listener that
  throws no longer stops the others (ADR-004).
- **Signals.** Callbacks ran inside the pcntl handler, in the middle of
  other callbacks, after asynchronous signals were turned on for the whole
  process; they now run on the loop. With only signals watched, the loop
  spun a core; it sleeps. SIGKILL and SIGSTOP made PHP end the process and
  an out-of-range number escaped as `ValueError`; both are refused (2301).
  Without ext-pcntl `onSignal()` registered a watcher that could never fire
  and kept `run()` alive; it is refused (2300). The last callback for a
  signal puts back the handler that was there before (ADR-006).
- **`stream_select()`** was retried on EINTR by asking
  `pcntl_get_last_error()`, which reports pcntl calls, not the select, and
  its warning was hidden with `@`. An interrupted select ends the wait, the
  signal is dispatched right after it, and a scoped error handler replaces
  `@`.
- **Times were not checked.** A negative delay ran at once and an infinite
  or NAN one held `run()` for good. Such times are refused (2100), and a
  refused registration leaves nothing registered.
- **`run()` inside `run()`** ended the outer loop; it throws 2004.
- **Deferred callbacks that defer themselves** held the loop in one tick;
  callbacks deferred while deferred callbacks run wait for the next tick.

### Changed

These break code written against the reviewed 4.2.0, which was never
published:

- Exceptions extend the kariricode/exception bases with codes from
  `EventLoopCode` (block 2000–2499, prefix EL, ADR-008); the abstract
  `EventLoopException`, `LoopNotRunningException`,
  `AdapterUnavailableException` and `InvalidCallbackException` are gone
  (the last is `UnknownCallbackException`, 2050). Messages start with
  `[EL_<code>]`. `kariricode/exception` ^2.0.2 is a runtime dependency.
- The ReactPHP aliases (`addTimer`, `addPeriodicTimer`, `cancelTimer`,
  `futureTick`, `addReadStream`, `addWriteStream`, `removeReadStream`,
  `removeWriteStream`, `addSignal`, `removeSignal`) are removed: they took
  and returned string ids where ReactPHP uses `TimerInterface` (ADR-011).
- `setErrorHandler()` is `handleErrorsWith()` (Spec V4.3.3 §18).
- `cancel()`, `disable()` and `unreference()` ignore an unknown id;
  `enable()` and `reference()` throw `UnknownCallbackException` (2050).
- `FiberLocal::get()` and `set()` are `current()` and `assign()` (§18).
- `CancellationToken::onCancel()` returns a subscription id for the new
  `unsubscribe()`; `CancellationSource::cancel()` takes a reason string;
  `TimeoutCancellation` takes no reason and has no destructor.
- `LoopAdapter::tick()` returns nothing, and `LoopDriver` takes only a
  `LoopBackend`; its `$callbackRegistry` property is gone.
- `CallbackType::Microtask` is removed: microtasks have no id.
- `CallbackRegistry`, `CallbackEntry` and `TimerEntry` are `@internal`.
- kariricode/async-primitives `^4.1` is a runtime dependency, for
  `LoopMetricsBridge` (ADR-012).

### Removed

- `SwooleAdapter` and `AdapterFactory`: the adapter slept with
  `Swoole\Coroutine::sleep()`, which fails outside a coroutine, polled
  streams with `stream_select()` anyway, and was never tested (ADR-010).
- `psalm-baseline.xml`, `infection.json.dist` and `require-dev`: the
  toolchain comes from `devkit.php` (ADR-009).
- SPEC-002 to SPEC-005, folded into a rewritten SPEC-001.

### Added

- `EventLoopCode`, `UnknownCallbackException`, `UnsupportedSignalException`.
- ADR-008 to ADR-012, SECURITY.md, CONTRIBUTING.md and a quality report.
- Quality gates through KaririCode Devkit (ADR-009): PHPStan max over src,
  tests and tools, Psalm level 1 with no baseline, complexity budgets,
  mutation testing, a conformance suite, and CI with the actions pinned by
  commit SHA on PHP 8.4 and 8.5.

### Before publication

Delivered as tarballs and never published:

- **Reviewed 4.2.0 (2026-09-30).** The global `Loop` facade removed
  (ADR-007 supersedes ADR-005); `Future`, `Deferred` and `FutureState`
  removed; timers on the monotonic clock; accessors became properties;
  `getSuspension()` became `createSuspension()`; exceptions implement the
  kariricode/contract families; property-based tests on Eris.
- **4.1.1 (2026-09-30).** `run()` ended by the registry instead of spinning
  on unreferenced watchers; microtasks drained after every callback; a
  periodic timer with interval 0 no longer starved the loop;
  `LoopMetricsBridge` implemented the whole contract.
- **4.1.0 and 4.0.0 (2026-03-01).** The composed loop (scheduler, watchers,
  adapters), the unified callback registry, fiber suspensions and
  cooperative cancellation.

[Unreleased]: https://github.com/KaririCode-PHP/eventloop/compare/v6.1.0...HEAD
[6.1.0]: https://github.com/KaririCode-PHP/eventloop/compare/v6.0.1...v6.1.0
[6.0.1]: https://github.com/KaririCode-PHP/eventloop/compare/v6.0.0...v6.0.1
[6.0.0]: https://github.com/KaririCode-PHP/eventloop/compare/v5.0.0...v6.0.0
[5.0.0]: https://github.com/KaririCode-PHP/eventloop/compare/v4.2.1...v5.0.0
[4.2.1]: https://github.com/KaririCode-PHP/eventloop/compare/v4.2.0...v4.2.1
[4.2.0]: https://github.com/KaririCode-PHP/eventloop/releases/tag/v4.2.0
