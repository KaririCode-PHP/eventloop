<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Exception;

use KaririCode\Contract\Exception\Configuration;

/**
 * Thrown when an operation requires a running event loop,
 * but the loop has not been started or has already stopped.
 *
 * @since 4.0.0
 */
final class LoopNotRunningException extends EventLoopException implements Configuration
{
    private function __construct(string $message)
    {
        parent::__construct($message, 2000);
    }

    public static function notRunning(): self
    {
        return new self('Event loop is not running.');
    }
}
