<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Exception;

use KaririCode\Contract\Exception\NotFound;

/**
 * Thrown when attempting to operate on a callback identifier
 * that does not exist in the callback registry.
 *
 * @since 4.0.0
 */
final class InvalidCallbackException extends EventLoopException implements NotFound
{
    private function __construct(string $message)
    {
        parent::__construct($message, 2050);
    }

    public static function notFound(string $callbackId): self
    {
        return new self("Callback '{$callbackId}' not found in the registry.");
    }
}
