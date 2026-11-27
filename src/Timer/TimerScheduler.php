<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Timer;

/**
 * Min-heap timer scheduler.
 *
 * Stores timers ordered by their next fire time using SplPriorityQueue
 * with negated priorities (SplPriorityQueue is a max-heap; negating
 * the timestamp converts it to min-heap behavior).
 *
 * Complexity:
 *   schedule:  O(log n)
 *   cancel:    O(1) amortized (lazy deletion via cancelled set)
 *   nextFire:  O(1)
 *   tick:      O(k log n) where k = expired timers
 *
 * Preconditions: times are in seconds on the monotonic clock of
 * TimerScheduler::now(); tick($now) runs every timer due by $now and
 * reschedules periodic ones, and a cancelled id is skipped when its turn
 * comes.
 *
 * Thread-safety: one scheduler per loop.
 *
 * References: ADR-001 (Composition-Based Loop Architecture); ADR-002
 * (Unified Callback Registry).
 *
 * Example:
 *
 *     use KaririCode\EventLoop\Timer\TimerScheduler;
 *
 *     $timers = new TimerScheduler();
 *     $id = $timers->addTimer(0.5, static fn () => print "fired\n");
 *     $timers->tick(TimerScheduler::now() + 1.0); // runs every timer due by then
 *
 * @since 4.0.0
 */
final class TimerScheduler implements \Countable
{
    /** @var \SplPriorityQueue<int, TimerEntry> */
    private \SplPriorityQueue $queue;

    /** @var array<string, TimerEntry> Active timers keyed by id. */
    private array $timers = [];

    /** @var array<string, true> Cancelled timer ids (lazy deletion). */
    private array $cancelled = [];

    private int $idCounter = 0;

    public function __construct()
    {
        $this->queue = new \SplPriorityQueue();
        $this->queue->setExtractFlags(\SplPriorityQueue::EXTR_DATA);
    }

    /**
     * Schedule a one-shot timer.
     */
    public function addTimer(float $seconds, callable $callback): string
    {
        return $this->schedule($seconds, $callback, periodic: false);
    }

    /**
     * Schedule a periodic timer.
     */
    public function addPeriodicTimer(float $interval, callable $callback): string
    {
        return $this->schedule($interval, $callback, periodic: true);
    }

    /**
     * Cancel a timer by id (lazy — removed on next tick).
     */
    public function cancel(string $timerId): void
    {
        if (isset($this->timers[$timerId])) {
            unset($this->timers[$timerId]);
            $this->cancelled[$timerId] = true;
        }
    }

    /**
     * Fire all expired timers and reschedule periodic ones.
     *
     * @return int Number of timers fired
     */
    public function tick(float $now): int
    {
        $fired = 0;
        $rescheduled = [];

        while (!$this->queue->isEmpty()) {
            /** @var TimerEntry $entry */
            $entry = $this->queue->top();

            if ($entry->nextFireTime > $now) {
                break;
            }

            $this->queue->extract();

            // Lazy deletion: skip cancelled timers
            if (isset($this->cancelled[$entry->id])) {
                unset($this->cancelled[$entry->id]);

                continue;
            }

            // Timer might have been cancelled between enqueue and now
            if (!isset($this->timers[$entry->id])) {
                continue;
            }

            ($entry->callback)();
            ++$fired;

            if ($entry->periodic && $this->isScheduled($entry->id)) { // the callback may have cancelled it
                $next = $entry->reschedule($now);
                $this->timers[$entry->id] = $next;
                // Re-enqueue after this tick: a periodic timer fires at most once
                // per tick, so a zero/small interval cannot spin this loop forever.
                $rescheduled[] = $next;
            } else {
                unset($this->timers[$entry->id]);
            }
        }

        foreach ($rescheduled as $next) {
            $this->enqueue($next);
        }

        return $fired;
    }

    /**
     * Seconds until the next timer fires, or null if no timers.
     */
    public function nextFireDelay(float $now): ?float
    {
        // Skip cancelled entries at the top
        while (!$this->queue->isEmpty()) {
            /** @var TimerEntry $top */
            $top = $this->queue->top();

            if (!isset($this->cancelled[$top->id]) && isset($this->timers[$top->id])) {
                return max(0.0, $top->nextFireTime - $now);
            }

            $this->queue->extract();
            unset($this->cancelled[$top->id]);
        }

        return null;
    }

    #[\Override]
    public function count(): int
    {
        return \count($this->timers);
    }

    public function isEmpty(): bool
    {
        return $this->timers === [];
    }

    // ── Internal ─────────────────────────────────────────────────────────

    private function schedule(float $seconds, callable $callback, bool $periodic): string
    {
        $id = 'tmr_' . ++$this->idCounter;
        $now = self::now();

        $entry = new TimerEntry(
            id: $id,
            interval: $seconds,
            periodic: $periodic,
            callback: $callback(...),
            scheduledAt: $now,
        );

        $this->timers[$id] = $entry;
        $this->enqueue($entry);

        return $id;
    }

    private function enqueue(TimerEntry $entry): void
    {
        // Negate priority to convert max-heap → min-heap
        $this->queue->insert($entry, -(int) ($entry->nextFireTime * 1_000_000));
    }

    private function isScheduled(string $timerId): bool
    {
        return isset($this->timers[$timerId]);
    }

    /**
     * Seconds on the monotonic clock. Timers measure intervals, so they must
     * not follow wall-clock adjustments: an NTP step backwards would hold
     * every timer, one forwards would fire them all at once.
     */
    public static function now(): float
    {
        return hrtime(true) / 1_000_000_000;
    }
}
