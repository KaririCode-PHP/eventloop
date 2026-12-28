<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * A signal this platform does not let a process catch, such as SIGKILL.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-013): a kariricode/contract Configuration failure, code 2301
 * (EventLoopCode::SignalNotCatchable). Its private constructor fixes the
 * code; each named constructor states one rule. It implements
 * UnsupportedSignalException, so a catch of that name takes it with the
 * other failures of its block.
 *
 * Preconditions: built only by its named constructors; a message names
 * the rule, never an id or a value the caller gave: what varies is typed
 * data on the failure (E-047).
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\EventLoop\Exception\SignalNotCatchableException;
 * use KaririCode\EventLoop\LoopDriver;
 *
 * $loop = new LoopDriver();
 * try {
 *     $loop->onSignal(SIGKILL, static fn () => null);
 * } catch (SignalNotCatchableException $e) {
 *     $refused = $e->signal;
 * }
 * assert(isset($refused));
 * assert($refused === SIGKILL);
 * ```
 *
 * References: KaririCode Specification 4.8.1 §8.4, E-047, E-073, E-074;
 * ADR-006 (Signals, EINTR and the Error Handler); ADR-008, ADR-013.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class SignalNotCatchableException extends ConfigurationException implements UnsupportedSignalException
{
    /** The number of the signal. */
    public private(set) int $signal = 0;

    private function __construct(string $message)
    {
        parent::__construct(errorCode: EventLoopCode::SignalNotCatchable, message: $message);
    }

    public static function onThisPlatform(int $signal): self
    {
        $failure = new self('The signal cannot be caught on this platform.');
        $failure->signal = $signal;

        return $failure;
    }
}
