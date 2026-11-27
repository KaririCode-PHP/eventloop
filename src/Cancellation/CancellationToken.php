<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Cancellation;

use KaririCode\EventLoop\Exception\CancelledException;

/**
 * Cooperative cancellation token for async operations.
 *
 * Propagates cancellation requests through operation chains.
 * The token is read-only; only the CancellationSource can trigger it.
 *
 * This goes BEYOND what Revolt offers at the event loop layer.
 * Amp has cancellation at the Future level, but not integrated
 * into the core loop primitives. KaririCode provides it natively:
 *
 * Preconditions: listeners added with onCancel() run synchronously, in
 * order, when the source cancels — and at once if the token is already
 * cancelled; throwIfCancelled() throws the CancelledException it was
 * cancelled with.
 *
 * Thread-safety: one token can be watched by any number of operations on one
 * loop; it is cancelled once.
 *
 * Example:
 *
 *     use KaririCode\EventLoop\Cancellation\CancellationSource;
 *
 *     $source = new CancellationSource();
 *     $loop->delay(5.0, static fn () => $source->cancel());
 *     // Any operation can check the token, or be told when it fires:
 *     $source->token->onCancel(static fn () => $connection->close());
 *     $result = $suspension->suspend();
 *     $source->token->throwIfCancelled(); // CancelledException once cancelled
 *
 * References: ADR-004 (Cooperative Cancellation System).
 *
 * @since 4.0.0
 */
final class CancellationToken
{
    private bool $cancelled = false;
    private ?CancelledException $reason = null;

    /** @var list<\Closure(CancelledException): void> */
    private array $listeners = [];

    /**
     * Whether cancellation has been requested.
     */
    public function isCancelled(): bool
    {
        return $this->cancelled;
    }

    /**
     * Throws CancelledException if cancellation has been requested.
     */
    public function throwIfCancelled(): void
    {
        if ($this->cancelled) {
            throw $this->reason ?? CancelledException::cancelled();
        }
    }

    /**
     * Register a listener invoked when cancellation occurs.
     * If already cancelled, the listener fires immediately.
     *
     * @param callable(CancelledException): void $listener
     */
    public function onCancel(callable $listener): void
    {
        if ($this->cancelled) {
            $listener($this->reason ?? CancelledException::cancelled());

            return;
        }

        $this->listeners[] = $listener(...);
    }

    // ── Internal (called by CancellationSource) ──────────────────────────

    /** @internal */
    public function trigger(?CancelledException $reason = null): void
    {
        if ($this->cancelled) {
            return;
        }

        $this->cancelled = true;
        $reason ??= CancelledException::cancelled();
        $this->reason = $reason;

        foreach ($this->listeners as $listener) {
            $listener($reason);
        }

        $this->listeners = [];
    }
}
