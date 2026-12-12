<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * onReadable() or onWritable() was given something that is not an open
 * stream resource: a closed stream, another kind of resource, or no
 * resource at all.
 *
 * ARFA 1.3: P5. Spec V4.3.3: final, a kariricode/contract Configuration
 * failure, built by a named constructor.
 *
 * Preconditions: none.
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     fclose($socket);
 *     $loop->onReadable($socket, $read);   // InvalidStreamException 2200
 *
 * References: KaririCode Spec V4.3.3 §8.4; PHP manual, stream_select();
 * ADR-008.
 *
 * @see https://www.php.net/manual/en/function.stream-select.php
 *
 * @api
 */
final class InvalidStreamException extends ConfigurationException
{
    public static function notAnOpenStream(): self
    {
        return new self(EventLoopCode::InvalidStream, 'The value is not an open stream resource.');
    }
}
