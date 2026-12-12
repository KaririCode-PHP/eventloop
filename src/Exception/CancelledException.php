<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Exception;

use KaririCode\Exception\RuntimeException;

/**
 * An operation stopped because its cancellation token was cancelled: on
 * request (cancelled(), with the application's reason when it gave one) or
 * because a TimeoutCancellation ran out (timedOut()).
 *
 * ARFA 1.3: P5. Spec V4.3.3: final, a kariricode/contract Runtime failure,
 * built by named constructors.
 *
 * Preconditions: the reason is the application's own text, never client
 * input; it is quoted, not interpreted.
 *
 * Thread-safety: an exception belongs to the call that threw it; one
 * instance is shared by every listener of the token it cancelled.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $source->cancel('user closed the tab');
 *     $source->token->throwIfCancelled();   // CancelledException 2400
 *
 * References: KaririCode Spec V4.3.3 §8.4; ADR-004 (Cooperative
 * Cancellation System); ADR-008.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class CancelledException extends RuntimeException
{
    public static function cancelled(string $reason = ''): self
    {
        return new self(EventLoopCode::Cancelled, $reason === '' ? 'The operation was cancelled.' : 'The operation was cancelled: ' . self::quote($reason) . '.');
    }

    public static function timedOut(float $seconds): self
    {
        return new self(EventLoopCode::TimedOut, sprintf('The operation was cancelled after %ss without finishing.', rtrim(rtrim(sprintf('%.3F', $seconds), '0'), '.')));
    }
}
