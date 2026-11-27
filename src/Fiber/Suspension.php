<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Fiber;

use KaririCode\EventLoop\Exception\EventLoopException;

/**
 * Fiber-based suspension point for synchronous-style async code.
 *
 * This is the critical primitive that bridges callback-based event
 * loops with PHP's Fiber-based cooperative multitasking. It allows
 * code to suspend the current execution context (fiber or {main})
 * and resume it later when an event occurs.
 *
 * Usage:
 *   $suspension = $loop->createSuspension();
 *   $loop->delay(1.0, fn() => $suspension->resume('done'));
 *   $result = $suspension->suspend(); // blocks here, loop runs
 *   echo $result; // 'done'
 *
 * Neither ReactPHP nor Revolt expose Suspension as a standalone
 * composable object with built-in timeout support. KaririCode does.
 *
 * Preconditions: one suspend() per resume() or throw(): resuming twice
 * throws LoopMisuseException (2002). Inside a fiber, suspend() suspends it;
 * outside any fiber it runs the loop until the suspension is resumed. Create
 * a suspension per wait.
 *
 * Thread-safety: bound to the fiber that suspends and to its loop.
 *
 * Side effects: suspend() suspends the current fiber — or runs the loop when
 * called outside one — until resume() or throw() settles it.
 *
 * References: ADR-003 (Fiber-Based Suspension API); ADR-004 (Cooperative
 * Cancellation System).
 *
 * @since 4.0.0
 *
 * @template TResult
 */
final class Suspension
{
    private bool $pending = true;
    private bool $suspended = false;
    private mixed $value = null;
    private ?\Throwable $error = null;
    /** @var \Fiber<mixed, mixed, mixed, mixed>|null */
    private ?\Fiber $fiber = null;

    /** @var \Closure(): void Starts the event loop when suspending from {main} */
    private readonly \Closure $runLoop;

    /** @var \Closure(): void Stops the event loop when resuming */
    private readonly \Closure $stopLoop;

    /**
     * @param callable(): void $runLoop
     * @param callable(): void $stopLoop
     */
    public function __construct(
        callable $runLoop,
        callable $stopLoop,
    ) {
        $this->runLoop = $runLoop(...);
        $this->stopLoop = $stopLoop(...);
    }

    /**
     * Suspend the current execution context.
     *
     * If called from within a Fiber, suspends that Fiber.
     * If called from {main}, starts the event loop and blocks.
     *
     * @return TResult The value passed to resume()
     *
     * @throws \Throwable If throw() was called instead of resume()
     */
    public function suspend(): mixed
    {
        if (!$this->pending) {
            throw EventLoopException::suspensionAlreadyResumed();
        }

        $this->suspended = true;
        $this->fiber = \Fiber::getCurrent();

        if ($this->fiber !== null) {
            // Inside a fiber — suspend it, control returns to the loop
            \Fiber::suspend();

            if ($this->error !== null) {
                throw $this->error;
            }

            return $this->value;
        }

        // In {main} — run the event loop until resumed
        ($this->runLoop)();

        if ($this->error !== null) {
            throw $this->error;
        }

        return $this->value;
    }

    /**
     * Resume the suspended context with a value.
     *
     * @param TResult $value
     */
    public function resume(mixed $value = null): void
    {
        if (!$this->pending) {
            throw EventLoopException::suspensionAlreadyResumed();
        }

        $this->pending = false;
        $this->value = $value;

        if (!$this->suspended) {
            return;
        }

        $this->suspended = false;

        if ($this->fiber !== null) {
            $this->fiber->resume($value);
        } else {
            // Was suspended from {main} — stop the loop
            ($this->stopLoop)();
        }
    }

    /**
     * Resume the suspended context with an exception.
     */
    public function throw(\Throwable $throwable): void
    {
        if (!$this->pending) {
            throw EventLoopException::suspensionAlreadyResumed();
        }

        $this->pending = false;
        $this->error = $throwable;

        if (!$this->suspended) {
            return;
        }

        $this->suspended = false;

        if ($this->fiber !== null) {
            $this->fiber->throw($throwable);
        } else {
            ($this->stopLoop)();
        }
    }

    public function isPending(): bool
    {
        return $this->pending;
    }

    public function isSuspended(): bool
    {
        return $this->suspended;
    }
}
