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
 * ARFA 1.3: P5. Spec V4.3.3: final, a kariricode/contract NotFound failure,
 * built by a named constructor.
 *
 * Preconditions: the id is the loop's own (type and counter), never client
 * input.
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $id = $loop->delay(0.0, static fn () => null);
 *     $loop->run();
 *     $loop->enable($id);   // UnknownCallbackException 2050: the delay already ran
 *
 * References: KaririCode Spec V4.3.3 §8.4; ADR-002 (Unified Callback
 * Registry); ADR-008.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class UnknownCallbackException extends NotFoundException
{
    public static function notRegistered(string $callbackId): self
    {
        return new self(EventLoopCode::UnknownCallback, sprintf('No callback is registered under %s.', self::quote($callbackId)));
    }
}
