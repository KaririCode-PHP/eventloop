<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * onReadable() or onWritable() was given something that is not an open
 * stream resource (a closed stream, another kind of resource, no resource
 * at all) or a stream that stream_select() cannot watch: one without a
 * descriptor, such as php://memory, or with one numbered PHP_FD_SETSIZE or
 * above (1024 on most builds). The refused stream is not watched and the
 * others still are, so a server closes that one connection and goes on.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-013): a kariricode/contract Configuration failure, code 2200
 * (EventLoopCode::InvalidStream), whose private constructor fixes the
 * code.
 *
 * Preconditions: built only by its named constructor.
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\EventLoop\Exception\EventLoopCode;
 * use KaririCode\EventLoop\Exception\InvalidStreamException;
 * use KaririCode\EventLoop\LoopDriver;
 *
 * $loop = new LoopDriver();
 * $socket = fopen('php://memory', 'r');
 * fclose($socket);
 * try {
 *     $loop->onReadable($socket, static fn () => null);
 * } catch (InvalidStreamException $e) {
 *     $refused = $e->errorCode;
 * }
 * assert(isset($refused));
 * assert($refused === EventLoopCode::InvalidStream);
 * ```
 *
 * References: KaririCode Specification 4.8.1 §8.4, E-073; PHP manual,
 * stream_select(); ADR-008, ADR-013.
 *
 * @see https://www.php.net/manual/en/function.stream-select.php
 *
 * @api
 */
final class InvalidStreamException extends ConfigurationException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: EventLoopCode::InvalidStream, message: $message);
    }

    public static function notAnOpenStream(): self
    {
        return new self('The value is not an open stream resource.');
    }

    public static function notSelectable(): self
    {
        return new self('stream_select() cannot watch the stream: it has no descriptor, or one numbered PHP_FD_SETSIZE or above.');
    }
}
