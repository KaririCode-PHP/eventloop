<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Unit\Core\Timer;

use KaririCode\EventLoop\Core\Timer\TimerEntry;
use KaririCode\EventLoop\Core\Timer\TimerScheduler;
use KaririCode\EventLoop\Exception\LoopMisuseException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(TimerScheduler::class)]
#[CoversClass(TimerEntry::class)]
final class TimerSchedulerTest extends TestCase
{
    #[Test]
    public function aTimerFiresOnceWhenDueAndIsForgotten(): void
    {
        $timers = new TimerScheduler();
        $fired = 0;
        $timers->addTimer(0.5, static function () use (&$fired): void {
            ++$fired;
        });

        self::assertSame(0, $timers->tick(TimerScheduler::now()), 'not due yet');
        self::assertSame(1, $timers->tick(TimerScheduler::now() + 1.0));
        self::assertSame(0, $timers->tick(TimerScheduler::now() + 2.0));
        self::assertSame(1, $fired);
        self::assertTrue($timers->isEmpty());
        self::assertCount(0, $timers);
    }

    #[Test]
    public function aPeriodicTimerFiresAtMostOncePerTick(): void
    {
        $timers = new TimerScheduler();
        $fired = 0;
        $timers->addPeriodicTimer(0.0, static function () use (&$fired): void {
            ++$fired;
        });

        $timers->tick(TimerScheduler::now() + 1.0);
        $timers->tick(TimerScheduler::now() + 2.0);

        self::assertSame(2, $fired, 'a 0 s interval cannot hold one tick');
        self::assertCount(1, $timers);
    }

    #[Test]
    public function timersFireInDueOrderThenInTheOrderTheyWereScheduled(): void
    {
        $timers = new TimerScheduler();
        $order = [];

        foreach (['late' => 0.3, 'first' => 0.1, 'second' => 0.1, 'third' => 0.1, 'early' => 0.0] as $name => $delay) {
            $timers->addTimer($delay, static function () use (&$order, $name): void {
                $order[] = $name;
            });
        }

        $timers->tick(TimerScheduler::now() + 1.0);

        self::assertSame(['early', 'first', 'second', 'third', 'late'], $order);
    }

    #[Test]
    public function aTimerFiresAtExactlyItsDueTime(): void
    {
        $timers = new TimerScheduler();
        $timers->addTimer(0.5, static fn(): null => null);
        $due = $timers->nextFireDelay(0.0); // seconds from 0: the due time itself
        self::assertNotNull($due);

        self::assertSame(0, $timers->tick($due - 1e-6), 'not yet');
        self::assertSame(1, $timers->tick($due));
    }

    #[Test]
    public function periodicTimersRescheduledToTheSameTimeKeepTheirOrder(): void
    {
        $timers = new TimerScheduler();
        $order = [];
        $timers->addPeriodicTimer(1.0, static function () use (&$order): void {
            $order[] = 'a';
        });
        $timers->addPeriodicTimer(1.0, static function () use (&$order): void {
            $order[] = 'b';
        });
        $now = TimerScheduler::now() + 1.0;

        $timers->tick($now);       // both due; both rescheduled to exactly $now + 1.0
        $timers->tick($now + 1.0); // a tie, broken by the order they were rescheduled in

        self::assertSame(['a', 'b', 'a', 'b'], $order);
    }

    #[Test]
    public function aCancelledTimerNeverFires(): void
    {
        $timers = new TimerScheduler();
        $fired = false;
        $id = $timers->addTimer(0.0, static function () use (&$fired): void {
            $fired = true;
        });

        $timers->cancel($id);
        $timers->cancel($id);
        $timers->cancel('tmr_999');

        self::assertSame(0, $timers->tick(TimerScheduler::now() + 1.0));
        self::assertFalse($fired);
        self::assertNull($timers->nextFireDelay(TimerScheduler::now()), 'the cancelled entry is dropped from the top');
    }

    #[Test]
    public function aCancelledTimerLetsGoOfItsCallbackAtOnce(): void
    {
        $timers = new TimerScheduler();
        $request = new \stdClass();
        $held = \WeakReference::create($request);
        $ids = [
            $timers->addTimer(3600.0, static fn(): \stdClass => $request),
            $timers->addPeriodicTimer(3600.0, static fn(): \stdClass => $request),
        ];
        unset($request);
        self::assertNotNull($held->get(), 'a live timer keeps what its callback uses');

        array_map($timers->cancel(...), $ids);

        self::assertNull($held->get(), 'an hour before its due time');
    }

    /** @return iterable<string, array{float}> */
    public static function farDelays(): iterable
    {
        yield 'more microseconds than an integer holds' => [1e13];
        yield 'more seconds than any clock reaches' => [1e300];
        yield 'the largest float' => [PHP_FLOAT_MAX];
    }

    #[DataProvider('farDelays')]
    #[Test]
    public function aTimerFarInTheFutureDoesNotHoldBackTheOthers(float $seconds): void
    {
        $timers = new TimerScheduler();
        $order = [];
        $timers->addTimer($seconds, static function () use (&$order): void {
            $order[] = 'far';
        });
        $timers->addTimer(0.01, static function () use (&$order): void {
            $order[] = 'near';
        });

        $delay = $timers->nextFireDelay(TimerScheduler::now());

        self::assertNotNull($delay);
        self::assertLessThanOrEqual(0.01, $delay, 'the loop waits for the near one');
        self::assertSame(1, $timers->tick(TimerScheduler::now() + 1.0));
        self::assertSame(['near'], $order);
        self::assertCount(1, $timers);
    }

    #[Test]
    public function aPeriodicTimerCanCancelItselfFromItsCallback(): void
    {
        $timers = new TimerScheduler();
        $fired = 0;
        $id = '';
        $id = $timers->addPeriodicTimer(0.0, static function () use (&$fired, &$id, $timers): void {
            ++$fired;
            $timers->cancel($id);
        });

        $timers->tick(TimerScheduler::now() + 1.0);
        $timers->tick(TimerScheduler::now() + 2.0);

        self::assertSame(1, $fired);
        self::assertTrue($timers->isEmpty());
    }

    #[Test]
    public function aPeriodicTimerThatThrowsIsScheduledAgain(): void
    {
        $timers = new TimerScheduler();
        $fired = [];
        $timers->addPeriodicTimer(1.0, static function () use (&$fired): void {
            $fired[] = 'before';
        });
        $timers->addPeriodicTimer(1.0, static function () use (&$fired): never {
            $fired[] = 'fails';

            throw new \RuntimeException('mail server down');
        });
        $timers->addTimer(1.0, static function () use (&$fired): void {
            $fired[] = 'after';
        });
        $now = TimerScheduler::now() + 1.5;

        try {
            $timers->tick($now);
            self::fail('the exception leaves the tick');
        } catch (\RuntimeException) {
        }

        self::assertSame(['before', 'fails'], $fired);
        self::assertSame(1, $timers->tick($now), 'the one the exception kept from running is still due');
        self::assertSame(['before', 'fails', 'after'], $fired);
        self::assertEqualsWithDelta(1.0, $timers->nextFireDelay($now), 0.001, 'one interval after the tick that failed');
        self::assertCount(2, $timers);
    }

    #[Test]
    public function aPeriodicTimerThatCancelsItselfThenThrowsStaysCancelled(): void
    {
        $timers = new TimerScheduler();
        $id = '';
        $id = $timers->addPeriodicTimer(0.0, static function () use (&$id, $timers): never {
            $timers->cancel($id);

            throw new \RuntimeException('mail server down');
        });

        try {
            $timers->tick(TimerScheduler::now() + 1.0);
            self::fail('the exception leaves the tick');
        } catch (\RuntimeException) {
        }

        self::assertTrue($timers->isEmpty());
        self::assertNull($timers->nextFireDelay(TimerScheduler::now()));
    }

    #[Test]
    public function aTimerAddedByACallbackWaitsForTheNextTick(): void
    {
        $timers = new TimerScheduler();
        $fired = [];
        $timers->addTimer(0.0, static function () use (&$fired, $timers): void {
            $fired[] = 'outer';
            $timers->addTimer(0.0, static function () use (&$fired): void {
                $fired[] = 'inner';
            });
        });

        $now = TimerScheduler::now();
        $timers->tick($now);

        self::assertSame(['outer'], $fired);
        $timers->tick(TimerScheduler::now() + 0.001);
        self::assertSame(['outer', 'inner'], $fired);
    }

    #[Test]
    public function theNextDelayIsZeroForAnOverdueTimerAndNullWithoutTimers(): void
    {
        $timers = new TimerScheduler();
        self::assertNull($timers->nextFireDelay(TimerScheduler::now()));

        $timers->addTimer(10.0, static fn(): null => null);
        $now = TimerScheduler::now();
        $delay = $timers->nextFireDelay($now);

        self::assertNotNull($delay);
        self::assertGreaterThan(9.9, $delay);
        self::assertLessThanOrEqual(10.0, $delay);
        self::assertSame(0.0, $timers->nextFireDelay($now + 60.0));
    }

    #[Test]
    public function theClockIsMonotonicSeconds(): void
    {
        $before = TimerScheduler::now();
        usleep(10_000);
        $after = TimerScheduler::now();

        self::assertGreaterThan($before, $after);
        self::assertLessThan(1.0, $after - $before);
    }

    /** @return iterable<string, array{float}> */
    public static function invalidDelays(): iterable
    {
        yield 'negative' => [-0.001];
        yield 'infinite' => [INF];
        yield 'not a number' => [NAN];
    }

    #[DataProvider('invalidDelays')]
    #[Group('fail-closed')]
    #[Test]
    public function aDelayMustBeAFiniteNumberOfSecondsZeroOrMore(float $seconds): void
    {
        $timers = new TimerScheduler();

        foreach ([$timers->addTimer(...), $timers->addPeriodicTimer(...)] as $add) {
            try {
                $add($seconds, static fn(): null => null);
                self::fail('refused');
            } catch (LoopMisuseException $e) {
                self::assertSame(2100, $e->getCode());
            }
        }

        self::assertTrue($timers->isEmpty());
    }

    /** About 300 bytes of each stayed for the hour: 30 MB. */
    #[Group('fail-closed')]
    #[Test]
    public function cancelledTimersDoNotStayUntilTheirTimeComes(): void
    {
        $timers = new TimerScheduler();
        $callback = static fn(): null => null;
        $order = [];
        $timers->addTimer(3_600.0, static function () use (&$order): void {
            $order[] = 'second';
        });
        $timers->addTimer(3_599.0, static function () use (&$order): void {
            $order[] = 'first';
        });
        $before = memory_get_usage();

        for ($timer = 0; $timer < 100_000; ++$timer) {
            $timers->cancel($timers->addTimer(3_600.0, $callback));
        }

        self::assertLessThan(200_000, memory_get_usage() - $before);
        self::assertCount(2, $timers);
        self::assertSame(2, $timers->tick(TimerScheduler::now() + 3_601.0));
        self::assertSame(['first', 'second'], $order, 'the live ones keep their order');
    }

    /** The periodic timers that fired are off the heap until the tick ends: a rebuild in between would put them on it twice. */
    #[Test]
    public function aCallbackThatCancelsManyTimersLeavesThePeriodicOnesOnce(): void
    {
        $timers = new TimerScheduler();
        $fired = [];
        $many = [];
        $timers->addPeriodicTimer(1.0, static function () use (&$fired): void {
            $fired[] = 'periodic';
        });
        $timers->addTimer(1.0, static function () use (&$fired, &$many, $timers): void {
            array_map($timers->cancel(...), $many);
            $fired[] = 'cancels';
        });

        for ($timer = 0; $timer < 1_000; ++$timer) {
            $many[] = $timers->addTimer(3_600.0, static fn(): null => null);
        }

        $before = memory_get_usage();
        $now = TimerScheduler::now();
        self::assertSame(2, $timers->tick($now + 1.5));
        self::assertLessThan($before - 100_000, memory_get_usage(), 'the heap is rebuilt when the tick ends');
        self::assertSame(1, $timers->tick($now + 2.6));
        self::assertSame(0, $timers->tick($now + 2.7));
        self::assertSame(['periodic', 'cancels', 'periodic'], $fired);
        self::assertCount(1, $timers);
    }
}
