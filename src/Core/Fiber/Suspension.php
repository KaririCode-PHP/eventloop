<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Core\Fiber;

use KaririCode\EventLoop\Exception\LoopEndedWhileSuspendedException;
use KaririCode\EventLoop\Exception\MainSuspendedWhileRunningException;
use KaririCode\EventLoop\Exception\SuspensionResumedTwiceException;
use KaririCode\EventLoop\Exception\SuspensionReusedException;

/**
 * One wait for one result, written as straight-line code: suspend() parks
 * the current fiber — or, in {main}, runs the loop — until resume() or
 * throw() settles the suspension, then returns the value or throws the
 * exception. A suspension settled before suspend() is called returns at
 * once.
 *
 * Preconditions: one suspension per wait: settling it twice, or suspending
 * it again, throws LoopMisuseException (2000, 2001). A loop callback waits in
 * a fiber of its own: suspend() called directly by one, in the {main} or the
 * fiber that runs the loop, would stop the loop it waits for and throws 2002.
 * In {main}, suspend() runs the loop, which must not run out of work before
 * the suspension is settled (2003); an exception of a callback leaves
 * suspend() as it leaves run(). Inside a fiber, the fiber is parked and the
 * caller's loop goes on.
 *
 * Thread-safety: bound to the fiber that suspends and to its loop.
 *
 * Side effects: suspend() parks the current fiber or runs the loop; resume()
 * and throw() continue the parked fiber at once, or stop the loop that
 * {main} is waiting in.
 *
 * Example:
 *
 * ```php
 * use KaririCode\EventLoop\LoopDriver;
 *
 * $loop = new LoopDriver();
 * $suspension = $loop->createSuspension();
 * $loop->delay(0.01, static fn () => $suspension->resume('payment approved'));
 *
 * assert($suspension->suspend() === 'payment approved');   // runs the loop until resume()
 * ```
 *
 * References: ADR-003 (Fiber-Based Suspension API); ADR-004 (Cooperative
 * Cancellation System); PHP manual, Fibers.
 *
 * @see https://www.php.net/manual/en/language.fibers.php
 *
 * @since 4.0.0
 *
 * @template TResult
 *
 * @api
 */
final class Suspension
{
    private const int WAITING = 0;
    private const int SUSPENDED = 1;
    private const int SETTLED = 2;
    private const int DELIVERED = 3;

    private int $state = self::WAITING;

    private mixed $value = null;

    private ?\Throwable $error = null;

    /** @var (\Closure(): void)|null Continues the parked fiber, or stops the loop {main} waits in */
    private ?\Closure $wake = null;

    /**
     * @param \Closure(): void $runLoop       runs the loop when {main} suspends
     * @param \Closure(): void $stopLoop      stops it when {main} is resumed
     * @param \Closure(): bool $loopIsRunning whether a callback is calling suspend() in {main}
     * @param FiberLocal|null  $loopRunsHere  has a value in the fiber the loop runs in, until it returns; null leaves a wait there unchecked
     */
    public function __construct(
        private readonly \Closure $runLoop,
        private readonly \Closure $stopLoop,
        private readonly \Closure $loopIsRunning,
        private readonly ?FiberLocal $loopRunsHere = null,
    ) {}

    /**
     * Wait until resume() or throw().
     *
     * @return TResult The value passed to resume()
     *
     * @throws \Throwable The exception passed to throw()
     */
    public function suspend(): mixed
    {
        if ($this->state === self::SETTLED) {
            return $this->deliver();
        }

        if ($this->state !== self::WAITING) {
            throw SuspensionReusedException::suspendedAgain();
        }

        $fiber = \Fiber::getCurrent();
        $calledBack = $fiber === null ? ($this->loopIsRunning)() : $this->loopRunsHere?->isInitialized();

        if ($calledBack === true) {
            throw MainSuspendedWhileRunningException::fromACallback(); // the loop would stop with the wait
        }

        $this->state = self::SUSPENDED;

        if ($fiber !== null) {
            $this->wake = static function () use ($fiber): void {
                $fiber->resume();
            };
            \Fiber::suspend();
        } else {
            $this->wake = $this->stopLoop;

            try {
                ($this->runLoop)();
            } finally {
                $this->wake = null; // {main} waits no longer: a late resume() must not stop another run()
            }
        }

        // Still suspended: the loop stopped without resume() or throw()
        if ($this->isSuspended()) {
            $this->state = self::DELIVERED;

            throw LoopEndedWhileSuspendedException::beforeResume();
        }

        return $this->deliver();
    }

    /**
     * @param TResult $value
     */
    public function resume(mixed $value = null): void
    {
        $this->settle($value, null);
    }

    public function throw(\Throwable $throwable): void
    {
        $this->settle(null, $throwable);
    }

    /** Whether resume() or throw() is still to come. */
    public function isPending(): bool
    {
        return $this->state < self::SETTLED;
    }

    public function isSuspended(): bool
    {
        return $this->state === self::SUSPENDED;
    }

    private function settle(mixed $value, ?\Throwable $error): void
    {
        if ($this->state >= self::SETTLED) {
            throw SuspensionResumedTwiceException::resumed();
        }

        // Set by suspend() only: a waiting suspension has nothing to wake
        $wake = $this->wake;
        $this->state = self::SETTLED;
        $this->value = $value;
        $this->error = $error;

        if ($wake !== null) {
            $wake();
        }
    }

    /** @return TResult */
    private function deliver(): mixed
    {
        $this->state = self::DELIVERED;

        if ($this->error !== null) {
            throw $this->error;
        }

        /** @var TResult */
        return $this->value;
    }
}
