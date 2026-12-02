# QD-V433: kariricode/eventloop 4.2.0 — compliance with Spec V4.3.3

**Status:** Measured · **Date:** 2026-11-27 · PHP 8.4.28 with ext-pcntl and ext-posix, PHPUnit 11.5.56, PHPStan 2.3.7, Psalm 6.19.1, PHP-CS-Fixer 3.95.27, Infection 0.35.5, Eris 1.2.1 (all pinned in `devkit.php`, ADR-009)

Reproduce with `composer check` and `composer security`; each number below
comes from that run. Runtime: kariricode/async-primitives 4.1.0,
kariricode/contract 2.12.1, kariricode/exception 2.0.2, psr/clock 1.0.0. The
suites also pass with `composer update --prefer-lowest` (kariricode/contract
2.11.0).

Toolchain amended 2026-12-02: the complexity check, the secret scan and
the SBOM run from KaririCode Devkit 1.3.1 (`kcode complexity`,
`kcode secret:scan` with its self-test, `kcode sbom`), and CI pins kcode
1.3.1 by version and SHA-256. The copies in `tools/` are gone; the tool
versions pinned in `devkit.php` do not change.

## 1. Gates (§29.1)

| Gate | Command | Result |
|---|---|---|
| Style | `composer cs-check` (PER-CS 2.0) | pass: 0 files to fix |
| Static analysis | `composer phpstan` (level max; src, tests, tools) | pass: 0 errors |
| Static analysis | `composer psalm` (errorLevel 1, no baseline) | pass: 0 errors |
| Complexity | `composer complexity` | pass: 164 methods within budget, 0 accepted breaches; cognitive complexity 0 errors |
| Unit and integration | `composer test-unit` | 133 tests, all pass |
| Conformance | `composer test-conformance` | 296 tests, 892 assertions, all pass |
| Coverage | PHPUnit with pcov | lines 99.77% (435 of 436), methods 99.31% |
| Mutation | `composer mutation` (MSI and covered MSI ≥ 80) | pass: MSI 95.81%, covered MSI 95.81% (454 mutants: 378 killed, 51 timed out, 6 errored, 19 escaped) |
| Security | `composer security` | `composer audit --locked`: 0 advisories (runtime and toolchain); secret scan: clean |
| SBOM | `composer sbom` | CycloneDX 1.5, 4 runtime components |

The uncovered line is `onSignal()` refusing every signal without ext-pcntl
(2300); it needs a PHP build without the extension.

The soft budget of 10 public methods is exceeded by the `EventLoop`
contract (17 operations), `LoopDriver` and `LoopMetricsBridge` (the 17 plus
a constructor); the contract is the API of ADR-011.

The 19 escaped mutants are equivalent, or below what a test can measure:

| Mutants | Why they survive |
|---|---|
| 3 casts (`(float)` before a subtraction or a division, `(int)` of a rounded priority) | the result is the same; the casts are there for Psalm's strict operands |
| 2 roundings of a timer's priority (`floor`, `ceil` for `round`) | they move a timer by at most 1 µs relative to another |
| 4 counters stepping down (`--` for `++`) on timer ids, defer activations, cancellation subscriptions and the scheduling order of new timers | ids stay unique; the order of new timers differs only for two timers due in the same microsecond, which no test can arrange |
| `'tmr_' . n` written as `n . 'tmr_'` | the ids stay unique |
| 3 set members stored as `false` instead of `true` (ready streams, pending signals, the bridge's gauges) | only the keys are read |
| the explicit `extract()` of a fired timer, a re-enqueue guard negated | the queue drops entries that are no longer current when it reaches them; only its length differs |
| `try`/`finally` around `stream_select()` unwrapped | `stream_select()` reports failure by warning and `false`, never by throwing, for the streams the watcher passes |
| `$ready > 0` read as `>= 0`, `&&` as `\|\|` | after a timeout PHP empties the arrays, and `false > 0` is false |
| the handler-restore guard fully negated | it still returns the handler for every value PHP can return |

## 2. Rules (§29.2), checked by `tests/Conformance`

| Rule | Result |
|---|---|
| One type per file, strict types, namespace | 26 of 26 types |
| Classes final | 22 of 22 classes |
| Exception families (§8.4) | 5 of 5 classes, one family each, on kariricode/exception bases; named constructors only |
| Codes (registry 2000–2499, prefix EL) | 13 codes, unique, in the module ranges of ADR-008; the row in CODE-BLOCKS.md of kariricode/exception |
| No echo of input (E-047) | fixed messages; callback ids and reasons through `quote()` |
| Zero-argument getters, setters, magic methods (§18) | 0 |
| Static or writable public state (§18) | 0 |
| Untyped constants | 0 |
| Time (§19.2) | timers on the monotonic clock (`hrtime()`); no wall clock, no randomness |
| Error suppression, eval, debug output | 0 |
| Docblocks C1–C5 (§17) | 26 of 26 types; every example parses; types an ADR discusses cite it |
| ADRs with the canonical sections | 12 of 12 |
| Imports (§31) | this package, kariricode/contract and kariricode/exception; kariricode/async-primitives in `Integration/` only |

## 3. Accepted deviations

| # | Item | Reason |
|---|---|---|
| 1 | One `@psalm-suppress MixedArgumentTypeCoercion` in `SignalWatcher` | Psalm types `pcntl_signal_get_handler()` as `int\|string`; the value restored is the handler PHP returned, which `pcntl_signal()` accepted before |
| 2 | `@psalm-suppress PropertyNotSetInConstructor` on seven virtual properties | they are computed by a get hook and store nothing |
| 3 | `CancellationToken::trigger()` public and `@internal`; `CallbackEntry`'s flag mutators public and `@internal` | PHP has no friend classes: the source, the composite and the timeout cancel a token, and only the registry moves the flags (ADR-002, ADR-004) |

## 4. Open items

1. The release tag is created by the GitHub release form and is not signed
   (§32); signing needs the maintainer's key.
2. `stream_select()` cannot watch descriptors numbered FD_SETSIZE or above;
   an adapter on epoll, kqueue or libuv belongs in its own package (ADR-010).
3. Signal handlers are process-wide: one loop per process watches signals
   (ADR-007).
