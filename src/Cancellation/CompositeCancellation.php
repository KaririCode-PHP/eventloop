<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Cancellation;

use KaririCode\EventLoop\Exception\EventLoopException;
use KaririCode\EventLoop\Exception\CancelledException;

/**
 * Composite cancellation: triggers when ANY source token fires.
 *
 * Combines multiple CancellationTokens into a single token.
 * Useful for "cancel on timeout OR user abort OR signal":
 *
 * Example:
 *
 *     use KaririCode\EventLoop\Cancellation\CancellationSource;
 *     use KaririCode\EventLoop\Cancellation\CompositeCancellation;
 *     use KaririCode\EventLoop\Cancellation\TimeoutCancellation;
 *
 *     $timeout = new TimeoutCancellation($loop, 30.0);
 *     $user = new CancellationSource();
 *     $combined = new CompositeCancellation($timeout->token, $user->token); // fires when either one does
 *     try {
 *         $result = doWork($combined->token);
 *     } finally {
 *         $timeout->dispose();
 *     }
 *
 * Neither Revolt nor ReactPHP provide this at the event loop layer.
 * Amp has it for Futures only; KaririCode makes it a general-purpose
 * primitive usable with any async operation.
 *
 * References: ADR-004 (Cooperative Cancellation System).
 *
 * @since 4.0.0
 */
final class CompositeCancellation
{
    public readonly CancellationToken $token;

    public function __construct(CancellationToken ...$tokens)
    {
        if (\count($tokens) < 2) {
            throw EventLoopException::invalidComposite(\count($tokens));
        }

        $this->token = new CancellationToken();

        foreach ($tokens as $sourceToken) {
            if ($sourceToken->isCancelled()) {
                $this->token->trigger(CancelledException::cancelled('Pre-cancelled source token.'));

                return;
            }

            $sourceToken->onCancel(function (CancelledException $reason): void {
                $this->token->trigger($reason);
            });
        }
    }

}
