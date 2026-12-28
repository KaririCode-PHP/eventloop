<?php

declare(strict_types=1);

namespace KaririCode\EventLoop;

/**
 * Builds the loop a composition root binds to the EventLoop contract: a
 * LoopDriver on the native adapter. A container binding to
 * LoopFactory::create() keeps the choice of driver in one place.
 *
 * Preconditions: none; each call returns a new loop, never a shared one
 * (ADR-007).
 *
 * Thread-safety: stateless.
 *
 * Side effects: none until the loop runs.
 *
 * Example:
 *
 * ```php
 * use KaririCode\EventLoop\LoopFactory;
 *
 * $loop = LoopFactory::create();
 * $ready = false;
 * $loop->defer(static function () use (&$ready): void {
 *     $ready = true;
 * });
 * $loop->run();
 *
 * assert($ready);
 * ```
 *
 * References: ADR-007 (No Process-Wide Loop); ADR-010 (The Native Adapter
 * Only).
 *
 * @see https://github.com/revoltphp/event-loop
 *
 * @since 4.0.0
 *
 * @api
 */
final class LoopFactory
{
    public static function create(): LoopDriver
    {
        return new LoopDriver();
    }
}
