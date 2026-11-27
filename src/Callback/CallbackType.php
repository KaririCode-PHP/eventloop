<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Callback;

/**
 * Classifies event loop watchers by their trigger mechanism.
 *
 * Every registered callback (timer, stream, signal, defer, microtask)
 * receives a unified string identifier and is tracked through the
 * CallbackRegistry using this type discriminator.
 *
 * References: ADR-001 (Composition-Based Loop Architecture); ADR-002
 * (Unified Callback Registry).
 *
 * @since 4.0.0
 */
enum CallbackType: string
{
    case Defer = 'defer';
    case Delay = 'delay';
    case Repeat = 'repeat';
    case Readable = 'readable';
    case Writable = 'writable';
    case Signal = 'signal';
    case Microtask = 'microtask';
}
