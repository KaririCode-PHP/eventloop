<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Exception;

use KaririCode\Exception\NotFoundException;

/**
 * No callback is registered under the id given to enable(), disable(),
 * reference() or unreference(): it was never registered, was cancelled, or
 * was a one-shot callback that already ran. cancel() ignores such an id
 * instead.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-013): a kariricode/contract NotFound failure, code 2050
 * (EventLoopCode::UnknownCallback), whose private constructor fixes the
 * code.
 *
 * Preconditions: built only by its named constructor; the message names
 * the rule, and the id is typed data, $callbackId (E-047).
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\EventLoop\Exception\UnknownCallbackException;
 * use KaririCode\EventLoop\LoopDriver;
 *
 * $loop = new LoopDriver();
 * $id = $loop->delay(0.0, static fn () => null);
 * $loop->run();   // the delay ran, so its id is gone
 * try {
 *     $loop->enable($id);
 * } catch (UnknownCallbackException $e) {
 *     $refused = $e->callbackId;
 * }
 * assert(isset($refused));
 * assert($refused === $id);
 * ```
 *
 * References: KaririCode Specification 4.8.1 §8.4, E-047, E-073, E-074;
 * ADR-002 (Unified Callback Registry); ADR-008, ADR-013.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class UnknownCallbackException extends NotFoundException
{
    /** The id given, as the loop issued it. */
    public private(set) string $callbackId = '';

    private function __construct(string $message)
    {
        parent::__construct(errorCode: EventLoopCode::UnknownCallback, message: $message);
    }

    public static function notRegistered(string $callbackId): self
    {
        $failure = new self('No callback is registered under that id.');
        $failure->callbackId = $callbackId;

        return $failure;
    }
}
