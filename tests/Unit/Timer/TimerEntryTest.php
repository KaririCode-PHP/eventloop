<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Unit\Timer;

use KaririCode\EventLoop\Timer\TimerEntry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TimerEntry::class)]
final class TimerEntryTest extends TestCase
{
    public function testNextFireTimeCalculation(): void
    {
        $entry = new TimerEntry(
            id: 'tmr_1',
            interval: 0.5,
            periodic: false,
            callback: static fn() => null,
            scheduledAt: 1000.0,
        );

        self::assertSame(1000.5, $entry->nextFireTime);
    }

    public function testRescheduleCreatesNewInstance(): void
    {
        $original = new TimerEntry(
            id: 'tmr_1',
            interval: 1.0,
            periodic: true,
            callback: static fn() => null,
            scheduledAt: 100.0,
        );

        $rescheduled = $original->reschedule(200.0);

        self::assertNotSame($original, $rescheduled);
        self::assertSame('tmr_1', $rescheduled->id);
        self::assertSame(1.0, $rescheduled->interval);
        self::assertTrue($rescheduled->periodic);
        self::assertSame(200.0, $rescheduled->scheduledAt);
        self::assertSame(201.0, $rescheduled->nextFireTime);

        // Original unchanged (immutable)
        self::assertSame(100.0, $original->scheduledAt);
    }

    public function testImmutability(): void
    {
        $entry = new TimerEntry(
            id: 'tmr_x',
            interval: 0.1,
            periodic: false,
            callback: static fn() => null,
            scheduledAt: 50.0,
        );

        // readonly class — properties cannot be reassigned
        self::assertSame('tmr_x', $entry->id);
        self::assertSame(0.1, $entry->interval);
        self::assertFalse($entry->periodic);
    }
}
