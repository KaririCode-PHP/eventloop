<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Unit\Timer;

use KaririCode\EventLoop\Timer\TimerScheduler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TimerScheduler::class)]
final class TimerSchedulerTest extends TestCase
{
    private TimerScheduler $scheduler;

    protected function setUp(): void
    {
        $this->scheduler = new TimerScheduler();
    }

    public function testEmptySchedulerHasNoTimers(): void
    {
        self::assertTrue($this->scheduler->isEmpty());
        self::assertSame(0, $this->scheduler->count());
    }

    public function testAddTimerReturnsUniqueId(): void
    {
        $id1 = $this->scheduler->addTimer(1.0, static fn() => null);
        $id2 = $this->scheduler->addTimer(1.0, static fn() => null);

        self::assertStringStartsWith('tmr_', $id1);
        self::assertStringStartsWith('tmr_', $id2);
        self::assertNotSame($id1, $id2);
        self::assertSame(2, $this->scheduler->count());
    }

    public function testOneShotTimerFiresOnce(): void
    {
        $fired = 0;
        $this->scheduler->addTimer(0.0, static function () use (&$fired): void {
            ++$fired;
        });

        $now = TimerScheduler::now() + 0.01;
        $this->scheduler->tick($now);

        self::assertSame(1, $fired);
        self::assertTrue($this->scheduler->isEmpty());
    }

    public function testPeriodicTimerReschedules(): void
    {
        $fired = 0;
        $this->scheduler->addPeriodicTimer(0.0, static function () use (&$fired): void {
            ++$fired;
        });

        $now = TimerScheduler::now() + 0.01;

        $this->scheduler->tick($now);
        self::assertSame(1, $fired);
        self::assertFalse($this->scheduler->isEmpty());

        $this->scheduler->tick($now + 0.01);
        self::assertSame(2, $fired);
        self::assertFalse($this->scheduler->isEmpty());
    }

    public function testCancelPreventsExecution(): void
    {
        $fired = false;
        $id = $this->scheduler->addTimer(0.0, static function () use (&$fired): void {
            $fired = true;
        });

        $this->scheduler->cancel($id);

        $now = TimerScheduler::now() + 0.01;
        $this->scheduler->tick($now);

        self::assertFalse($fired);
        self::assertTrue($this->scheduler->isEmpty());
    }

    public function testCancelPeriodicStopsRescheduling(): void
    {
        $fired = 0;
        $id = $this->scheduler->addPeriodicTimer(0.0, static function () use (&$fired): void {
            ++$fired;
        });

        $now = TimerScheduler::now() + 0.01;
        $this->scheduler->tick($now);
        self::assertSame(1, $fired);

        $this->scheduler->cancel($id);
        $this->scheduler->tick($now + 0.01);
        self::assertSame(1, $fired);
    }

    public function testTimersFireInScheduledOrder(): void
    {
        $order = [];

        $this->scheduler->addTimer(0.02, static function () use (&$order): void {
            $order[] = 'B';
        });
        $this->scheduler->addTimer(0.01, static function () use (&$order): void {
            $order[] = 'A';
        });
        $this->scheduler->addTimer(0.03, static function () use (&$order): void {
            $order[] = 'C';
        });

        $now = TimerScheduler::now() + 0.05;
        $this->scheduler->tick($now);

        self::assertSame(['A', 'B', 'C'], $order);
    }

    public function testNextFireDelayReturnsCorrectDelay(): void
    {
        $now = TimerScheduler::now();
        $this->scheduler->addTimer(1.0, static fn() => null);

        $delay = $this->scheduler->nextFireDelay($now);

        self::assertNotNull($delay);
        self::assertGreaterThan(0.9, $delay);
        self::assertLessThanOrEqual(1.1, $delay);
    }

    public function testNextFireDelayReturnsNullWhenEmpty(): void
    {
        self::assertNull($this->scheduler->nextFireDelay(TimerScheduler::now()));
    }

    public function testTickReturnsCountOfFiredTimers(): void
    {
        $this->scheduler->addTimer(0.0, static fn() => null);
        $this->scheduler->addTimer(0.0, static fn() => null);
        $this->scheduler->addTimer(100.0, static fn() => null);

        $now = TimerScheduler::now() + 0.01;
        $firedCount = $this->scheduler->tick($now);

        self::assertSame(2, $firedCount);
    }

    public function testCancelNonExistentTimerIsNoOp(): void
    {
        $this->scheduler->cancel('tmr_nonexistent');

        self::assertTrue($this->scheduler->isEmpty());
    }

    public function testTimerDoesNotFireBeforeScheduledTime(): void
    {
        $fired = false;
        $now = TimerScheduler::now();

        $this->scheduler->addTimer(10.0, static function () use (&$fired): void {
            $fired = true;
        });

        $this->scheduler->tick($now + 5.0);

        self::assertFalse($fired);
        self::assertSame(1, $this->scheduler->count());
    }
}
