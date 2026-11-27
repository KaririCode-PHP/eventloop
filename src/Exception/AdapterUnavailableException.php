<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Exception;

use KaririCode\Contract\Exception\Configuration;

/**
 * Thrown when the requested event loop adapter (Swoole, select, UV)
 * is not available in the current PHP installation.
 *
 * @since 4.0.0
 */
final class AdapterUnavailableException extends EventLoopException implements Configuration
{
    private function __construct(string $message)
    {
        parent::__construct($message, 2400);
    }

    public static function unavailable(string $adapterName): self
    {
        return new self(
            "Event loop adapter '{$adapterName}' is not available. "
            . 'Check extension requirements.',
        );
    }
}
