<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Core\Cancellation;

use KaririCode\EventLoop\Exception\CancelledException;

/**
 * The read side of a cancellation: operations ask whether it was
 * cancelled, throw when it was, or subscribe to be told. Only its
 * CancellationSource (or a composite or timeout built on it) cancels it.
 *
 * Preconditions: listeners run synchronously, in subscription order, when
 * the token is cancelled — and at once when it already was; every listener
 * runs even if one throws, and the first throwable is rethrown afterwards.
 * onCancel() returns a subscription id: unsubscribe a listener that
 * outlives its operation, or a long-lived token keeps it for good.
 *
 * Thread-safety: one token can be watched by any number of operations on
 * one loop; it is cancelled once.
 *
 * Side effects: cancellation runs the listeners.
 *
 * Example:
 *
 * ```php
 * use KaririCode\EventLoop\Core\Cancellation\CancellationSource;
 *
 * $source = new CancellationSource();
 * $closed = [];
 * $source->token->onCancel(static function () use (&$closed): void {
 *     $closed[] = 'connection';
 * });
 * $done = $source->token->onCancel(static function () use (&$closed): void {
 *     $closed[] = 'upload';
 * });
 * $source->token->unsubscribe($done);   // the upload finished first
 * $source->cancel('shutting down');
 *
 * assert($closed === ['connection']);
 * ```
 *
 * References: ADR-004 (Cooperative Cancellation System); Microsoft,
 * "Cancellation in Managed Threads".
 *
 * @see https://learn.microsoft.com/en-us/dotnet/standard/threading/cancellation-in-managed-threads
 *
 * @since 4.0.0
 *
 * @api
 */
final class CancellationToken
{
    private ?CancelledException $reason = null;

    /** @var array<int, \Closure(CancelledException): mixed> */
    private array $listeners = [];

    private int $nextSubscription = 0;

    public function isCancelled(): bool
    {
        return $this->reason !== null;
    }

    /**
     * @throws CancelledException the one the token was cancelled with
     */
    public function throwIfCancelled(): void
    {
        if ($this->reason !== null) {
            throw $this->reason;
        }
    }

    /**
     * Run $listener when the token is cancelled, or now if it already is.
     *
     * @param callable(CancelledException): mixed $listener
     *
     * @return int Subscription id for unsubscribe()
     */
    public function onCancel(callable $listener): int
    {
        $subscription = ++$this->nextSubscription;

        if ($this->reason !== null) {
            $listener($this->reason);
        } else {
            $this->listeners[$subscription] = $listener(...);
        }

        return $subscription;
    }

    /** Drop a listener that has not run; an unknown id is ignored. */
    public function unsubscribe(int $subscription): void
    {
        unset($this->listeners[$subscription]);
    }

    /**
     * Cancel the token: the first call wins, later ones change nothing.
     *
     * @internal Called by CancellationSource, CompositeCancellation and TimeoutCancellation.
     */
    public function trigger(CancelledException $reason): void
    {
        if ($this->reason !== null) {
            return;
        }

        $this->reason = $reason;
        $listeners = $this->listeners;
        $this->listeners = [];
        $failure = null;

        foreach ($listeners as $listener) {
            try {
                $listener($reason);
            } catch (\Throwable $thrown) {
                $failure ??= $thrown;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }
}
