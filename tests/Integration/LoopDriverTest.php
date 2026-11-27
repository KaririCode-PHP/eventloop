<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Integration;

use KaririCode\EventLoop\Callback\CallbackType;
use KaririCode\EventLoop\LoopDriver;
use PHPUnit\Framework\TestCase;

final class LoopDriverTest extends TestCase
{
    private LoopDriver $loop;

    protected function setUp(): void
    {
        $this->loop = new LoopDriver();
    }

    // ── Lifecycle ────────────────────────────────────────────────────────

    public function testRunAndStopLifecycle(): void
    {
        $ticked = false;

        $this->loop->defer(function () use (&$ticked): void {
            $ticked = true;
            $this->loop->stop();
        });

        $this->loop->run();
        $this->assertTrue($ticked);
        $this->assertFalse($this->loop->isRunning());
    }

    public function testLoopStopsWhenNoWorkRemains(): void
    {
        $count = 0;

        $this->loop->delay(0.01, function () use (&$count): void {
            ++$count;
        });

        $this->loop->run();
        $this->assertSame(1, $count);
    }

    // ── Timers (modern API) ─────────────────────────────────────────────

    public function testDelayReturnsCallbackId(): void
    {
        $id = $this->loop->delay(1.0, fn() => null);
        $this->assertIsString($id);
        $this->assertStringStartsWith('delay_', $id);
    }

    public function testRepeatReturnsCallbackId(): void
    {
        $id = $this->loop->repeat(1.0, fn() => null);
        $this->assertIsString($id);
        $this->assertStringStartsWith('repeat_', $id);
    }

    public function testDelayFiresOnce(): void
    {
        $count = 0;

        $this->loop->delay(0.01, function () use (&$count): void {
            ++$count;
        });

        $this->loop->delay(0.05, fn() => $this->loop->stop());
        $this->loop->run();

        $this->assertSame(1, $count);
    }

    public function testRepeatFiresMultipleTimes(): void
    {
        $count = 0;

        $id = $this->loop->repeat(0.01, function () use (&$count): void {
            ++$count;
        });

        $this->loop->delay(0.06, function () use ($id): void {
            $this->loop->cancel($id);
            $this->loop->stop();
        });

        $this->loop->run();
        $this->assertGreaterThanOrEqual(2, $count);
    }

    public function testAddTimerAliasesDelay(): void
    {
        $id = $this->loop->addTimer(1.0, fn() => null);
        $this->assertStringStartsWith('delay_', $id);
    }

    public function testAddPeriodicTimerAliasesRepeat(): void
    {
        $id = $this->loop->addPeriodicTimer(1.0, fn() => null);
        $this->assertStringStartsWith('repeat_', $id);
    }

    // ── Immediate Callbacks ─────────────────────────────────────────────

    public function testDeferExecutesOnNextTick(): void
    {
        $order = [];

        $this->loop->defer(function () use (&$order): void {
            $order[] = 'deferred';
            $this->loop->stop();
        });

        $order[] = 'before-run';
        $this->loop->run();

        $this->assertSame(['before-run', 'deferred'], $order);
    }

    public function testDeferReturnsCallbackId(): void
    {
        $id = $this->loop->defer(fn() => null);
        $this->assertStringStartsWith('defer_', $id);
    }

    public function testQueueMicrotaskExecutes(): void
    {
        $executed = false;

        $this->loop->defer(function () use (&$executed): void {
            $this->loop->queue(function () use (&$executed): void {
                $executed = true;
            });
            $this->loop->stop();
        });

        $this->loop->run();
        $this->assertTrue($executed);
    }

    public function testFutureTickAliasWorks(): void
    {
        $executed = false;

        $this->loop->futureTick(function () use (&$executed): void {
            $executed = true;
            $this->loop->stop();
        });

        $this->loop->run();
        $this->assertTrue($executed);
    }

    // ── Streams ─────────────────────────────────────────────────────────

    public function testOnReadableReturnsCallbackId(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        stream_set_blocking($pair[0], false);
        stream_set_blocking($pair[1], false);

        $id = $this->loop->onReadable($pair[0], fn() => null);
        $this->assertStringStartsWith('readable_', $id);

        fclose($pair[0]);
        fclose($pair[1]);
    }

    public function testOnWritableReturnsCallbackId(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        stream_set_blocking($pair[0], false);
        stream_set_blocking($pair[1], false);

        $id = $this->loop->onWritable($pair[0], fn() => null);
        $this->assertStringStartsWith('writable_', $id);

        fclose($pair[0]);
        fclose($pair[1]);
    }

    public function testStreamReadWriteCycle(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        stream_set_blocking($pair[0], false);
        stream_set_blocking($pair[1], false);

        $received = null;

        $this->loop->onWritable($pair[1], function ($stream): void {
            fwrite($stream, 'hello');
            $this->loop->removeWriteStream($stream);
        });

        $this->loop->onReadable($pair[0], function ($stream) use (&$received): void {
            $received = fread($stream, 1024);
            $this->loop->removeReadStream($stream);
            $this->loop->stop();
        });

        $this->loop->delay(0.5, fn() => $this->loop->stop());
        $this->loop->run();

        $this->assertSame('hello', $received);
        fclose($pair[0]);
        fclose($pair[1]);
    }

    // ── Unified Callback Management ─────────────────────────────────────

    public function testCancelRemovesTimer(): void
    {
        $fired = false;

        $id = $this->loop->delay(0.01, function () use (&$fired): void {
            $fired = true;
        });

        $this->loop->cancel($id);
        $this->loop->delay(0.05, fn() => $this->loop->stop());
        $this->loop->run();

        $this->assertFalse($fired);
    }

    public function testCancelOnUnknownIdIsNoOp(): void
    {
        $this->loop->cancel('nonexistent_id');
        $this->assertTrue(true);
    }

    public function testUnreferenceAllowsLoopToStop(): void
    {
        $id = $this->loop->repeat(0.01, fn() => null);
        $this->loop->unreference($id);

        $this->loop->defer(fn() => null);

        $start = microtime(true);
        $this->loop->run();
        $elapsed = microtime(true) - $start;

        $this->assertLessThan(1.0, $elapsed);
    }

    // ── Error Handler ───────────────────────────────────────────────────

    public function testErrorHandlerCatchesCallbackExceptions(): void
    {
        $caught = null;

        $this->loop->setErrorHandler(function (\Throwable $e) use (&$caught): void {
            $caught = $e->getMessage();
        });

        $this->loop->defer(function (): void {
            throw new \RuntimeException('boom');
        });

        $this->loop->defer(fn() => $this->loop->stop());
        $this->loop->run();

        $this->assertSame('boom', $caught);
    }

    public function testWithoutErrorHandlerExceptionPropagates(): void
    {
        $this->loop->defer(function (): void {
            throw new \RuntimeException('no handler');
        });

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no handler');
        $this->loop->run();
    }

    // ── Fiber Integration ───────────────────────────────────────────────

    public function testGetSuspensionCreatesFreshInstances(): void
    {
        $s1 = $this->loop->createSuspension();
        $s2 = $this->loop->createSuspension();

        $this->assertNotSame($s1, $s2);
    }

    // ── Observability ───────────────────────────────────────────────────

    public function testAdapterNameIsNative(): void
    {
        $this->assertSame('native', $this->loop->adapterName);
    }

    public function testCallbackRegistryAccessible(): void
    {
        $this->loop->delay(1.0, fn() => null);
        $this->loop->delay(2.0, fn() => null);

        $registry = $this->loop->callbackRegistry;
        $delayIds = $registry->idsByType(CallbackType::Delay);

        $this->assertCount(2, $delayIds);
    }

    public function testObservabilityCounters(): void
    {
        $this->assertSame(0, $this->loop->activeTimerCount);
        $this->assertSame(0, $this->loop->activeStreamCount);
        $this->assertSame(0, $this->loop->activeSignalCount);
    }

    // ── Ordering ────────────────────────────────────────────────────────

    public function testDeferExecutesBeforeTimers(): void
    {
        $order = [];

        $this->loop->delay(0.0, function () use (&$order): void {
            $order[] = 'timer';
        });

        $this->loop->defer(function () use (&$order): void {
            $order[] = 'defer';
        });

        $this->loop->delay(0.05, fn() => $this->loop->stop());
        $this->loop->run();

        $this->assertSame('defer', $order[0] ?? null);
    }
}
