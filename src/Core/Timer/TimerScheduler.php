<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Core\Timer;

use KaririCode\EventLoop\Exception\InvalidDelayException;

/**
 * Decides which delayed and repeated callbacks of a loop are due, and when
 * the next one is. The timers are in a heap by due time: tick() fires those that
 * are due, in due order and, for the same due time, in the order they were
 * scheduled; a periodic timer is put back at most once per tick, so a 0 s
 * interval cannot hold the loop in one tick. Time is hrtime(), which does
 * not follow wall-clock steps.
 *
 * Preconditions: delays and intervals are finite and 0 or more
 * (LoopMisuseException 2100 otherwise). cancel() is lazy: the entry stays
 * in the heap until it comes up, so a cancelled long timer holds its memory
 * until its due time.
 *
 * Thread-safety: mutable state of one loop, used from its thread.
 *
 * Side effects: tick() runs callbacks.
 *
 * Example:
 *
 * ```php
 * use KaririCode\EventLoop\Core\Timer\TimerScheduler;
 *
 * $timers = new TimerScheduler();
 * $fired = [];
 * $timers->addTimer(0.25, static function () use (&$fired): void {
 *     $fired[] = 'reminder';
 * });
 *
 * assert($timers->tick(TimerScheduler::now()) === 0);
 * assert($timers->tick(TimerScheduler::now() + 0.3) === 1 && $fired === ['reminder']);
 * ```
 *
 * References: ADR-001 (Composition-Based Loop Architecture); PHP manual,
 * hrtime().
 *
 * @see https://www.php.net/manual/en/class.splpriorityqueue.php
 *
 * @since 4.0.0
 *
 * @api
 */
final class TimerScheduler implements \Countable
{
    /** @var \SplPriorityQueue<array{int, int}, TimerEntry> */
    private \SplPriorityQueue $queue;

    /** @var array<string, TimerEntry> The current entry of each live timer */
    private array $timers = [];

    private int $idCounter = 0;

    private int $sequence = 0;

    public function __construct()
    {
        $this->queue = new \SplPriorityQueue(); // extracts the data, the default
    }

    /**
     * @param callable(): mixed $callback
     */
    public function addTimer(float $seconds, callable $callback): string
    {
        return $this->schedule(seconds: $seconds, callback: $callback, periodic: false);
    }

    /**
     * @param callable(): mixed $callback
     */
    public function addPeriodicTimer(float $interval, callable $callback): string
    {
        return $this->schedule(seconds: $interval, callback: $callback, periodic: true);
    }

    /** Cancel a timer; an unknown or fired id is ignored. */
    public function cancel(string $timerId): void
    {
        unset($this->timers[$timerId]);
    }

    /**
     * Fire every timer due at $now. An exception of a callback leaves
     * tick(): the timers it kept from firing stay due, and a periodic timer
     * that threw fires again after its interval.
     *
     * @return int Number of timers fired
     */
    public function tick(float $now): int
    {
        $fired = 0;
        $again = [];

        try {
            while (($entry = $this->nextLive()) !== null && $entry->nextFireTime <= $now) {
                $this->queue->extract();

                if ($entry->periodic) {
                    $next = $entry->reschedule($now, ++$this->sequence);
                    $this->timers[$entry->id] = $next;
                    $again[] = $next;
                } else {
                    unset($this->timers[$entry->id]);
                }

                ($entry->callback)();
                ++$fired;
            }
        } finally {
            $this->requeue($again); // also when a callback threw
        }

        return $fired;
    }

    /**
     * Seconds until the next timer is due, 0 when one is overdue, or null
     * when none is scheduled.
     */
    public function nextFireDelay(float $now): ?float
    {
        $entry = $this->nextLive();

        return $entry === null ? null : max(0.0, $entry->nextFireTime - $now);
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

    /** Seconds on the monotonic clock. */
    public static function now(): float
    {
        return (float) hrtime(true) / 1e9;
    }

    // ── Internal ─────────────────────────────────────────────────────────

    /** @param callable(): mixed $callback */
    private function schedule(float $seconds, callable $callback, bool $periodic): string
    {
        if (!is_finite($seconds) || $seconds < 0.0) {
            throw InvalidDelayException::notFiniteOrNegative();
        }

        $id = 'tmr_' . ++$this->idCounter;
        $entry = new TimerEntry(id: $id, interval: $seconds, periodic: $periodic, callback: $callback(...), scheduledAt: self::now(), sequence: ++$this->sequence);
        $this->timers[$id] = $entry;
        $this->enqueue($entry);

        return $id;
    }

    /** @param list<TimerEntry> $entries the next firing of each periodic timer that fired */
    private function requeue(array $entries): void
    {
        foreach ($entries as $entry) {
            // The callback may have cancelled its own timer
            if (($this->timers[$entry->id] ?? null) === $entry) {
                $this->enqueue($entry);
            }
        }
    }

    /** The earliest entry still live, after dropping cancelled and replaced ones from the top. */
    private function nextLive(): ?TimerEntry
    {
        while (!$this->queue->isEmpty()) {
            /** @var TimerEntry $top PHPStan types SplPriorityQueue::top() for every extract flag, not the one the queue keeps (E-077). */
            $top = $this->queue->top();

            if (($this->timers[$top->id] ?? null) === $top) {
                return $top;
            }

            $this->queue->extract();
        }

        return null;
    }

    private function enqueue(TimerEntry $entry): void
    {
        // A max-heap: the earliest time, then the earliest sequence, has the highest priority
        $this->queue->insert($entry, [-(int) round($entry->nextFireTime * 1e6), -$entry->sequence]);
    }
}
