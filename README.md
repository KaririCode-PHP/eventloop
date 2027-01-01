# KaririCode EventLoop

[![CI](https://github.com/KaririCode-PHP/eventloop/actions/workflows/ci.yml/badge.svg)](https://github.com/KaririCode-PHP/eventloop/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/kariricode/eventloop)](https://packagist.org/packages/kariricode/eventloop)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-777BB4)](composer.json)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![ARFA](https://img.shields.io/badge/ARFA-1.3%20level%201-blue)](#conformance)
[![ASVS](https://img.shields.io/badge/ASVS-5.0%20level%201-blue)](SECURITY.md)
[![Spec](https://img.shields.io/badge/Spec-4.11.0-blue)](https://github.com/KaririCode-PHP/specification/releases/tag/v4.11.0)

Event loop on stream_select: timers, stream readiness, signals, microtasks, fiber suspensions and cancellation.

A PHP process that waits for one socket, one timer or one child does nothing
else in the meantime. This library lets one process wait for many things at
once and run a callback, or continue a fiber, when each of them is ready. Use it
to build a daemon that works every few seconds, a server or relay that talks to
many sockets, a worker that finishes its current work on SIGTERM, or a call that
gives up after a time limit.

It works in any PHP 8.4 command-line process, without a framework, a service or
an extension; signals need ext-pcntl.

## Contents

- [Overview](#overview)
- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [Callback ids](#callback-ids)
- [Streams](#streams)
- [Signals](#signals)
- [Suspensions](#suspensions)
- [Cancellation](#cancellation)
- [Metrics](#metrics)
- [Limits](#limits)
- [Errors](#errors)
- [Conformance](#conformance)
- [Compatibility](#compatibility)
- [Development](#development)
- [Documentation](#documentation)
- [Security](#security)
- [Contributing](#contributing)
- [Changelog](#changelog)
- [License](#license)

## Overview

You register callbacks for a time, a stream or a signal, and call `run()`. The
loop runs each callback when its moment comes, one after the other in one
thread, and returns when nothing is left to wait for. Code that prefers to read
from top to bottom waits with a suspension: a fiber stops at that line, the loop
goes on with the rest, and the line returns the result. Everything is behind the
`EventLoop` contract, which you create once and pass to the code that needs it.

| You want to | Use | See |
|---|---|---|
| run a task after a delay or every few seconds | `delay()` or `repeat()` | [Usage](#usage) |
| read and write many sockets or pipes in one process | `onReadable()` and `onWritable()` | [Streams](#streams) |
| finish the current work when the process manager stops the worker | `onSignal()` | [Signals](#signals) |
| wait for a result without nested callbacks | a suspension | [Suspensions](#suspensions) |
| give up after a time limit, a user's abort or a shutdown | cancellation tokens | [Cancellation](#cancellation) |
| stop reading while the consumer is behind | `disable()` and `enable()` | [Callback ids](#callback-ids) |

**Boundaries.** The loop tells you when a stream is ready. Opening it, making it
non-blocking and speaking its protocol are the application's work. It does not
turn a blocking call into an asynchronous one: a query through PDO or a
`sleep()` inside a callback stops every other callback. For promises, channels,
worker pools and cron schedules on this loop, use
[`kariricode/async`](https://github.com/KaririCode-PHP/async); to consume jobs
on it, use the event-loop worker of
[`kariricode/queue`](https://github.com/KaririCode-PHP/queue).

## Features

- **Timers.** Once or repeated, in seconds with fractions, on a monotonic clock
  that a change of the system time does not move. A repeated timer runs at most
  once per tick, so a slow callback does not cause a burst. [Usage](#usage)
- **Streams.** Readable and writable callbacks for sockets, pipes and other
  streams that `stream_select()` accepts, several for one stream if you wish. The
  callbacks of a closed stream are cancelled for you. [Streams](#streams)
- **Signals.** Callbacks run on the loop, never in the middle of another
  callback. The handler that was there before comes back when you cancel the last
  callback for that signal. A signal that arrives several times between two ticks
  runs its callbacks once. Needs ext-pcntl. [Signals](#signals)
- **Deferred work.** `defer()` runs a callback on the next tick; `queue()` runs a
  microtask right after the current callback.
  [SPEC-001](docs/spec/SPEC-001-eventloop-contract.md)
- **Control of each callback.** Cancel it, pause and resume it, or let it run
  without keeping the process alive. The same calls serve every kind that has an
  id, which is all but the microtasks. [Callback ids](#callback-ids)
- **Suspensions.** Wait for a result inside a fiber, or in the main script, where
  the wait runs the loop. [Suspensions](#suspensions)
- **Values per fiber.** `FiberLocal` keeps a trace id, a tenant or a log context
  apart between concurrent tasks.
  [Example in the reference](src/Core/Fiber/FiberLocal.php)
- **Cancellation.** A source you cancel yourself, a timeout, or the first of
  several tokens. An operation can ask, throw or subscribe.
  [Cancellation](#cancellation)
- **Errors.** Set one handler and an exception in a callback goes to it while the
  loop goes on. Without a handler the exception leaves `run()`, and you may call
  `run()` again to go on with the rest.
  [Errors](#errors)
- **Metrics.** A decorator reports how many timers, streams and signals are
  watched to a collector of `kariricode/async-primitives`. [Metrics](#metrics)
- **Another backend.** The package has one adapter, on `stream_select()`. An
  epoll or libuv backend is a class of yours that implements `LoopAdapter` over
  the same timers, stream watcher and signal watcher.
  [ADR-010](docs/adr/ADR-010-native-adapter-only.md)

## Requirements

Requires PHP 8.4. Runtime dependencies: kariricode/contract,
kariricode/exception and kariricode/async-primitives (for the metrics
bridge). ext-pcntl is suggested: without it signal watchers are refused.

## Installation

```bash
composer require kariricode/eventloop
```

## Usage

Save this file as `loop.php` in the root of a Composer project and run
`php loop.php`. It needs no service or extension, and prints `started`, then a
few times `heartbeat`, then `done`.

```php
<?php

declare(strict_types=1);

require 'vendor/autoload.php';

use KaririCode\EventLoop\LoopFactory;

$loop = LoopFactory::create(); // one per process or worker, passed to what needs it
$log = [];

$loop->defer(static function () use (&$log): void {
    $log[] = 'started'; // on the next tick
});
$heartbeat = $loop->repeat(0.1, static function () use (&$log): void {
    $log[] = 'heartbeat';
});
$loop->delay(0.35, static function () use ($loop, $heartbeat, &$log): void {
    $log[] = 'done';
    $loop->cancel($heartbeat);
});

$loop->run(); // returns when no referenced callback is left, or after stop()

echo implode("\n", $log), "\n";
assert($log[0] === 'started' && $log[1] === 'heartbeat' && end($log) === 'done');
```

There is no process-wide loop: static state outlives the request on
persistent runtimes (Spec V4.11.0 §12), so the loop is created once and
passed explicitly, typed as the `EventLoop` contract (ADR-007).

## Callback ids

Every registration returns an id, and the same five operations work for
every kind of callback:

```php
// illustrative — $sendHeartbeat, $socket and $consume are your application's
$heartbeat = $loop->repeat(5.0, $sendHeartbeat);
$loop->unreference($heartbeat); // runs while there is other work, never keeps run() alive alone

$reader = $loop->onReadable($socket, $consume);
$loop->disable($reader); // backpressure: it neither runs nor keeps the loop alive
$loop->enable($reader);  // back on the watcher
$loop->cancel($reader);  // removed for good
```

`cancel()`, `disable()` and `unreference()` ignore an unknown id — a delay
or defer is unregistered before it runs, a stream callback when its stream
is closed — while `enable()` and `reference()` throw
`UnknownCallbackException` (2050). A stream that is closed while its callback is
disabled takes the callback with it at the next tick; until then `enable()`
throws `InvalidStreamException` (2200). Catch both where you resume a reader
whose connection may be gone.

## Streams

```php
[$server, $client] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
stream_set_blocking($server, false);

$loop->onReadable($server, static function ($stream): void {
    echo fread($stream, 1024), "\n"; // "ping"
    fclose($stream);                 // its callbacks are cancelled at the end of the tick
});
fwrite($client, 'ping');

$loop->run();
```

Several callbacks may watch one stream.

`stream_select()` cannot watch a stream without a descriptor, such as
`php://memory`, a stream with a filter (`stream_filter_append()`), nor a descriptor
numbered `FD_SETSIZE` or above, which is 1024 on most builds
([ADR-010](docs/adr/ADR-010-native-adapter-only.md)). The loop refuses such a stream
with `InvalidStreamException` (2200) when you register it, and goes on with the
others.

A filter added to a stream that is already watched has the same effect, and ends
`run()` with that exception once the other streams are served. Its `$callbackIds`
names the callbacks to cancel:

```php
// illustrative — $loop and its callbacks are yours
use KaririCode\EventLoop\Exception\InvalidStreamException;

do {
    try {
        $loop->run();
        $lost = [];
    } catch (InvalidStreamException $failure) {
        $lost = $failure->callbackIds;
        array_map($loop->cancel(...), $lost);
    }
} while ($lost !== []);
```

A server that takes connections from outside closes the one that was refused:

```php
// illustrative — $listener is your server socket, $serve reads and answers a connection
use KaririCode\EventLoop\Exception\InvalidStreamException;

$loop->onReadable($listener, static function ($listener) use ($loop, $serve): void {
    $connection = stream_socket_accept($listener, 0);

    if ($connection === false) {
        return;
    }

    try {
        $loop->onReadable($connection, $serve);
    } catch (InvalidStreamException) {
        fclose($connection); // one too many: the others are still served
    }
});
```

## Signals

```php
// illustrative — needs ext-pcntl
$shutdown = $loop->onSignal(SIGTERM, static function (int $signal) use ($loop, &$shutdown): void {
    echo "draining\n";       // on the loop, never inside the pcntl handler
    $loop->cancel($shutdown); // the handler that was there before comes back
});

$loop->delay(0.1, static fn () => posix_kill(posix_getpid(), SIGTERM));
$loop->run();
```

SIGKILL, SIGSTOP and numbers outside the platform's range are refused
(2301), and so is every signal without ext-pcntl (2300).

## Suspensions

A suspension lets a function wait for the loop and keep an ordinary
signature:

```php
// In {main}: suspend() runs the loop until resume() or throw()
$suspension = $loop->createSuspension();
$loop->delay(0.1, static fn () => $suspension->resume('socket ready'));
echo $suspension->suspend(), "\n"; // "socket ready"

// In a fiber: suspend() parks the fiber, resume() continues it
$fiber = new Fiber(static function () use ($loop): void {
    $suspension = $loop->createSuspension();
    $loop->delay(0.1, static fn () => $suspension->resume(42));
    echo $suspension->suspend(), "\n"; // 42
});
$fiber->start();
$loop->run();
```

A suspension is single-use; one settled before `suspend()` returns at
once. Code inside a loop callback starts a fiber and suspends there: a callback
that calls `suspend()` directly would stop the loop it waits for, so it is
refused (2002). A suspension the loop can no longer resume throws instead of
returning null (2003).

## Cancellation

```php
use KaririCode\EventLoop\Core\Cancellation\CancellationSource;
use KaririCode\EventLoop\Core\Cancellation\CompositeCancellation;
use KaririCode\EventLoop\Core\Cancellation\TimeoutCancellation;
use KaririCode\EventLoop\Exception\CancelledException;

$shutdown = new CancellationSource();           // cancelled by the worker's SIGTERM callback, say
$timeout = new TimeoutCancellation($loop, 0.2); // cancelled after 0.2 s; never keeps run() alive
$either = new CompositeCancellation($shutdown->token, $timeout->token);

$suspension = $loop->createSuspension();
$either->token->onCancel(static fn (CancelledException $reason) => $suspension->throw($reason));
$reply = $loop->delay(1.0, static fn () => $suspension->resume('reply')); // the slow operation

try {
    echo $suspension->suspend(), "\n";
} catch (CancelledException $e) {
    echo $e->getMessage(), "\n"; // [EL_2401] The operation was cancelled after 0.2s without finishing.
} finally {
    $loop->cancel($reply);
    $timeout->dispose();
    $either->dispose(); // unsubscribes from $shutdown, which lives on
}
```

A cancelled token runs every listener, even when one throws, then rethrows
the first failure.

## Metrics

```php
// illustrative — $flush is your metrics exporter
use KaririCode\AsyncPrimitives\Core\Monitor\InMemoryMetricsCollector;
use KaririCode\EventLoop\Integration\LoopMetricsBridge;
use KaririCode\EventLoop\LoopFactory;

$metrics = new InMemoryMetricsCollector();
$loop = new LoopMetricsBridge(LoopFactory::create(), $metrics); // the same EventLoop contract

$loop->repeat(1.0, $flush);
$metrics->snapshot()->gauges['eventloop.timer.active']; // 1
```

The bridge writes the gauges `eventloop.timer.active`,
`eventloop.stream.active` and `eventloop.signal.active` and the counters
`eventloop.callback.registered` and `eventloop.run.started`, counting what
is registered through it (ADR-012). A stream callback that the loop cancelled
because its stream was closed stays in `eventloop.stream.active` until you
`cancel()` it through the bridge.

## Limits

- Callbacks run one at a time in one thread. One that blocks or never returns stops the loop: the package has no time limit for a callback.
- While it waits, the loop wakes about every 50 ms, and a signal that arrives just before a wait is seen within that time ([ADR-006](docs/adr/ADR-006-signals-eintr-error-handler.md)).
- One process serves at most about a thousand connections: the native adapter is built on `stream_select()`, which cannot watch a descriptor numbered `FD_SETSIZE` or above (1024 on most builds). The loop refuses the stream beyond it (2200), and you close that connection ([Streams](#streams), [ADR-010](docs/adr/ADR-010-native-adapter-only.md)).
- Signals need ext-pcntl; a daemon that only waits for signals sleeps between ticks ([ADR-006](docs/adr/ADR-006-signals-eintr-error-handler.md)).
- Cancellation is cooperative: callers must `dispose()` composites built on long-lived tokens ([ADR-004](docs/adr/ADR-004-cooperative-cancellation.md)).
- A cancelled timer lets go of its callback at once. About 300 bytes stay until its time would have come or the cancelled timers outnumber the live ones, so a loop holds at most twice what its live timers take, and 64 more.
- A tick with deferred work queued does not wait and does not give the processor away: a callback that always defers itself keeps one core busy, at about 270,000 ticks a second. Poll with `repeat()` or `delay()` instead ([SPEC-001 §9](docs/spec/SPEC-001-eventloop-contract.md)).
- The value that `FiberLocal` has outside fibers stays until `clear()`: a worker that handles one request after the other there must call it between them, or the next request reads the value of the last one.
- ReactPHP code needs an adapter of its own; Revolt code keeps its method names but not its callback signatures ([ADR-011](docs/adr/ADR-011-one-name-per-operation.md)).

## Errors

Every failure is one final class, whose private constructor fixes its code
from block 2000–2499 (prefix EL) of the ecosystem registry, on the
kariricode/contract family of its base; each named constructor states one
rule ([ADR-013](docs/adr/ADR-013-one-class-per-failure.md)).
`LoopMisuseException`, `CancelledException` and `UnsupportedSignalException`
are the interfaces of their blocks, so a `catch` of them takes every failure
of the block: a timeout is caught as a cancellation.

| Code | Exception (family) | Named constructor | When |
|---|---|---|---|
| 2000 | `SuspensionResumedTwiceException` (Configuration) | `resumed` | a suspension is resumed twice |
| 2001 | `SuspensionReusedException` (Configuration) | `suspendedAgain` | a suspension is suspended again or reused |
| 2002 | `MainSuspendedWhileRunningException` (Configuration) | `fromACallback` | a loop callback calls `suspend()` directly, not in a fiber of its own |
| 2003 | `LoopEndedWhileSuspendedException` (Configuration) | `beforeResume` | the loop stopped before a {main} suspension was resumed |
| 2004 | `RunWhileRunningException` (Configuration) | `notReentrant` | `run()` before the running one has returned, also after `stop()` |
| 2050 | `UnknownCallbackException` (NotFound) | `notRegistered` | `enable()` or `reference()` with an unknown id; the id is `$callbackId` |
| 2100 | `InvalidDelayException` (Configuration) | `notFiniteOrNegative` | a negative, infinite or NAN time |
| 2200 | `InvalidStreamException` (Configuration) | `notAnOpenStream`, `notSelectable`, `noLongerSelectable` | not an open stream, or one that `stream_select()` cannot watch; from `run()`, one that it can no longer watch |
| 2300 | `SignalsUnavailableException` (Configuration) | `noPcntl` | a signal watcher without ext-pcntl |
| 2301 | `SignalNotCatchableException` (Configuration) | `onThisPlatform` | SIGKILL, SIGSTOP or an out-of-range signal; the signal is `$signal` |
| 2400 | `OperationCancelledException` (Runtime) | `onRequest` | a cancellation source was cancelled; the reason is `$reason` |
| 2401 | `OperationTimedOutException` (Runtime) | `after` | a timeout cancellation ran out; the timeout is `$seconds` |
| 2450 | `CompositeTooSmallException` (Configuration) | `fewerThanTwo` | a composite cancellation with fewer than two tokens; their count is `$tokens` |

Messages start with `[EL_<code>]` and name the rule, never an id or a value
the caller gave (Specification E-047): what varies is typed data on the
failure. The 5.x named constructors map one to one to the table above, and
`CancelledException::cancelled($reason)` is
`OperationCancelledException::onRequest($reason)`. Without an error
handler, a callback's exception leaves `run()`: the other callbacks stay
registered, a repeat that threw runs again after its interval, and the next
`run()` goes on with them. `handleErrorsWith($handler)` sends the exception to
`$handler` instead and the loop does not stop; use it in a long-running process.

## Conformance

This revision declares KaririCode Specification 4.11.0, ARFA 1.3 level 1 and ASVS 5.0 level 1 (`composer.json`, `extra.kariricode`). Its quality record is [QD-V4110-COMPLIANCE](docs/quality/QD-V4110-COMPLIANCE.md).

The records of earlier versions stay in [docs/quality](docs/quality).

| Standard | Declared in `composer.json` |
|---|---|
| KaririCode Specification | 4.11.0 |
| ARFA | 1.3, level 1 |
| OWASP ASVS | 5.0, level 1 |
| Error codes | EL 2000–2499 |

The ASVS 5.0 requirements, one by one, with the tests behind them:
[SECURITY.md](SECURITY.md#asvs-50-requirement-map).

## Compatibility

The 34 public types tagged `@api` are covered: within 6.x, a release does not remove or rename a type, a public method, a public property, a constant or an enum case, and does not change a signature in a way that breaks a caller (KaririCode Specification 4.11.0 §32.3). The 3 types tagged `@internal` are implementation: other packages do not use them, and they may change in any release. Message texts, performance and cache or serialized formats are not part of the promise.

6.1.0 makes five exceptions. The first is for security, and the others correct wrong results:

- `onReadable()`, `onWritable()` and `enable()` refuse a stream that the loop cannot watch (`InvalidStreamException`, 2200); [Streams](#streams) says which ones. 6.0.1 accepted it and never served it. Catch the exception and close that connection. A loop on an adapter of your own has the limits of that adapter ([ADR-010](docs/adr/ADR-010-native-adapter-only.md)).
- After `stop()`, the loop counts as running until `run()` has returned. A callback that calls `run()` before that gets `RunWhileRunningException` (2004), and one that calls `suspend()` directly gets `MainSuspendedWhileRunningException` (2002); in 6.0.1 both started the loop again inside itself. `isRunning()` stays true as well, and the current tick no longer waits, which took up to 50 ms. Call `run()` again when it has returned. Keep a flag of your own to learn of a `stop()`, and a pause of your own if you call `run()` over and over ([ADR-003](docs/adr/ADR-003-fiber-suspension.md)).
- `suspend()` directly in a callback is also refused (2002) when `run()` was called in a fiber. In 6.0.1 the loop then stood still until code outside it resumed the suspension. Start a fiber in the callback and wait there ([ADR-003](docs/adr/ADR-003-fiber-suspension.md)).
- A stream callback whose stream closes while it is disabled is cancelled at the next tick. From then on `enable()` throws `UnknownCallbackException` (2050) instead of `InvalidStreamException` (2200), and so does `reference()`, which accepted the id. Catch both around `enable()` ([ADR-002](docs/adr/ADR-002-unified-callback-registry.md)).
- After an exception has left `run()`, the next `run()` calls the deferred callbacks that it kept from running, and a `repeat()` that threw runs again. 6.0.1 lost them. Cancel the ones that must not run ([ADR-006](docs/adr/ADR-006-signals-eintr-error-handler.md)).

They did not wait for 7.0, because until then one stream could stop the callbacks of all the others, and a loop could stand still or run without an end.

## Development

The tools come from
[KaririCode Devkit](https://github.com/KaririCode-PHP/devkit) (`kcode`).
Install once the release that [ci.yml](.github/workflows/ci.yml) pins by version
and SHA-256, then run the commands below.

```bash
composer install
kcode init          # installs the toolchain pinned in devkit.php into .kcode/
composer check      # style, PHPStan (max), Psalm (1), complexity, tests, mutation
composer security   # composer audit (runtime and toolchain), secret scan, fail-closed tests
```

## Documentation

| Document | Topic |
|---|---|
| [SPEC-001](docs/spec/SPEC-001-eventloop-contract.md) | the contract and its behaviour |
| [ADR-001](docs/adr/ADR-001-composition-architecture.md) | composition: scheduler, watchers, adapter |
| [ADR-002](docs/adr/ADR-002-unified-callback-registry.md) | one registry for every callback |
| [ADR-003](docs/adr/ADR-003-fiber-suspension.md) | suspensions |
| [ADR-004](docs/adr/ADR-004-cooperative-cancellation.md) | cancellation |
| [ADR-005](docs/adr/ADR-005-global-loop-facade.md) | the global facade (superseded) |
| [ADR-006](docs/adr/ADR-006-signals-eintr-error-handler.md) | signals, EINTR, the error handler |
| [ADR-007](docs/adr/ADR-007-no-process-wide-loop.md) | no process-wide loop |
| [ADR-008](docs/adr/ADR-008-exceptions-and-the-el-block.md) | exceptions, codes 2000–2499 |
| [ADR-009](docs/adr/ADR-009-quality-gates-through-devkit.md) | quality gates |
| [ADR-010](docs/adr/ADR-010-native-adapter-only.md) | the native adapter only |
| [ADR-011](docs/adr/ADR-011-one-name-per-operation.md) | one name per operation |
| [ADR-012](docs/adr/ADR-012-metrics-through-async-primitives.md) | metrics through kariricode/async-primitives |
| [ADR-013](docs/adr/ADR-013-one-class-per-failure.md) | one final class per failure, typed data instead of text |
| [QD-V4110-COMPLIANCE](docs/quality/QD-V4110-COMPLIANCE.md) | the gates of Specification 4.11.0, measured |
| [QD-V480-COMPLIANCE](docs/quality/QD-V480-COMPLIANCE.md) | the gates of Specification 4.8.1, measured |
| [QD-V460-COMPLIANCE](docs/quality/QD-V460-COMPLIANCE.md) | the gates of Specification 4.6.0, measured |
| [Quality report](docs/quality/QD-V433-COMPLIANCE.md) | Spec V4.3.3 gates and deviations |
| [Security policy](SECURITY.md) | reporting, threat model |

## Security

Report a vulnerability privately, as [SECURITY.md](SECURITY.md) describes;
please do not open a public issue.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for the setup and the code rules.
Questions and bug reports go to
[GitHub issues](https://github.com/KaririCode-PHP/eventloop/issues); pull
requests must pass `composer check`.

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## License

[MIT](https://github.com/KaririCode-PHP/devkit/blob/main/LICENSE) © Walmir Silva / KaririCode Framework
