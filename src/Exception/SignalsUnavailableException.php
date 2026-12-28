<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * A signal watcher without ext-pcntl.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-013): a kariricode/contract Configuration failure, code 2300
 * (EventLoopCode::SignalsUnavailable). Its private constructor fixes the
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
 * use KaririCode\EventLoop\Exception\EventLoopCode;
 * use KaririCode\EventLoop\Exception\SignalsUnavailableException;
 *
 * // what onSignal() raises where ext-pcntl is not loaded
 * $error = SignalsUnavailableException::noPcntl();
 *
 * assert($error->errorCode === EventLoopCode::SignalsUnavailable);
 * ```
 *
 * References: KaririCode Specification 4.8.1 §8.4, E-047, E-073, E-074;
 * ADR-006 (Signals, EINTR and the Error Handler); ADR-008, ADR-013.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class SignalsUnavailableException extends ConfigurationException implements UnsupportedSignalException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: EventLoopCode::SignalsUnavailable, message: $message);
    }

    public static function noPcntl(): self
    {
        return new self('Signal watchers need ext-pcntl, which is not loaded.');
    }
}
