<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Unit\Core\Adapter;

use KaririCode\EventLoop\Core\Adapter\LoopBackend;
use KaririCode\EventLoop\Core\Adapter\NativeAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(NativeAdapter::class)]
#[CoversClass(LoopBackend::class)]
final class NativeAdapterTest extends TestCase
{
    private LoopBackend $backend;

    /** @var list<resource> Both ends stay open: a closed peer makes the other end readable (EOF) */
    private array $open = [];

    protected function setUp(): void
    {
        $this->backend = LoopBackend::native();
    }

    protected function tearDown(): void
    {
        foreach ($this->open as $stream) {
            fclose($stream);
        }
    }

    #[Test]
    public function theNativeBackendSharesItsWatchersWithItsAdapter(): void
    {
        $backend = $this->backend;
        $fired = false;
        $backend->timers->addTimer(0.0, static function () use (&$fired): void {
            $fired = true;
        });

        $backend->adapter->tick(0.0);

        self::assertTrue($fired, 'the adapter drives the very scheduler the backend exposes');
        self::assertInstanceOf(NativeAdapter::class, $backend->adapter);
        self::assertSame('native', $backend->adapter->name);
    }

    #[Test]
    public function deferredCallbacksRunBeforeTimersAndThoseTheyDeferWaitForTheNextTick(): void
    {
        $adapter = $this->backend->adapter;
        $order = [];
        $this->backend->timers->addTimer(0.0, static function () use (&$order): void {
            $order[] = 'timer';
        });
        $adapter->enqueueTick(static function () use (&$order, $adapter): void {
            $order[] = 'deferred';
            $adapter->enqueueTick(static function () use (&$order): void {
                $order[] = 'deferred by a deferred';
            });
        });

        $started = hrtime(true);
        $adapter->tick(1.0);

        self::assertSame(['deferred', 'timer'], $order);
        self::assertLessThan(0.5, (hrtime(true) - $started) / 1e9, 'queued work means no wait');

        $adapter->tick(1.0);
        self::assertSame(['deferred', 'timer', 'deferred by a deferred'], $order);
    }

    #[Test]
    public function afterAnExceptionTheRestOfTheDeferredCallbacksRunNext(): void
    {
        $adapter = $this->backend->adapter;
        $order = [];
        $adapter->enqueueTick(static function () use (&$order, $adapter): never {
            $order[] = 'fails';
            $adapter->enqueueTick(static function () use (&$order): void {
                $order[] = 'deferred by the one that failed';
            });

            throw new \RuntimeException('mail server down');
        });
        $adapter->enqueueTick(static function () use (&$order): void {
            $order[] = 'second';
        });
        $adapter->enqueueTick(static function () use (&$order): void {
            $order[] = 'third';
        });

        try {
            $adapter->tick(0.0);
            self::fail('the exception leaves the tick');
        } catch (\RuntimeException $e) {
            self::assertSame('mail server down', $e->getMessage());
        }

        self::assertSame(['fails'], $order);
        $adapter->tick(0.0);
        self::assertSame(['fails', 'second', 'third', 'deferred by the one that failed'], $order, 'in the order they were queued');
        $adapter->tick(0.0);
        self::assertCount(4, $order, 'and each once');
    }

    #[Test]
    public function withNothingWatchedATickReturnsAtOnce(): void
    {
        $started = hrtime(true);

        $this->backend->adapter->tick(1.0);

        self::assertLessThan(0.5, (hrtime(true) - $started) / 1e9);
    }

    #[Test]
    public function aTickWaitsForTheNextTimerButNotPastIt(): void
    {
        $fired = false;
        $this->backend->timers->addTimer(0.05, static function () use (&$fired): void {
            $fired = true;
        });
        $started = hrtime(true);

        $this->backend->adapter->tick(5.0);
        $this->backend->adapter->tick(5.0);

        $elapsed = (hrtime(true) - $started) / 1e9;
        self::assertTrue($fired);
        self::assertGreaterThanOrEqual(0.04, $elapsed);
        self::assertLessThan(1.0, $elapsed, 'the wait ends when the timer is due');
    }

    #[Test]
    public function aTickWaitsAtMostTheLimitForATimerFarAway(): void
    {
        $this->backend->timers->addTimer(60.0, static fn(): null => null);
        $started = hrtime(true);

        $this->backend->adapter->tick(0.05);

        $elapsed = (hrtime(true) - $started) / 1e9;
        self::assertGreaterThanOrEqual(0.04, $elapsed);
        self::assertLessThan(1.0, $elapsed);
    }

    #[Test]
    public function aReadyStreamRunsItsCallback(): void
    {
        [$a, $b] = $this->pair();
        $read = null;
        $this->backend->streams->addRead($a, 'readable_1', static function (mixed $stream) use (&$read): void {
            self::assertIsResource($stream);
            $read = fread($stream, 16);
        });
        fwrite($b, 'ping');

        $this->backend->adapter->tick(1.0);

        self::assertSame('ping', $read);
    }

    #[Test]
    public function withStreamsButNoneReadyATickWaitsTheLimit(): void
    {
        [$a] = $this->pair();
        $this->backend->streams->addRead($a, 'readable_1', static fn(): null => null);
        $started = hrtime(true);

        $this->backend->adapter->tick(1.2); // select takes the seconds and the microseconds apart

        $elapsed = (hrtime(true) - $started) / 1e9;
        self::assertGreaterThanOrEqual(1.15, $elapsed);
        self::assertLessThan(1.7, $elapsed);
    }

    #[Test]
    public function aTickWithDeferredWorkQueuedDoesNotWait(): void
    {
        [$a] = $this->pair(); // watched and never ready: an idle tick would wait the whole limit
        $this->backend->streams->addRead($a, 'readable_1', static fn(): null => null);
        $adapter = $this->backend->adapter;
        $adapter->enqueueTick(static fn() => $adapter->enqueueTick(static fn(): null => null));
        $started = hrtime(true);

        $adapter->tick(1.0);

        self::assertLessThan(0.5, (hrtime(true) - $started) / 1e9, 'the next tick has work to do');
    }

    #[RequiresFunction('posix_kill')]
    #[Test]
    public function aSignalPendingBeforeTheTickRunsBeforeTheWait(): void
    {
        $started = hrtime(true);
        $seen = [];
        $this->backend->signals->add(\SIGUSR2, 'signal_1', static function () use (&$seen, $started): void {
            $seen[] = (hrtime(true) - $started) / 1e9;
        });
        $this->backend->timers->addTimer(0.3, static fn(): null => null);
        posix_kill(posix_getpid(), \SIGUSR2);

        try {
            $this->backend->adapter->tick(1.0);
        } finally {
            $this->backend->signals->remove('signal_1');
        }

        self::assertCount(1, $seen);
        self::assertLessThan(0.15, $seen[0], 'dispatched before the tick waited for the timer');
    }

    #[RequiresFunction('pcntl_signal')]
    #[Test]
    public function onlySignalsWatchedMeansWaitingNotSpinning(): void
    {
        $this->backend->signals->add(\SIGUSR2, 'signal_1', static fn(): null => null);
        $started = hrtime(true);

        try {
            $this->backend->adapter->tick(0.05);
        } finally {
            $this->backend->signals->remove('signal_1');
        }

        self::assertGreaterThanOrEqual(0.04, (hrtime(true) - $started) / 1e9, 'a daemon that waits for SIGTERM does not burn a core');
    }

    #[RequiresFunction('posix_kill')]
    #[Test]
    public function aSignalThatInterruptsTheWaitIsDispatchedInTheSameTick(): void
    {
        [$a] = $this->pair();
        $signals = [];
        $reads = [];
        $this->backend->streams->addRead($a, 'readable_1', static function () use (&$reads): void {
            $reads[] = 'read';
        });
        $this->backend->signals->add(\SIGALRM, 'signal_2', static function (int $signal) use (&$signals): void {
            $signals[] = $signal;
        });
        pcntl_alarm(1);
        error_clear_last();
        $started = hrtime(true);

        try {
            $this->backend->adapter->tick(3.0);
        } finally {
            pcntl_alarm(0);
            $this->backend->signals->remove('signal_2');
        }

        self::assertSame([\SIGALRM], $signals);
        self::assertLessThan(2.5, (hrtime(true) - $started) / 1e9, 'the signal ended the select early');
        self::assertCount(0, $reads, 'an interrupted select reports no stream as ready');
        self::assertNull(error_get_last(), 'its warning is swallowed by the scoped handler');
    }

    /** @return array{resource, resource} */
    private function pair(): array
    {
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        $this->open[] = $pair[0];
        $this->open[] = $pair[1];

        return [$pair[0], $pair[1]];
    }
}
