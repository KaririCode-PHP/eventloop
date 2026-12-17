<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Core\Timer;

/**
 * One scheduled firing of a timer: when it is due on the monotonic clock,
 * the order it was scheduled in (which breaks ties between timers due at
 * the same time) and, for a periodic timer, the interval to the next one.
 *
 * Preconditions: built by TimerScheduler, with seconds on its monotonic
 * clock.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $entry = new TimerEntry('tmr_1', 0.5, false, static fn () => null, scheduledAt: 10.0, sequence: 1);
 *     $entry->nextFireTime;   // 10.5
 *
 * References: ADR-001 (Composition-Based Loop Architecture).
 *
 * @internal TimerScheduler's queue entry; outside the semantic-versioning promise.
 *
 * @see https://www.php.net/manual/en/function.hrtime.php
 *
 * @since 4.0.0
 */
final readonly class TimerEntry
{
    public float $nextFireTime;

    /**
     * @param \Closure(): mixed $callback
     */
    public function __construct(
        public string $id,
        public float $interval,
        public bool $periodic,
        public \Closure $callback,
        public float $scheduledAt,
        public int $sequence,
    ) {
        $this->nextFireTime = $this->scheduledAt + $this->interval;
    }

    /** The next firing of a periodic timer, $interval after $now. */
    public function reschedule(float $now, int $sequence): self
    {
        return new self(id: $this->id, interval: $this->interval, periodic: true, callback: $this->callback, scheduledAt: $now, sequence: $sequence);
    }
}
