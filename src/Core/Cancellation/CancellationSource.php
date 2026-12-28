<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Core\Cancellation;

use KaririCode\EventLoop\Exception\OperationCancelledException;

/**
 * The write side of a cancellation: whoever holds the source cancels, and
 * the operations it started watch only its token.
 *
 * Preconditions: the reason is the application's own text, quoted in the
 * CancelledException (2400), never client input; only the first cancel()
 * counts.
 *
 * Thread-safety: one source per operation tree, on one loop.
 *
 * Side effects: cancel() runs the token's listeners.
 *
 * Example:
 *
 * ```php
 * use KaririCode\EventLoop\Core\Cancellation\CancellationSource;
 * use KaririCode\EventLoop\LoopDriver;
 *
 * $loop = new LoopDriver();
 * $source = new CancellationSource();
 * $loop->delay(0.01, static fn () => $source->cancel('the download took too long'));
 * $loop->run();
 *
 * assert($source->isCancelled() && $source->token->isCancelled());
 * ```
 *
 * References: ADR-004 (Cooperative Cancellation System); ADR-008
 * (Exceptions and the EL Code Block).
 *
 * @see https://learn.microsoft.com/en-us/dotnet/standard/threading/cancellation-in-managed-threads
 *
 * @since 4.0.0
 *
 * @api
 */
final readonly class CancellationSource
{
    public CancellationToken $token;

    public function __construct()
    {
        $this->token = new CancellationToken();
    }

    /** Cancel the token, with the application's reason when given. */
    public function cancel(string $reason = ''): void
    {
        $this->token->trigger(OperationCancelledException::onRequest($reason));
    }

    public function isCancelled(): bool
    {
        return $this->token->isCancelled();
    }
}
