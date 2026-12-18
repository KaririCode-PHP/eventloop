<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Core\Cancellation;

use KaririCode\EventLoop\Exception\CompositeTooSmallException;

/**
 * One token cancelled as soon as any of its source tokens is, with that
 * token's reason — "cancel on timeout or user abort or shutdown".
 *
 * Preconditions: at least two tokens (LoopMisuseException 2450 otherwise).
 * It subscribes to every source token: call dispose() when the operation
 * ends, or a long-lived source (a shutdown token) keeps a listener for each
 * composite ever built on it.
 *
 * Thread-safety: one composite per operation, on one loop.
 *
 * Side effects: subscribes to the source tokens; dispose() unsubscribes.
 *
 * Example:
 *
 *     use KaririCode\EventLoop\Core\Cancellation\CompositeCancellation;
 *     use KaririCode\EventLoop\Core\Cancellation\TimeoutCancellation;
 *
 *     $timeout = new TimeoutCancellation($loop, 30.0);
 *     $combined = new CompositeCancellation($timeout->token, $shutdown->token);
 *     try {
 *         $result = $worker->run($combined->token);
 *     } finally {
 *         $combined->dispose();
 *         $timeout->dispose();
 *     }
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
final class CompositeCancellation
{
    public readonly CancellationToken $token;

    /** @var list<array{CancellationToken, int}> Source token and subscription */
    private array $subscriptions = [];

    public function __construct(CancellationToken ...$tokens)
    {
        if (\count($tokens) < 2) {
            throw CompositeTooSmallException::fewerThanTwo(\count($tokens));
        }

        $this->token = new CancellationToken();

        foreach ($tokens as $source) {
            $this->subscriptions[] = [$source, $source->onCancel($this->token->trigger(...))];
        }
    }

    /** Stop watching the source tokens. */
    public function dispose(): void
    {
        foreach ($this->subscriptions as [$source, $subscription]) {
            $source->unsubscribe($subscription);
        }

        $this->subscriptions = [];
    }
}
