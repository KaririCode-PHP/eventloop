<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Exception;

use KaririCode\Exception\RuntimeException;

/**
 * An operation stopped because a TimeoutCancellation ran out.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-013): a kariricode/contract Runtime failure, code 2401
 * (EventLoopCode::TimedOut). Its private constructor fixes the code; each
 * named constructor states one rule. It implements CancelledException, so
 * a catch of that name takes it with the other failures of its block.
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
 * use KaririCode\EventLoop\Core\Cancellation\TimeoutCancellation;
 * use KaririCode\EventLoop\Exception\OperationTimedOutException;
 * use KaririCode\EventLoop\LoopDriver;
 *
 * $loop = new LoopDriver();
 * $timeout = new TimeoutCancellation($loop, 0.01);
 * $loop->delay(0.03, static fn () => null);
 * $loop->run();
 * try {
 *     $timeout->token->throwIfCancelled();
 * } catch (OperationTimedOutException $e) {
 *     $refused = $e->seconds;
 * }
 * assert(isset($refused));
 * assert($refused === 0.01);
 * ```
 *
 * References: KaririCode Specification 4.8.1 §8.4, E-047, E-073, E-074;
 * ADR-004 (Cooperative Cancellation System); ADR-008, ADR-013.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class OperationTimedOutException extends RuntimeException implements CancelledException
{
    /** The timeout, in seconds. */
    public private(set) float $seconds = 0.0;

    private function __construct(string $message)
    {
        parent::__construct(errorCode: EventLoopCode::TimedOut, message: $message);
    }

    public static function after(float $seconds): self
    {
        $failure = new self(sprintf('The operation was cancelled after %ss without finishing.', rtrim(rtrim(sprintf('%.3F', $seconds), '0'), '.')));
        $failure->seconds = $seconds;

        return $failure;
    }
}
