# ADR-006 — Signals, EINTR and the Error Handler

**Status:** Accepted (amended 2026-11-27)
**Date:** 2026-03-01

## Context

The 4.2 review turned on asynchronous signals for the process and ran
signal callbacks inside the pcntl handler, so a callback could run in the
middle of another callback. With only signals watched, the native adapter
computed a wait of 0 and spun a core waiting for SIGTERM. Watching SIGKILL
or SIGSTOP made PHP end the process with a fatal error, and without
ext-pcntl `onSignal()` registered a watcher that could never fire and kept
`run()` alive. Around `stream_select()` it retried on EINTR by asking
`pcntl_get_last_error()`, which reports pcntl calls, not `stream_select()`,
and it used `@` to hide the warning.

## Decision

- The pcntl handler only records that a signal arrived. The adapter calls
  `SignalWatcher::processPending()` before and after each wait; it runs
  `pcntl_signal_dispatch()` and then the callbacks, on the loop. A signal
  that arrives several times between two ticks runs its callbacks once.
- The first callback for a signal installs the handler; the last one
  removed puts back the handler that was there before.
- `onSignal()` refuses SIGKILL, SIGSTOP and numbers outside the platform's
  range (2301) and refuses everything without ext-pcntl (2300).
- With only signals watched, a tick waits the full limit in `usleep()`; a
  signal ends the wait (EINTR).
- `stream_select()` runs under a scoped error handler. An interrupted select
  ends the tick early instead of being retried, and the signal is dispatched
  right after it.
- `handleErrorsWith(?callable)` routes exceptions from callbacks to a
  handler; without one they leave `run()` (Spec V4.3.3 §18: no `set*`).

## Consequences

- Signal callbacks never interleave with other callbacks.
- A daemon that only waits for signals sleeps between ticks.
- A signal that arrives just before a wait is seen within one tick (50 ms).

## Alternatives Considered

- **Asynchronous signals with callbacks in the handler (the 4.2 review).**
  Rejected: reentrancy into callbacks and into the loop's own state.
- **Blocking without a limit when nothing but signals is watched.**
  Rejected: a signal that arrives between the dispatch and the wait would
  wait for the next event.
- **Retrying `stream_select()` on EINTR.** Rejected: the retry delays the
  signal's callbacks, and PHP gives no reliable errno for it.

## References

- PHP manual: `pcntl_signal()`, `pcntl_signal_dispatch()`, `stream_select()`.
- signal(7).
- https://www.php.net/manual/en/function.pcntl-signal-dispatch.php

## Amendment — 6.1.0 (2026-12-28)

An exception that leaves `run()` no longer takes other callbacks with it. The
next `run()` calls the deferred callbacks that it kept from running, and a
`repeat()` that threw runs again after its interval; 6.0.1 lost both, and still
counted them as work. A signal that had arrived reaches the callbacks that had
not seen it.

The next `run()` therefore does more than in 6.0.1, and the README names that
under *Compatibility*, as the correction of a wrong result. It does not wait
for 7.0, because until then that `run()` could go on without an end. An
application cancels the callbacks that must not run again.
