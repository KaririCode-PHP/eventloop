<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * run() called before the running one has returned, also after stop(); the
 * loop is not reentrant.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-013): a kariricode/contract Configuration failure, code 2004
 * (EventLoopCode::RunWhileRunning). Its private constructor fixes the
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
 * use KaririCode\EventLoop\Exception\RunWhileRunningException;
 * use KaririCode\EventLoop\LoopDriver;
 *
 * $loop = new LoopDriver();
 * $loop->defer(static fn () => $loop->run());
 * try {
 *     $loop->run();
 * } catch (RunWhileRunningException $e) {
 *     $refused = $e->errorCode;
 * }
 * assert(isset($refused));
 * assert($refused === EventLoopCode::RunWhileRunning);
 * ```
 *
 * References: KaririCode Specification 4.8.1 §8.4, E-047, E-073, E-074;
 * ADR-001 (Composition Architecture); ADR-008, ADR-013.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class RunWhileRunningException extends ConfigurationException implements LoopMisuseException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: EventLoopCode::RunWhileRunning, message: $message);
    }

    public static function notReentrant(): self
    {
        return new self('run() was called while the loop is running; it is not reentrant.');
    }
}
