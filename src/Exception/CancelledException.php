<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Exception;

use KaririCode\Exception\ErrorCode;
use Throwable;

/**
 * An operation stopped because its cancellation token was cancelled
 * (2400-2401): on request, or because a TimeoutCancellation ran out. One
 * instance is shared by every listener of the token it cancelled.
 *
 * Implemented by the final Runtime failures OperationCancelledException,
 * OperationTimedOutException. Since 6.0.0 it is an interface: each failure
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
 * use KaririCode\EventLoop\Core\Cancellation\CancellationSource;
 * use KaririCode\EventLoop\Exception\CancelledException;
 * use KaririCode\EventLoop\Exception\EventLoopCode;
 *
 * $source = new CancellationSource();
 * $source->cancel('order withdrawn');
 * try {
 *     $source->token->throwIfCancelled();
 * } catch (CancelledException $e) {
 *     $refused = $e->errorCode;
 * }
 * assert(isset($refused));
 * assert($refused === EventLoopCode::Cancelled);
 * ```
 *
 * References: KaririCode Specification 4.8.1 §8.4; ADR-004 (Cooperative
 * Cancellation System); ADR-008, ADR-013.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
interface CancelledException extends Throwable
{
    public ErrorCode $errorCode { get; }
}
