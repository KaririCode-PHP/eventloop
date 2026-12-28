<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Exception;

use KaririCode\Exception\RuntimeException;

/**
 * An operation stopped because its cancellation token was cancelled on
 * request.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-013): a kariricode/contract Runtime failure, code 2400
 * (EventLoopCode::Cancelled). Its private constructor fixes the code; each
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
 * use KaririCode\EventLoop\Core\Cancellation\CancellationSource;
 * use KaririCode\EventLoop\Exception\OperationCancelledException;
 *
 * $source = new CancellationSource();
 * $source->cancel('user closed the tab');
 * try {
 *     $source->token->throwIfCancelled();
 * } catch (OperationCancelledException $e) {
 *     $refused = $e->reason;
 * }
 * assert(isset($refused));
 * assert($refused === 'user closed the tab');
 * ```
 *
 * References: KaririCode Specification 4.8.1 §8.4, E-047, E-073, E-074;
 * ADR-004 (Cooperative Cancellation System); ADR-008, ADR-013.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class OperationCancelledException extends RuntimeException implements CancelledException
{
    /** The application's reason for the cancellation, empty when it gave none. */
    public private(set) string $reason = '';

    private function __construct(string $message)
    {
        parent::__construct(errorCode: EventLoopCode::Cancelled, message: $message);
    }

    public static function onRequest(string $cancellationReason): self
    {
        $failure = new self('The operation was cancelled.');
        $failure->reason = $cancellationReason;

        return $failure;
    }
}
