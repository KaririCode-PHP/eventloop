<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Exception;

use KaririCode\Contract\Exception\Configuration;

/**
 * Thrown when a stream resource passed to the event loop is
 * invalid, closed, or not configured for non-blocking I/O.
 *
 * @since 4.0.0
 */
final class InvalidStreamException extends EventLoopException implements Configuration
{
    private function __construct(string $message)
    {
        parent::__construct($message, 2200);
    }

    public static function invalid(
        string $reason = 'Stream is not a valid non-blocking resource',
    ): self {
        return new self($reason);
    }
}
