<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Exception;

use KaririCode\Contract\Exception\Runtime;

/**
 * Thrown when an operation is cancelled via CancellationToken.
 *
 * References: ADR-004 (Cooperative Cancellation System).
 *
 * @since 4.0.0
 */
final class CancelledException extends EventLoopException implements Runtime
{
    private function __construct(string $message)
    {
        parent::__construct($message, 2060);
    }

    public static function cancelled(string $reason = 'Operation was cancelled.'): self
    {
        return new self($reason);
    }
}
