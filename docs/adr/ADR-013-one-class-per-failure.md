# ADR-013 — One Final Class per Failure

**Status:** Accepted; amends ADR-008 (the block, the families and the codes stay)
**Date:** 2026-12-18

## Context

ADR-008 put the 13 codes of block 2000–2499 on five exceptions:
`LoopMisuseException` served seven codes, `CancelledException` and
`UnsupportedSignalException` two each, and no class fixed its code in a
private constructor. Two messages repeated what the caller gave: the
application's reason for a cancellation and the id of a callback, quoted;
a third the number of a signal and a fourth the count of tokens of a
composite cancellation.

KaririCode Specification 4.8.1 §8.4 asks for one final class per failure
whose private constructor fixes its code (E-073), one named constructor per
rule (E-074), and messages that name the rule, never an id or a value the
caller gave (E-047).

## Decision

- Each `EventLoopCode` case has one final class whose private constructor
  fixes it: 13 classes in all. `InvalidStreamException` and
  `UnknownCallbackException`, which had one code each, keep their names.
- `LoopMisuseException`, `CancelledException` and
  `UnsupportedSignalException` become interfaces of the classes of their
  blocks, so a `catch` of them keeps working: a timeout is still caught as a
  cancellation.
- What the caller gave is typed data on the failure: the reason of a
  cancellation (`OperationCancelledException::$reason`), the id of a
  callback (`UnknownCallbackException::$callbackId`), the signal
  (`SignalNotCatchableException::$signal`), the tokens of a composite
  (`CompositeTooSmallException::$tokens`). A timeout keeps its seconds in
  the message, as the limit it is, and in `$seconds`.

## Consequences

- `catch` of the five names of 5.x keeps working; their named constructors
  do not. The README maps each code to its class and named constructor.
- A cancellation reason no longer reaches a log line through the message;
  the handler that wants it reads `$reason`.

## Alternatives Considered

| Alternative | Why not |
|---|---|
| Keep the shared classes and a constructor per code | a class fixes one code (E-073) |
| Make the timeout a subclass of the cancellation | a final class cannot be extended; the interface carries the catch |
| Keep the reason quoted in the message | the message would repeat what the caller gave (E-047) |

## References

- KaririCode Specification 4.8.1 §8.4, E-047, E-073, E-074.
- ADR-004 (cooperative cancellation), ADR-008 (the block, the families and the codes).
