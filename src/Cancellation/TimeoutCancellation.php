<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Cancellation;

use KaririCode\EventLoop\Contract\EventLoop;

/**
 * Cancellation source that auto-triggers after a timeout.
 *
 * Registers a timer on the event loop and cancels the token
 * when it fires. If the operation completes before the timeout,
 * call dispose() to cancel the timer and avoid leaks.
 *
 * Usage:
 *   $timeout = new TimeoutCancellation($loop, 5.0, 'Database query timed out');
 *   try {
 *       $result = fetchFromDb($timeout->token);
 *   } finally {
 *       $timeout->dispose();
 *   }
 *
 * Preconditions: $timeout is in seconds. dispose() it once the work finishes
 * (destruction does it too): until then its timer is referenced and keeps
 * run() from returning before the timeout fires.
 *
 * Thread-safety: bound to the loop it was created with.
 *
 * References: ADR-004 (Cooperative Cancellation System).
 *
 * @since 4.0.0
 */
final class TimeoutCancellation
{
    private readonly CancellationSource $source;
    private ?string $timerId;
    private bool $disposed = false;

    public function __construct(
        private readonly EventLoop $loop,
        float $timeout,
        string $reason = 'Operation timed out.',
    ) {
        $this->source = new CancellationSource();

        $this->timerId = $this->loop->addTimer($timeout, function () use ($reason): void {
            $this->source->cancel($reason);
        });
    }

    /**
     * Cancel the timeout timer (call when operation succeeds).
     */
    public function dispose(): void
    {
        if ($this->disposed) {
            return;
        }

        $this->disposed = true;

        if ($this->timerId !== null) {
            $this->loop->cancelTimer($this->timerId);
            $this->timerId = null;
        }
    }

    public function __destruct()
    {
        $this->dispose();
    }

    /** @psalm-suppress PropertyNotSetInConstructor virtual: computed by its get hook, nothing is stored */
    public CancellationToken $token {
        get => $this->source->token;
    }
}
