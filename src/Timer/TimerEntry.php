<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Timer;

/**
 * Immutable descriptor for a scheduled timer.
 *
 * Value object stored in the TimerScheduler's priority queue.
 * Carries everything needed to fire and reschedule (if periodic).
 *
 * @internal Implementation detail (the scheduler's own record of one timer); not covered by semantic versioning.
 * @since 4.0.0
 */
final readonly class TimerEntry
{
    public float $nextFireTime;

    public function __construct(
        public string $id,
        public float $interval,
        public bool $periodic,
        public \Closure $callback,
        public float $scheduledAt,
    ) {
        $this->nextFireTime = $this->scheduledAt + $this->interval;
    }

    /**
     * Create a rescheduled copy for the next period.
     */
    public function reschedule(float $now): self
    {
        return new self(
            id: $this->id,
            interval: $this->interval,
            periodic: true,
            callback: $this->callback,
            scheduledAt: $now,
        );
    }
}
