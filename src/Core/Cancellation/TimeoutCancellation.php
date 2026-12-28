<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Core\Cancellation;

use KaririCode\EventLoop\Contract\EventLoop;
use KaririCode\EventLoop\Exception\OperationTimedOutException;

/**
 * A token cancelled by a timer: after $timeout seconds it is cancelled
 * with OperationTimedOutException::after() (2401), unless dispose() came first.
 * The timer is unreferenced, so a pending timeout never keeps run() alive
 * on its own.
 *
 * Preconditions: $timeout is a finite number of seconds, 0 or more
 * (LoopMisuseException 2100 otherwise); call dispose() when the operation
 * finishes, or the timer stays registered until it fires.
 *
 * Thread-safety: bound to the loop it was built with.
 *
 * Side effects: registers an unreferenced timer on the loop; dispose()
 * cancels it; firing cancels the token and runs its listeners.
 *
 * Example:
 *
 * ```php
 * use KaririCode\EventLoop\Core\Cancellation\TimeoutCancellation;
 * use KaririCode\EventLoop\LoopDriver;
 *
 * $loop = new LoopDriver();
 * $timeout = new TimeoutCancellation($loop, 0.01);
 * $loop->delay(0.03, static fn () => null);   // the work; the timeout alone does not keep run() alive
 * $loop->run();
 *
 * assert($timeout->token->isCancelled());
 * $timeout->dispose();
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
final class TimeoutCancellation
{
    public readonly CancellationToken $token;

    private ?string $timerId;

    public function __construct(
        private readonly EventLoop $loop,
        float $timeout,
    ) {
        $token = new CancellationToken();
        $this->token = $token;
        $this->timerId = $loop->delay($timeout, function () use ($token, $timeout): void {
            $this->timerId = null;
            $token->trigger(OperationTimedOutException::after($timeout));
        });
        $loop->unreference($this->timerId);
    }

    /** Cancel the timer; the token stays as it is. Repeated calls do nothing. */
    public function dispose(): void
    {
        if ($this->timerId !== null) {
            $this->loop->cancel($this->timerId);
            $this->timerId = null;
        }
    }
}
