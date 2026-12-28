<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Core\Callback;

/**
 * What triggers a registered callback. The value prefixes the callback's
 * id ("delay_7"), so a log line or a misuse message names the kind of
 * callback.
 *
 * Preconditions: none.
 *
 * Thread-safety: enum cases are immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\EventLoop\Core\Callback\CallbackType;
 * use KaririCode\EventLoop\LoopDriver;
 *
 * $loop = new LoopDriver();
 * $id = $loop->delay(30.0, static fn () => null);
 *
 * assert(str_starts_with($id, CallbackType::Delay->value . '_'));
 * $loop->cancel($id);
 * ```
 *
 * References: ADR-001 (Composition-Based Loop Architecture); ADR-002
 * (Unified Callback Registry).
 *
 * @see https://github.com/revoltphp/event-loop
 *
 * @since 4.0.0
 *
 * @api
 */
enum CallbackType: string
{
    case Defer = 'defer';
    case Delay = 'delay';
    case Repeat = 'repeat';
    case Readable = 'readable';
    case Writable = 'writable';
    case Signal = 'signal';
}
