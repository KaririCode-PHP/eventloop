<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * A timer delay or interval that is not a finite number of seconds, 0 or
 * more.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-013): a kariricode/contract Configuration failure, code 2100
 * (EventLoopCode::InvalidDelay). Its private constructor fixes the code;
 * each named constructor states one rule. It implements
 * LoopMisuseException, so a catch of that name takes it with the other
 * failures of its block.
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
 * use KaririCode\EventLoop\Exception\InvalidDelayException;
 * use KaririCode\EventLoop\LoopDriver;
 *
 * $loop = new LoopDriver();
 * try {
 *     $loop->delay(-1.0, static fn () => null);
 * } catch (InvalidDelayException $e) {
 *     $refused = $e->errorCode;
 * }
 * assert(isset($refused));
 * assert($refused === EventLoopCode::InvalidDelay);
 * ```
 *
 * References: KaririCode Specification 4.8.1 §8.4, E-047, E-073, E-074;
 * ADR-002 (Unified Callback Registry); ADR-008, ADR-013.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class InvalidDelayException extends ConfigurationException implements LoopMisuseException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: EventLoopCode::InvalidDelay, message: $message);
    }

    public static function notFiniteOrNegative(): self
    {
        return new self('A timer delay or interval must be a finite number of seconds, 0 or more.');
    }
}
