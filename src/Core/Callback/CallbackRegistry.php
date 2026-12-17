<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Core\Callback;

use KaririCode\EventLoop\Exception\UnknownCallbackException;

/**
 * Every callback a loop holds, under one id scheme ("delay_7",
 * "readable_8"), with its enabled and referenced flags, so one set of
 * operations — cancel, disable, enable, reference, unreference — serves
 * timers, streams, signals and deferred callbacks alike. It counts the
 * entries that are both enabled and referenced, which is how LoopDriver
 * decides that run() is done.
 *
 * Preconditions: ids are unique within one registry; get(), enable(),
 * disable(), reference() and unreference() throw UnknownCallbackException
 * (2050) for an unknown id, remove() ignores one.
 *
 * Thread-safety: one registry per loop, used from its thread.
 *
 * Side effects: none beyond its own entries.
 *
 * Example:
 *
 *     use KaririCode\EventLoop\Core\Callback\CallbackRegistry;
 *     use KaririCode\EventLoop\Core\Callback\CallbackType;
 *
 *     $registry = new CallbackRegistry();
 *     $entry = $registry->register(CallbackType::Repeat, static fn () => null);
 *     $registry->unreference($entry->id);
 *     $registry->hasActiveWork();   // false: an unreferenced callback does not keep the loop alive
 *
 * References: ADR-001 (Composition-Based Loop Architecture); ADR-002
 * (Unified Callback Registry).
 *
 * @internal LoopDriver's bookkeeping; outside the semantic-versioning promise.
 *
 * @see https://github.com/revoltphp/event-loop
 *
 * @since 4.0.0
 */
final class CallbackRegistry implements \Countable
{
    /** @var array<string, CallbackEntry> */
    private array $entries = [];

    private int $idCounter = 0;

    /** Entries that are enabled and referenced. */
    private int $active = 0;

    public function register(CallbackType $type, callable $callback): CallbackEntry
    {
        $id = $type->value . '_' . ++$this->idCounter;
        $entry = new CallbackEntry(id: $id, type: $type, callback: $callback(...));
        $this->entries[$id] = $entry;
        ++$this->active;

        return $entry;
    }

    /** Remove an entry for good; an unknown id is ignored. */
    public function remove(string $callbackId): void
    {
        if (isset($this->entries[$callbackId])) {
            $this->active -= $this->entries[$callbackId]->isActive() ? 1 : 0;
            unset($this->entries[$callbackId]);
        }
    }

    public function enable(string $callbackId): void
    {
        $this->change($callbackId, static fn(CallbackEntry $entry) => $entry->switchEnabled(true));
    }

    public function disable(string $callbackId): void
    {
        $this->change($callbackId, static fn(CallbackEntry $entry) => $entry->switchEnabled(false));
    }

    public function reference(string $callbackId): void
    {
        $this->change($callbackId, static fn(CallbackEntry $entry) => $entry->switchReferenced(true));
    }

    public function unreference(string $callbackId): void
    {
        $this->change($callbackId, static fn(CallbackEntry $entry) => $entry->switchReferenced(false));
    }

    public function has(string $callbackId): bool
    {
        return isset($this->entries[$callbackId]);
    }

    public function get(string $callbackId): CallbackEntry
    {
        return $this->entries[$callbackId] ?? throw UnknownCallbackException::notRegistered($callbackId);
    }

    /** Whether any entry is both enabled and referenced. */
    public function hasActiveWork(): bool
    {
        return $this->active > 0;
    }

    /** Every entry, whatever its flags. */
    #[\Override]
    public function count(): int
    {
        return \count($this->entries);
    }

    /** @param \Closure(CallbackEntry): void $change */
    private function change(string $callbackId, \Closure $change): void
    {
        $entry = $this->get($callbackId);
        $wasActive = $entry->isActive();
        $change($entry);
        $this->active += ($entry->isActive() ? 1 : 0) - ($wasActive ? 1 : 0);
    }
}
