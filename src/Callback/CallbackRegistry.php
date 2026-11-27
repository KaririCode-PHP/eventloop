<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Callback;

use KaririCode\EventLoop\Exception\InvalidCallbackException;

/**
 * Centralized registry for all event loop watchers.
 *
 * Every watcher (timer, stream, signal, defer, microtask) receives
 * a unique string identifier and is tracked here. Supports:
 *   - enable/disable (pause without removal)
 *   - reference/unreference (unreferenced callbacks don't keep the loop alive)
 *   - cancel (permanent removal)
 *   - type-safe lookup by CallbackType
 *
 * This is the core primitive that neither ReactPHP nor Revolt
 * expose as a first-class composable object — they embed it
 * inside the driver. Extracting it enables testing, decoration,
 * and cross-adapter portability.
 *
 * Preconditions: ids are unique within one registry; enable(), disable(),
 * reference() and unreference() throw InvalidCallbackException (NotFound)
 * for an unknown id, while cancel() of an unknown or already cancelled id
 * does nothing.
 *
 * Thread-safety: one registry per loop.
 *
 * References: ADR-001 (Composition-Based Loop Architecture); ADR-002
 * (Unified Callback Registry).
 *
 * Example:
 *
 *     $registry = $loop->callbackRegistry;
 *     printf("%d callbacks registered\n", count($registry));
 *     $registry->disable($callbackId); // the loop skips it until enable()
 *
 * @since 4.0.0
 */
final class CallbackRegistry implements \Countable
{
    /** @var array<string, CallbackEntry> */
    public private(set) array $callbacks = [];

    private int $idCounter = 0;

    /**
     * Register a new callback entry.
     *
     * @param resource|string|int|float|null $value stream, timer ID (delay/repeat) or signal number
     */
    public function register(CallbackType $type, callable $callback, mixed $value = null): CallbackEntry
    {
        $id = $type->value . '_' . ++$this->idCounter;

        $entry = new CallbackEntry(
            id: $id,
            type: $type,
            callback: $callback(...),
            value: $value,
        );

        $this->callbacks[$id] = $entry;

        return $entry;
    }

    /**
     * Permanently remove a callback.
     */
    public function cancel(string $callbackId): void
    {
        unset($this->callbacks[$callbackId]);
    }

    /**
     * Temporarily disable a callback (it remains registered).
     */
    public function disable(string $callbackId): void
    {
        $this->get($callbackId)->enabled = false;
    }

    /**
     * Re-enable a previously disabled callback.
     */
    public function enable(string $callbackId): void
    {
        $this->get($callbackId)->enabled = true;
    }

    /**
     * Mark a callback as unreferenced (doesn't keep loop alive).
     */
    public function unreference(string $callbackId): void
    {
        $this->get($callbackId)->referenced = false;
    }

    /**
     * Mark a callback as referenced (keeps loop alive).
     */
    public function reference(string $callbackId): void
    {
        $this->get($callbackId)->referenced = true;
    }

    public function isEnabled(string $callbackId): bool
    {
        return $this->has($callbackId) && $this->callbacks[$callbackId]->enabled;
    }

    public function isReferenced(string $callbackId): bool
    {
        return $this->has($callbackId) && $this->callbacks[$callbackId]->referenced;
    }

    public function has(string $callbackId): bool
    {
        return isset($this->callbacks[$callbackId]);
    }

    public function get(string $callbackId): CallbackEntry
    {
        return $this->callbacks[$callbackId]
            ?? throw InvalidCallbackException::notFound($callbackId);
    }

    /**
     * All callback IDs of a given type.
     *
     * @return list<string>
     */
    public function idsByType(CallbackType $type): array
    {
        $ids = [];

        foreach ($this->callbacks as $id => $entry) {
            if ($entry->type === $type) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Whether any referenced + enabled callbacks exist.
     */
    public function hasActiveWork(): bool
    {
        foreach ($this->callbacks as $entry) {
            if ($entry->enabled && $entry->referenced) {
                return true;
            }
        }

        return false;
    }

    /**
     * Count of all registered callbacks (regardless of state).
     */
    #[\Override]
    public function count(): int
    {
        return \count($this->callbacks);
    }

}
