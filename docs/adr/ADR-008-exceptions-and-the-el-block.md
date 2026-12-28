# ADR-008 — Exceptions and the EL Code Block 2000–2499

**Status:** Accepted; the block, the families and the codes stay; the classes and their named constructors amended by ADR-013 (one final class per failure, 6.0.0)
**Date:** 2026-11-27

## Context

The 4.2 review had an abstract `EventLoopException` on `\RuntimeException`
whose own factories returned a subclass, and five concrete exceptions with
integer codes in their constructors (2000, 2002, 2050, 2060, 2061, 2200,
2400). Two of them were never thrown (loop not running, adapter
unavailable), and messages interpolated the caller's values (the callback
id, the adapter name). Misuse the loop can detect — an invalid delay, an
uncatchable signal, `run()` inside `run()`, a suspension in {main} that
nothing can resume — was not reported, or surfaced as PHP warnings and
fatal errors.

KaririCode Spec V4.3.3 §8.4 identifies a failure by its kariricode/contract
family plus a code from the block the ecosystem registry (kariricode/exception,
CODE-BLOCKS.md) gives one package; E-047 forbids repeating input unquoted in
messages.

## Decision

- The registry gives kariricode/eventloop block 2000–2499 under the prefix
  EL; kariricode/exception 2.0.2 lists it, so the constraint is `^2.0.2`.
  No earlier version of this package was published, so the block is laid
  out anew, one range per module; from 4.2.0 on a code is never renumbered
  or reused.
- `EventLoopCode` (an `ErrorCode` enum) holds the codes, one per outcome:

  | Code | Case | Class (family) | Thrown by |
  |---|---|---|---|
  | 2000 | `SuspensionResumedTwice` | `LoopMisuseException` (Configuration) | `resume()` or `throw()` on a settled suspension |
  | 2001 | `SuspensionReused` | `LoopMisuseException` (Configuration) | `suspend()` on a suspension that is suspended or was used |
  | 2002 | `MainSuspendedWhileRunning` | `LoopMisuseException` (Configuration) | `suspend()` called directly by a loop callback, in {main} or in the fiber that runs the loop |
  | 2003 | `LoopEndedWhileSuspended` | `LoopMisuseException` (Configuration) | `suspend()` in {main} when the loop stops first |
  | 2004 | `RunWhileRunning` | `LoopMisuseException` (Configuration) | `run()` from a callback |
  | 2050 | `UnknownCallback` | `UnknownCallbackException` (NotFound) | `enable()` or `reference()` with an id that is not registered |
  | 2100 | `InvalidDelay` | `LoopMisuseException` (Configuration) | `delay()`, `repeat()`: a negative, infinite or NAN time |
  | 2200 | `InvalidStream` | `InvalidStreamException` (Configuration) | `onReadable()`, `onWritable()`, `enable()`: not an open stream, or one that `stream_select()` cannot watch; `run()`: a wait that failed without a signal |
  | 2300 | `SignalsUnavailable` | `UnsupportedSignalException` (Configuration) | `onSignal()` without ext-pcntl |
  | 2301 | `SignalNotCatchable` | `UnsupportedSignalException` (Configuration) | `onSignal()` with SIGKILL, SIGSTOP or an out-of-range number |
  | 2400 | `Cancelled` | `CancelledException` (Runtime) | `CancellationSource::cancel()` |
  | 2401 | `TimedOut` | `CancelledException` (Runtime) | `TimeoutCancellation` when its time runs out |
  | 2450 | `CompositeTooSmall` | `LoopMisuseException` (Configuration) | `CompositeCancellation` with fewer than two tokens |

- Five final classes on the kariricode/exception bases, built by named
  constructors only. Messages are fixed text; the values in them are
  numbers, or a callback id or cancellation reason passed through `quote()`.

## Consequences

- Handlers branch on `$e->errorCode` (an `EventLoopCode`) or the family; a
  cancellation and a timeout are both `CancelledException`, told apart by
  the code.
- Codes are stable API; a new one takes the next free number in its range.
- The EL row in CODE-BLOCKS.md moves from "claimed" to "released" with this
  release.

## Alternatives Considered

- **Keep an abstract package base exception.** Rejected: the family is what
  callers map, and kariricode/exception already provides the bases; a
  second level of inheritance adds nothing a handler uses.
- **Keep the 4.2 review's numbers.** Rejected: they were never published,
  and they left no room per module (2060 and 2061 sat in the callback
  range).
- **A distinct class per misuse.** Rejected: callers do not recover from
  misuse differently; the code tells them apart in logs.

## References

- KaririCode Spec V4.3.3 §8.4, E-047; kariricode/exception CODE-BLOCKS.md.
- ADR-003, ADR-004, ADR-006.
- https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
