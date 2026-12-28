<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Exception;

use KaririCode\Exception\ErrorCode;
use Throwable;

/**
 * A signal watcher the platform cannot give (2300-2301): ext-pcntl is not
 * loaded, or the signal cannot be caught.
 *
 * Implemented by the final Configuration failures
 * SignalNotCatchableException, SignalsUnavailableException. Since 6.0.0 it
 * is an interface: each failure is its own final class (ADR-013), and a
 * catch of this name keeps working.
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
 * use KaririCode\EventLoop\Exception\UnsupportedSignalException;
 * use KaririCode\EventLoop\LoopDriver;
 *
 * $loop = new LoopDriver();
 * try {
 *     $loop->onSignal(SIGSTOP, static fn () => null);
 * } catch (UnsupportedSignalException $e) {
 *     $refused = $e->errorCode;
 * }
 * assert(isset($refused));
 * assert($refused === EventLoopCode::SignalNotCatchable);
 * ```
 *
 * References: KaririCode Specification 4.8.1 §8.4; ADR-006 (Signals, EINTR
 * and the Error Handler); ADR-008, ADR-013.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
interface UnsupportedSignalException extends Throwable
{
    public ErrorCode $errorCode { get; }
}
