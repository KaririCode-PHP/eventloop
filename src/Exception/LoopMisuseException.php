<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * The loop or a fiber suspension was used against its rules: a suspension
 * resumed twice or suspended again, {main} suspended from inside a running
 * loop, the loop running out of work while {main} waits on a suspension,
 * run() called while the loop runs, a timer delay that is not a finite
 * number of seconds, a composite cancellation of fewer than two tokens.
 * Each is a bug in the calling code, found where it happens.
 *
 * ARFA 1.3: P5 (misuse reported where it happens). Spec V4.3.3: final, a
 * kariricode/contract Configuration failure, built by named constructors.
 *
 * Preconditions: none.
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $suspension->resume(1);
 *     $suspension->resume(2);   // LoopMisuseException 2000
 *
 * References: KaririCode Spec V4.3.3 §8.4; ADR-003 (Fiber-Based
 * Suspension API); ADR-008.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class LoopMisuseException extends ConfigurationException
{
    public static function suspensionResumedTwice(): self
    {
        return new self(EventLoopCode::SuspensionResumedTwice, 'The suspension was already resumed.');
    }

    public static function suspensionReused(): self
    {
        return new self(EventLoopCode::SuspensionReused, 'The suspension is already suspended or was used before; create one per wait.');
    }

    public static function mainSuspendedWhileRunning(): self
    {
        return new self(EventLoopCode::MainSuspendedWhileRunning, 'A suspension in {main} cannot run the loop from inside a loop callback; suspend from a fiber.');
    }

    public static function loopEndedWhileSuspended(): self
    {
        return new self(EventLoopCode::LoopEndedWhileSuspended, 'The loop stopped, out of work or by stop(), before the suspension in {main} was resumed.');
    }

    public static function runWhileRunning(): self
    {
        return new self(EventLoopCode::RunWhileRunning, 'run() was called while the loop is running; it is not reentrant.');
    }

    public static function invalidDelay(): self
    {
        return new self(EventLoopCode::InvalidDelay, 'A timer delay or interval must be a finite number of seconds, 0 or more.');
    }

    public static function compositeTooSmall(int $tokens): self
    {
        return new self(EventLoopCode::CompositeTooSmall, sprintf('A composite cancellation needs at least two tokens; %d given.', $tokens));
    }
}
