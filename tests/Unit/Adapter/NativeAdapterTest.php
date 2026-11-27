<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Unit\Adapter;

use KaririCode\EventLoop\Adapter\NativeAdapter;
use KaririCode\EventLoop\Signal\SignalWatcher;
use KaririCode\EventLoop\Stream\StreamWatcher;
use KaririCode\EventLoop\Timer\TimerScheduler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(NativeAdapter::class)]
final class NativeAdapterTest extends TestCase
{
    private TimerScheduler $timers;
    private StreamWatcher $streams;
    private SignalWatcher $signals;
    private NativeAdapter $adapter;

    protected function setUp(): void
    {
        $this->timers = new TimerScheduler();
        $this->streams = new StreamWatcher();
        $this->signals = new SignalWatcher();
        $this->adapter = new NativeAdapter($this->timers, $this->streams, $this->signals);
    }

    public function testMetadata(): void
    {
        self::assertSame('native', $this->adapter->name);
        self::assertTrue($this->adapter->isAvailable());
        self::assertFalse($this->adapter->supportsCoroutines());
    }

    public function testTickReturnsFalseWhenNoWork(): void
    {
        $result = $this->adapter->tick(0.0);

        self::assertFalse($result);
    }

    public function testFutureTickCallbacksExecuted(): void
    {
        $executed = false;

        $this->adapter->enqueueTick(static function () use (&$executed): void {
            $executed = true;
        });

        // Need at least one watcher for tick() to return true
        $this->timers->addTimer(10.0, static fn() => null);
        $this->adapter->tick(0.0);

        self::assertTrue($executed);
    }

    public function testFutureTicksExecuteBeforeTimers(): void
    {
        $order = [];

        $this->timers->addTimer(0.0, static function () use (&$order): void {
            $order[] = 'timer';
        });

        $this->adapter->enqueueTick(static function () use (&$order): void {
            $order[] = 'tick';
        });

        $this->adapter->tick(0.0);

        // Future ticks always execute before timer polling
        self::assertSame('tick', $order[0]);
    }

    public function testNestedFutureTicksAreDrained(): void
    {
        $count = 0;

        $this->adapter->enqueueTick(function () use (&$count): void {
            ++$count;
            if ($count < 3) {
                $this->adapter->enqueueTick(function () use (&$count): void {
                    ++$count;
                    if ($count < 3) {
                        $this->adapter->enqueueTick(static function () use (&$count): void {
                            ++$count;
                        });
                    }
                });
            }
        });

        $this->timers->addTimer(10.0, static fn() => null);
        $this->adapter->tick(0.0);

        self::assertSame(3, $count);
    }

    public function testTimerFiringWithinTick(): void
    {
        $fired = false;

        $this->timers->addTimer(0.0, static function () use (&$fired): void {
            $fired = true;
        });

        // Add another timer to keep work alive
        $this->timers->addTimer(10.0, static fn() => null);

        $this->adapter->tick(0.0);

        self::assertTrue($fired);
    }

    public function testStreamPolling(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);

        [$readSide, $writeSide] = $pair;
        stream_set_blocking($readSide, false);
        stream_set_blocking($writeSide, false);

        // Write data so readSide becomes readable
        fwrite($writeSide, 'hello');

        $received = null;
        $this->streams->addRead($readSide, static function ($stream) use (&$received): void {
            $received = fread($stream, 1024);
        });

        $this->adapter->tick(0.1);

        self::assertSame('hello', $received);

        fclose($readSide);
        fclose($writeSide);
    }
}
