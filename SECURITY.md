# Security Policy

## Policy boundaries

This policy covers official KaririCode releases and this repository's
published material. An upstream flaw is in scope even if first found in a
downstream application. Use synthetic data in reports; do not send credentials,
customer data, or production dumps.

Application teams review their integrations and operate their own deployments.
This policy does not offer incident response for third-party systems, a fixed
service level, or any additional warranty. It does not change the applicable
license, separate written agreements, or rights and obligations under
applicable law. This policy is not permission to test any system.

## Supported versions

| Version | Supported |
|---|---|
| 6.x | yes |
| 5.x | no |
| < 5.0 | no |

## Reporting a vulnerability

Report it privately through GitHub's
[security advisories](https://github.com/KaririCode-PHP/eventloop/security/advisories/new),
or by e-mail to [security@kariricode.org](mailto:security@kariricode.org). Please do not open a public
issue.

## Risk-based remediation targets

For supported releases, a confirmed vulnerability in this package, in a runtime
dependency or in the tools that build a release is corrected within these
calendar days, counted from the day its severity is confirmed (ASVS 5.0 V15.1.1):

| Priority | Remediation target |
|---|---|
| Critical or actively exploited | Immediate triage; within 7 days |
| High | Within 30 days |
| Medium | Within 90 days |
| Low | Within 180 days |

They are targets, not guarantees. Specification §24.6 applies as well: a report is
acknowledged within 7 days and triaged within 14, in private, and disclosure is
coordinated. A stricter deadline of another policy comes first. An exception
records its reason, the mitigation, an owner and an expiry date.

## Threat model

The loop runs inside the application's own process and calls the
application's callbacks. Its inputs are the application's registrations:
times, streams the application opened, signal numbers and callables. Data
read from a stream is never interpreted by the loop; the callback reads it.

| Threat | Defence |
|---|---|
| A process ended by a signal handler that cannot exist | SIGKILL, SIGSTOP and out-of-range numbers are refused before PHP would end the process (2301); without ext-pcntl every signal is refused (2300) |
| Reentrancy: a signal callback running in the middle of another callback, on half-updated state | the pcntl handler only records the signal; callbacks run on the loop, between callbacks, and asynchronous signals are never turned on (ADR-006) |
| Another component's signal handling broken by the loop | the handler that was installed before is put back when the last callback for a signal goes; a loop that watches no signal never dispatches the process's signals |
| A loop that never ends, or spins a core: a callback that cannot fire, a closed stream, a self-deferring callback, a callback that throws, a callback that runs or suspends the loop itself, signals with nothing else to wait for | refused registrations leave nothing behind; closed streams have their callbacks cancelled; deferred callbacks deferred by deferred callbacks wait for the next tick; an exception that leaves `run()` loses no other callback, so the next `run()` goes on with them and returns when none is left; until `run()` has returned, a callback that calls it, or that suspends outside a fiber of its own, is refused (2004, 2002); with only signals watched a tick sleeps |
| One connection too many stops all of them: a descriptor numbered FD_SETSIZE or above makes `stream_select()` fail for every stream | the stream is refused when it is registered (2200) and the others are still served; a select that fails later without a signal, or leaves a stream out, ends `run()` with the same exception, which names the callbacks to cancel, instead of spinning |
| Unbounded timers from untrusted times | negative, infinite and NAN times are refused (2100); a finite one, however large, does not hold back the other timers |
| A stale waiter resumed with another request's value | a suspension is single-use: resuming it twice or suspending it again throws (2000, 2001) |
| Listener leaks on long-lived cancellation tokens | `onCancel()` returns a subscription id, and `CompositeCancellation::dispose()` unsubscribes from its sources |
| Errors hidden by suppression | no `@`: a handler scoped to that one call discards the warnings of `stream_select()`, and a wait that failed for another reason than a signal is thrown (2200) |
| Log injection through exception messages | messages are fixed text; a callback id or cancellation reason is typed data on the exception, never text of its message (ADR-013) |
| State shared across requests on persistent runtimes | no static state and no process-wide loop (ADR-007); a `FiberLocal` value assigned outside a fiber stays until `clear()`, which a worker calls between requests |

Out of scope, by design:

- Isolation between callbacks: they run in one process and one thread,
  and a callback that blocks or never returns stalls the loop.
- Protection against a callback that consumes a stream another callback
  also watches; that is the application's protocol.
- Serving more connections than `stream_select()` can watch: a descriptor
  numbered FD_SETSIZE or above (1024 on most builds) is refused (2200), and the
  application closes that connection (ADR-010).
- Secrets: the loop stores no credentials and reads no data.

## ASVS 5.0 requirement map

The package declares level 1; level 2 rows are listed where the package already
helps. ASVS verifies applications, so each row names what the package does
and what stays with the application; the threat model above gives the
reasoning. Requirement texts:
[OWASP ASVS 5.0.0](https://github.com/OWASP/ASVS/tree/v5.0.0).

| Requirement | Level | What the package does | Left to the application | Evidence |
|---|---|---|---|---|
| V2.2.1 input validation | 1 | negative, infinite and NAN times are refused (2100), and a finite one, however large, does not hold back the other timers; SIGKILL, SIGSTOP and out-of-range signal numbers are refused before PHP would end the process (2301); a value that is not an open stream, and a stream that `stream_select()` cannot watch, are refused (2200); a refused registration leaves nothing behind | — | `aDelayMustBeAFiniteNumberOfSecondsZeroOrMore`, `aTimerFarInTheFutureDoesNotHoldBackTheOthers`, `aTimeoutMustBeAValidDelay`, `uncatchableSignalsAreRefusedBeforePhpEndsTheProcess`, `onlyOpenStreamResourcesAreAccepted`, `aStreamWithoutADescriptorIsRefusedInBothDirections`, `aClosedStreamCannotBeEnabledAgain`, `aRefusedRegistrationLeavesNothingBehind` |
| V15.2.2 resource-demanding functionality | 2 | a tick waits for the next timer but not past it, and with only signals watched it sleeps; a stream beyond the limit of `stream_select()` is refused and the others are still served (2200), and a select that fails without a signal ends `run()` instead of spinning; closed streams have their callbacks cancelled; `CompositeCancellation::dispose()` unsubscribes from its sources | keep callbacks from blocking: one blocked callback stalls the loop; close a connection whose stream was refused | `onlySignalsWatchedMeansWaitingNotSpinning`, `aTickWaitsForTheNextTimerButNotPastIt`, `aDescriptorAboveTheLimitOfSelectIsRefusedAndTheOthersAreServed`, `aSelectThatFailsWithoutASignalEndsTheTick`, `closingAWatchedStreamCancelsItsCallbacks`, `aStreamClosedWhileItsCallbackIsDisabledIsForgotten`, `aDisposedCompositeLeavesItsSourcesAlone` |
| V16.4.1 log injection | 2 | messages are fixed text; a callback id or cancellation reason is typed data on the exception, never text of its message (ADR-013) | escape `$callbackId` and `$reason` before logging them | `controlCharactersOfTheCallerNeverReachAMessage` |
| V16.5.3 fail securely | 2 | a suspension is single-use, so a stale waiter is never resumed with another request's value (2000, 2001); errors are never suppressed with `@`; the signal handler installed before is put back when the last callback for a signal goes | — | `resumingTwiceIsMisuse`, `sourceAvoidsSuppressionAndDebugConstructs`, `theLastRemovalPutsBackThePreviousHandler` |

Shared state across requests on persistent runtimes: the package declares
no static properties or variables and keeps no process-wide loop
(`stateIsWriteProtectedAndNeverStatic`).

The tests that inject a fault or an invalid value and expect a refusal form the
`fail-closed` group: `kcode test --group=fail-closed` runs them alone, and
`composer security` includes them.

## Supply chain

- Runtime dependencies: `kariricode/contract` (the exception families),
  `kariricode/exception` (the bases of the exceptions) and
  `kariricode/async-primitives` (the metrics collector of `LoopMetricsBridge`),
  which brings `psr/clock`. The PHP extension pcntl is optional, for signals.
- `composer.lock` and `devkit.lock` are committed. `composer security` audits the
  runtime and the toolchain, scans the tree for secrets and runs the fail-closed
  tests.
- `composer sbom` writes a CycloneDX 1.5 document from both locks; CI keeps it as
  a build artifact, and since 6.1.0 the GitHub release has it as an asset.
- CI checks the SHA-256 of KaririCode DevKit before it runs, pins every action by
  its full commit SHA and runs the dependency review on pull requests.
- Each release is a signed tag (Specification 4.11.0 §32.2).
