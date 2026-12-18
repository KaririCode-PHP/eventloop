<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Unit\Property;

use Eris\Generators;
use Eris\TestTrait;
use KaririCode\EventLoop\Core\Timer\TimerScheduler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The timer scheduler fires each timer exactly once, earliest deadline first —
 * deadline being the scheduling instant plus the delay, not the delay alone.
 *
 * Property-based (Spec V4.3.3 §19.3): each property runs over generated
 * inputs; a failure is shrunk to the smallest counterexample, and ERIS_SEED
 * reproduces a run.
 */
#[CoversClass(TimerScheduler::class)]
final class TimerSchedulerPropertiesTest extends TestCase
{
    use TestTrait;

    #[Test]
    public function theEarliestDeadlineFiresFirst(): void
    {
        $this->forAll(Generators::seq(Generators::choose(0, 500)))
            ->then(function (array $delaysMs): void {
                $timers = new TimerScheduler();
                $deadlines = []; // per timer: the window its deadline falls in (scheduling takes time)
                $fired = [];
                foreach ($delaysMs as $index => $ms) {
                    self::assertIsInt($ms);
                    $before = TimerScheduler::now();
                    $timers->addTimer($ms / 1000, static function () use (&$fired, $index): void {
                        $fired[] = $index;
                    });
                    $deadlines[$index] = [$before + $ms / 1000, TimerScheduler::now() + $ms / 1000];
                }

                $timers->tick(TimerScheduler::now() + 1.0);

                $once = $fired;
                sort($once);
                self::assertSame(array_keys($delaysMs), $once, 'every timer fires exactly once');
                for ($k = 1, $n = \count($fired); $k < $n; ++$k) {
                    // A timer fired later cannot have a deadline that is surely earlier
                    self::assertGreaterThanOrEqual($deadlines[$fired[$k - 1]][0], $deadlines[$fired[$k]][1]);
                }
            });
    }
}
