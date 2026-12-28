<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Exception;

use KaririCode\Exception\ErrorCode;
use Throwable;

/**
 * The loop or a fiber suspension was used against its rules (2000-2004,
 * 2100, 2450): a suspension resumed twice or suspended again, {main}
 * suspended from inside a running loop, the loop running out of work while
 * {main} waits, run() called while the loop runs, a timer delay that is
 * not a finite number of seconds, a composite cancellation of fewer than
 * two tokens. Each is a bug in the calling code, found where it happens.
 *
 * Implemented by the final Configuration failures
 * CompositeTooSmallException, InvalidDelayException,
 * LoopEndedWhileSuspendedException, MainSuspendedWhileRunningException,
 * RunWhileRunningException, SuspensionResumedTwiceException,
 * SuspensionReusedException. Since 6.0.0 it is an interface: each failure
 * is its own final class (ADR-013), and a catch of this name keeps
 * working.
 *
 * Preconditions: implemented only by the final exceptions of this
 * namespace.
 *
 * Thread-safety: an interface.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\EventLoop\Exception\EventLoopCode;
 * use KaririCode\EventLoop\Exception\LoopMisuseException;
 * use KaririCode\EventLoop\LoopDriver;
 *
 * $loop = new LoopDriver();
 * $suspension = $loop->createSuspension();
 * $suspension->resume('paid');
 * try {
 *     $suspension->resume('paid again');
 * } catch (LoopMisuseException $e) {
 *     $refused = $e->errorCode;
 * }
 * assert(isset($refused));
 * assert($refused === EventLoopCode::SuspensionResumedTwice);
 * ```
 *
 * References: KaririCode Specification 4.8.1 §8.4; ADR-003 (Fiber-Based
 * Suspension API); ADR-008, ADR-013.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
interface LoopMisuseException extends Throwable
{
    public ErrorCode $errorCode { get; }
}
