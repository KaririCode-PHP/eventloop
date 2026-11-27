<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Callback;

/**
 * Unified watcher descriptor for all event loop callback types.
 *
 * Every registered watcher (timer, stream, signal, defer) is wrapped
 * in a CallbackEntry. The CallbackRegistry manages these entries,
 * supporting enable/disable and reference/unreference operations
 * with O(1) lookup by string identifier.
 *
 * Preconditions: a record the registry owns: enabled and referenced change
 * only through the loop's enable()/disable() and reference()/unreference();
 * read it, and drop it once the callback is cancelled.
 *
 * Thread-safety: belongs to one loop's registry.
 *
 * References: ADR-002 (Unified Callback Registry).
 *
 * Example:
 *
 *     foreach ($loop->callbackRegistry->callbacks as $entry) {
 *         printf("%s %s %s\n", $entry->id, $entry->type->name, $entry->enabled ? 'enabled' : 'disabled');
 *     }
 *
 * @since 4.0.0
 */
final class CallbackEntry
{
    public bool $enabled = true;
    public bool $referenced = true;

    public function __construct(
        public readonly string $id,
        public readonly CallbackType $type,
        public readonly \Closure $callback,
        /** @var resource|string|int|float|null Context: stream resource, timer ID (delay/repeat), signal number */
        public readonly mixed $value = null,
    ) {}
}
