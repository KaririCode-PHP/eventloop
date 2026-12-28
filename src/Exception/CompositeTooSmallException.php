<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * A composite cancellation of fewer than two tokens.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-013): a kariricode/contract Configuration failure, code 2450
 * (EventLoopCode::CompositeTooSmall). Its private constructor fixes the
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
 * use KaririCode\EventLoop\Core\Cancellation\CancellationSource;
 * use KaririCode\EventLoop\Core\Cancellation\CompositeCancellation;
 * use KaririCode\EventLoop\Exception\CompositeTooSmallException;
 *
 * $source = new CancellationSource();
 * try {
 *     new CompositeCancellation($source->token);
 * } catch (CompositeTooSmallException $e) {
 *     $refused = $e->tokens;
 * }
 * assert(isset($refused));
 * assert($refused === 1);
 * ```
 *
 * References: KaririCode Specification 4.8.1 §8.4, E-047, E-073, E-074;
 * ADR-004 (Cooperative Cancellation System); ADR-008, ADR-013.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class CompositeTooSmallException extends ConfigurationException implements LoopMisuseException
{
    /** The tokens given. */
    public private(set) int $tokens = 0;

    private function __construct(string $message)
    {
        parent::__construct(errorCode: EventLoopCode::CompositeTooSmall, message: $message);
    }

    public static function fewerThanTwo(int $tokens): self
    {
        $failure = new self('A composite cancellation needs at least two tokens.');
        $failure->tokens = $tokens;

        return $failure;
    }
}
