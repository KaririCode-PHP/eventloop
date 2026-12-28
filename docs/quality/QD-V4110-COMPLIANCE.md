# QD-V4110-COMPLIANCE: kariricode/eventloop

Quality record of version 6.1.0 against KaririCode Specification 4.11.0 (§29.4).
The gates ran on 2026-12-28 on revision [`96e13fab4`](https://github.com/KaririCode-PHP/eventloop/commit/96e13fab4ca8521b2e8841c304757a59e7a59e93),
with PHP 8.4.29, the official KaririCode DevKit 1.15.0 (`kcode.phar`, SHA-256
`27d68088e0d467b7c1f2a3349dab10608198415d88ef086192c7b56169a1bc9a`) and the tools locked in `devkit.lock`.
The commits after it add these results and corrections of documents, and change nothing else.

- **Status: PASS** (G1, G4 and G5)

**Standards:** Specification 4.11.0; ARFA 1.3 level 1; ASVS 5.0 level 1 (`composer.json`, `extra.kariricode`).

G6, the security gate of §24, runs on the exact commit of the release, so its result cannot be
in this file: the GitHub release carries its evidence.

## Gates (§29.1)

| Check | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Static analysis | `composer phpstan` | level max, no error, no baseline | no error | pass |
| Code style | `composer cs-check` | no file to fix (`@PER-CS3x0`) | 0 of 65 files | pass |
| Complexity | `composer complexity` | budgets of §13, cognitive complexity included | 183 methods within the budgets, 0 accepted | pass |
| Algorithmic cost | `composer perf-audit` | no finding outside the baseline (§13.3) | 37 files, 0 findings, 0 accepted | pass |
| Instruction counts | `kcode perf:cachegrind` | required on the request path or with a stated performance number (§13.4) | none declared: the README states no performance number, and an application runs the loop in a worker or for the concurrent work of some requests, not for every request (E-078) | not applicable |
| Unit tests | `composer test` | every suite passes; no failure, warning, deprecation or risky test | 583 tests, 14,059 assertions | pass |
| Coverage | `kcode test --coverage` | §19.5: 90% of the domain, 80% overall | lines: 99.80% (495 of 496), domain 99.67% (301 of 302); branches: 97.67% (461 of 472), domain 97.23% (316 of 325) | pass |
| Mutation | `composer mutation` | MSI and covered-code MSI at least 80% (§19.4) | covered-code MSI 96%, 521 mutants, 16 not detected | pass |
| Conformance | `composer test-conformance` | the rules of §29.2 pass | 417 tests, 1,322 assertions, part of the suite above | pass |
| Type coverage | `composer psalm` | error level 1, no error, no baseline | no error | pass |
| Security | `composer security` | no advisory, no secret, the fail-closed suite passes (§24) | no advisory in the project and toolchain locks, 0 secrets, 24 fail-closed tests | pass |
| Specification | `kcode spec:check` | nothing failed | 8 checks passed, 0 warnings | pass |
| Examples (§17.3) | `kcode docs:examples:run` | every example that is not illustrative runs | 38 run, 4 illustrative | pass |

## Reproduction

[CI run 52399483920](https://github.com/KaririCode-PHP/eventloop/actions/runs/52399483920) ran every check above except coverage,
which CI does not repeat. Coverage ran on the same revision in a container without network, with PCOV for lines and Xdebug for branches, PHP 8.4.27: `kcode test --coverage`, and PHPUnit with `--path-coverage`.

## Not automated

An independent reviewer decided these gates on 2026-12-28, on revision
`96e13fab4ca8521b2e8841c304757a59e7a59e93`. The reviewer is an AI agent (Claude) that wrote
none of the changes. Another such agent had reviewed the library in depth before.

| Gate | Decision | What it rests on |
|---|---|---|
| G2, the content: C1–C5 of §17.1, the README rules of §17.2, and whether each document serves its kind (§17.6) | Accepted | This review read the 6.1.0 section of the changelog and every changed part of README, SECURITY.md and SPEC-001 against the code, and ran the server example of the README with 1,100 clients: the ones beyond the limit were refused and closed, and the others were served. It had two visible effects of the corrections on stop() and isRunning() added to the changelog and the limits for stream filters and cancelled timers added to the README. |
| G3: a manual review for P0 issues | Accepted, no P0 | Both defects of the earlier review were reproduced on 6.0.1 and are gone: a connection the loop cannot watch is refused and the others go on, and a very distant timer no longer stops the others. 2,100 random programs with 480,000 callbacks ran in the same order at the same times on 6.0.1 and on this revision, apart from timers due within the same microsecond; 4,500 programs with exceptions, stop(), waits and misuse lost no callback, never waited after stop() and left nothing registered. Idle loops use no more processor time than before, no wake-up from another process was missed, and memory does not grow. |
| G4: the declared levels have evidence | Accepted | All four rows of the ASVS 5.0 map in SECURITY.md were checked against the code: the 20 tests they name exist, the 24 tests of the fail-closed group pass, and the claims on times, streams, signals and a loop that does not spin were also shown with separate probes on PHP 8.4. |

The decision covers the commits after that revision as well: they add 8 corrections of documents in the reviewer's own words and this record,
and change nothing else.

This review ran on Linux with PHP 8.4.21; it does not cover macOS, Windows, TLS streams or adapters of other packages, and it did not repeat the complete test suite, static analysis or mutation testing. The loop tests of kariricode/queue and the core tests of kariricode/async pass with this revision. One process still serves at most about a thousand connections, because the package waits with stream_select(). When a watched stream becomes unusable outside the loop's control, run() ends with an exception that does not yet name the stream; that and four smaller points are kept in a public issue.
