# Security Policy

## Supported versions

| Version | Supported |
|---|---|
| 4.x | yes |

## Reporting a vulnerability

Report it privately through GitHub's
[security advisories](https://github.com/KaririCode-PHP/eventloop/security/advisories/new),
or by e-mail to walmir.silva@kariricode.org. Please do not open a public
issue.

## Threat model

The loop runs inside the application's own process and calls the
application's callbacks. Its inputs are the application's registrations:
times, streams the application opened, signal numbers and callables. Data
read from a stream is never interpreted by the loop; the callback reads it.

| Threat | Defence |
|---|---|
| A process ended by a signal handler that cannot exist | SIGKILL, SIGSTOP and out-of-range numbers are refused before PHP would end the process (2301) |
| Reentrancy: a signal callback running in the middle of another callback, on half-updated state | the pcntl handler only records the signal; callbacks run on the loop, between callbacks, and asynchronous signals are never turned on (ADR-006) |
| Another component's signal handling broken by the loop | the handler that was installed before is put back when the last callback for a signal goes; a loop that watches no signal never dispatches the process's signals |
| A loop that never ends, or spins a core: a callback that cannot fire, a closed stream, a self-deferring callback, signals with nothing else to wait for | refused registrations leave nothing behind; closed streams have their callbacks cancelled; deferred callbacks deferred by deferred callbacks wait for the next tick; with only signals watched a tick sleeps |
| Unbounded timers from untrusted times | negative, infinite and NAN times are refused (2100) |
| A stale waiter resumed with another request's value | a suspension is single-use: resuming it twice or suspending it again throws (2000, 2001) |
| Listener leaks on long-lived cancellation tokens | `onCancel()` returns a subscription id, and `CompositeCancellation::dispose()` unsubscribes from its sources |
| Errors hidden by suppression | no `@`: the select's warning goes to a handler scoped to that one call |
| Log injection through exception messages | messages are fixed text; a callback id or cancellation reason goes through `quote()`, which escapes control characters (ADR-008) |
| State shared across requests on persistent runtimes | no static state and no process-wide loop (ADR-007) |

Out of scope, by design:

- Isolation between callbacks: they run in one process and one thread,
  and a callback that blocks or never returns stalls the loop.
- Protection against a callback that consumes a stream another callback
  also watches; that is the application's protocol.
- Descriptors numbered FD_SETSIZE or above, which `stream_select()` cannot
  watch (ADR-010).
- Secrets: the loop stores no credentials and reads no data.

## ASVS 5.0, level 1

The relevant requirements are resource management (no unbounded waits from
invalid times, no leaked listeners), error handling and logging that does
not leak or inject (fixed messages, quoted values, no suppression), and
safe use of process-wide facilities (signal handlers restored, no static
state); the threat model above maps them.
