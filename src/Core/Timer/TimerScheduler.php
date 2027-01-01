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
 * (LoopMisuseException 2100 otherwise). cancel() lets go of the callback
 * at once; the id and the due time leave the heap when the cancelled timers
 * in it outnumber the live ones, or when that time comes.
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
    /** Cancelled timers that the heap may always hold: to rebuild it for a few costs more than they take */
    private const int CANCELLED_KEPT = 64;

    /** @var \SplPriorityQueue<array{float, int}, string> The id of each timer, at most once */
    private \SplPriorityQueue $queue;

    /** @var array<string, TimerEntry> The current entry of each live timer */
    private array $timers = [];

    private int $idCounter = 0;

    private int $sequence = 0;

    /** Whether tick() runs: the periodic timers that fired in it are off the heap until it ends */
    private bool $ticking = false;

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
        $this->dropCancelled();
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
        $inside = $this->ticking;
        $this->ticking = true;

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
            $this->ticking = $inside;
            $this->dropCancelled();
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

    /** The live timer due first, after dropping the ids of cancelled ones from the top. */
    private function nextLive(): ?TimerEntry
    {
        while (!$this->queue->isEmpty()) {
            /** @var string $id PHPStan types SplPriorityQueue::top() for every extract flag, not the one the queue keeps (E-077). */
            $id = $this->queue->top();

            if (isset($this->timers[$id])) {
                return $this->timers[$id];
            }

            $this->queue->extract();
        }

        return null;
    }

    /** Rebuild the heap when the cancelled timers in it outnumber the live ones, which costs each cancel() little. */
    private function dropCancelled(): void
    {
        if ($this->ticking || \count($this->queue) <= 2 * \count($this->timers) + self::CANCELLED_KEPT) {
            return;
        }

        $this->queue = new \SplPriorityQueue();

        foreach ($this->timers as $entry) {
            $this->enqueue($entry);
        }
    }

    private function enqueue(TimerEntry $entry): void
    {
        // A max-heap: the earliest time, then the earliest sequence, has the highest priority
        $this->queue->insert($entry->id, [-$entry->nextFireTime, -$entry->sequence]);
    }
}
