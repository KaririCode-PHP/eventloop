<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Cancellation;

use KaririCode\EventLoop\Exception\CancelledException;

/**
 * Write side of the cancellation system.
 *
 * The source owns the token and is the only object that can
 * trigger cancellation. Consumers receive only the read-only
 * CancellationToken.
 *
 * Splits writing from reading: the source cancels, and operations watch the token.
 *
 * References: ADR-004 (Cooperative Cancellation System).
 *
 * Example:
 *
 *     use KaririCode\EventLoop\Cancellation\CancellationSource;
 *
 *     $source = new CancellationSource();
 *     $loop->delay(5.0, static fn () => $source->cancel('took too long'));
 *     startDownload($source->token); // the operation watches the token, never the source
 *
 * @since 4.0.0
 */
final class CancellationSource
{
    public readonly CancellationToken $token;

    public function __construct()
    {
        $this->token = new CancellationToken();
    }

    /**
     * Request cancellation with an optional reason.
     */
    public function cancel(?string $reason = null): void
    {
        $exception = $reason !== null
            ? CancelledException::cancelled($reason)
            : null;

        $this->token->trigger($exception);
    }

    public function isCancelled(): bool
    {
        return $this->token->isCancelled();
    }
}
