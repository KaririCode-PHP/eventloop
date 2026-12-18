<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Unit\Core\Timer;

use KaririCode\EventLoop\Core\Timer\TimerEntry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(TimerEntry::class)]
final class TimerEntryTest extends TestCase
{
    #[Test]
    public function itIsDueItsIntervalAfterItWasScheduled(): void
    {
        $entry = new TimerEntry('tmr_1', 0.5, false, static fn(): null => null, scheduledAt: 10.0, sequence: 3);

        self::assertSame(10.5, $entry->nextFireTime);
        self::assertSame(['tmr_1', 0.5, false, 10.0, 3], [$entry->id, $entry->interval, $entry->periodic, $entry->scheduledAt, $entry->sequence]);
    }

    #[Test]
    public function reschedulingKeepsTheTimerAndMovesItsDueTime(): void
    {
        $callback = static fn(): null => null;
        $original = new TimerEntry('tmr_2', 2.0, true, $callback, scheduledAt: 1.0, sequence: 1);

        $next = $original->reschedule(5.0, 9);

        self::assertNotSame($original, $next);
        self::assertSame(['tmr_2', 2.0, true, 5.0, 7.0, 9], [$next->id, $next->interval, $next->periodic, $next->scheduledAt, $next->nextFireTime, $next->sequence]);
        self::assertSame($callback, $next->callback);
        self::assertSame(3.0, $original->nextFireTime, 'the original is not changed');
    }
}
