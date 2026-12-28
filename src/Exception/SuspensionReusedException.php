<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * A suspension suspended again while suspended, or after it was resumed.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-013): a kariricode/contract Configuration failure, code 2001
 * (EventLoopCode::SuspensionReused). Its private constructor fixes the
 * code; each named constructor states one rule. It implements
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
 * use KaririCode\EventLoop\Exception\SuspensionReusedException;
 * use KaririCode\EventLoop\LoopDriver;
 *
 * $loop = new LoopDriver();
 * $suspension = $loop->createSuspension();
 * $suspension->resume(1);
 * $suspension->suspend();   // returns 1 at once; the suspension is now used up
 * try {
 *     $suspension->suspend();
 * } catch (SuspensionReusedException $e) {
 *     $refused = $e->errorCode;
 * }
 * assert(isset($refused));
 * assert($refused === EventLoopCode::SuspensionReused);
 * ```
 *
 * References: KaririCode Specification 4.8.1 §8.4, E-047, E-073, E-074;
 * ADR-003 (Fiber-Based Suspension API); ADR-008, ADR-013.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class SuspensionReusedException extends ConfigurationException implements LoopMisuseException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: EventLoopCode::SuspensionReused, message: $message);
    }

    public static function suspendedAgain(): self
    {
        return new self('The suspension is already suspended or was used before; create one per wait.');
    }
}
