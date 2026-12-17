<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Core\Callback;

/**
 * One registered callback: its id, what triggers it, the callable and
 * whether it is enabled and referenced. The registry changes the two flags,
 * so it can count the callbacks that keep the loop alive; what a callback
 * watches (its time, stream or signal) stays with LoopDriver.
 *
 * Preconditions: built by CallbackRegistry::register(); the flags change
 * only through the registry (the mutators are internal).
 *
 * Thread-safety: belongs to one loop's registry.
 *
 * Side effects: the internal mutators change the flags.
 *
 * Example:
 *
 *     $entry = $registry->get($callbackId);
 *     [$entry->type, $entry->enabled, $entry->referenced];   // [CallbackType::Repeat, true, false]
 *
 * References: ADR-002 (Unified Callback Registry).
 *
 * @internal LoopDriver's bookkeeping; outside the semantic-versioning promise.
 *
 * @see https://wiki.php.net/rfc/asymmetric-visibility-v2
 *
 * @since 4.0.0
 */
final class CallbackEntry
{
    public private(set) bool $enabled = true;

    public private(set) bool $referenced = true;

    public function __construct(
        public readonly string $id,
        public readonly CallbackType $type,
        public readonly \Closure $callback,
    ) {}

    /** @internal Through CallbackRegistry only. */
    public function switchEnabled(bool $enabled): void
    {
        $this->enabled = $enabled;
    }

    /** @internal Through CallbackRegistry only. */
    public function switchReferenced(bool $referenced): void
    {
        $this->referenced = $referenced;
    }

    /** Whether the entry keeps the loop alive. */
    public function isActive(): bool
    {
        return $this->enabled && $this->referenced;
    }
}
