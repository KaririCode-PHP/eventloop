<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Core\Stream;

use KaririCode\EventLoop\Exception\InvalidStreamException;

/**
 * The stream callbacks of a loop: each one, under its callback id, watches
 * one stream for reading or for writing, and several may watch the same
 * stream. dispatch() runs the callbacks of the streams stream_select()
 * reported ready; a stream closed while watched is left out of the next
 * select and reported by closedKeys().
 *
 * Preconditions: a stream is an open stream resource when it is added, and
 * one that the adapter driving this watcher can wait for
 * (InvalidStreamException 2200 otherwise); keys are unique per watcher.
 *
 * Thread-safety: mutable state of one loop, used from its thread.
 *
 * Side effects: dispatch() runs callbacks.
 *
 * Example:
 *
 * ```php
 * use KaririCode\EventLoop\Core\Stream\StreamWatcher;
 *
 * $socket = fopen('php://memory', 'w+');
 * fwrite($socket, 'order 1042');
 * rewind($socket);
 * $read = '';
 * $watcher = new StreamWatcher();
 * $watcher->addRead($socket, 'readable_1', static function ($stream) use (&$read): void {
 *     $read = fread($stream, 8192);
 * });
 * $watcher->dispatch([$socket], []);   // what stream_select() reported ready
 *
 * assert($read === 'order 1042' && count($watcher) === 1);
 * $watcher->remove('readable_1');
 * ```
 *
 * References: ADR-001 (Composition-Based Loop Architecture); ADR-002
 * (Unified Callback Registry); PHP manual, stream_select().
 *
 * @see https://www.php.net/manual/en/function.stream-select.php
 *
 * @since 4.0.0
 *
 * @api
 */
final class StreamWatcher implements \Countable
{
    /** @var array<string, array{mixed, \Closure(mixed): mixed}> Read watchers by key */
    private array $readers = [];

    /** @var array<string, array{mixed, \Closure(mixed): mixed}> Write watchers by key */
    private array $writers = [];

    /** Whether the next dispatch() starts with the write callbacks, because a read callback threw in the last one */
    private bool $writersFirst = false;

    /** @var (\Closure(resource): bool)|null Whether the adapter can wait for a stream; without one, every open stream is accepted */
    private ?\Closure $watchable = null;

    /**
     * Refuse each stream added from now on that the adapter cannot wait for.
     *
     * @param \Closure(resource): bool $watchable
     *
     * @internal Called by NativeAdapter, for the limits of stream_select().
     */
    public function acceptOnly(\Closure $watchable): void
    {
        $this->watchable = $watchable;
    }

    /**
     * @param mixed                  $stream an open stream resource
     * @param callable(mixed): mixed $callback receives the stream
     */
    public function addRead($stream, string $key, callable $callback): void
    {
        $this->readers[$key] = [$this->accepted($stream), $callback(...)];
    }

    /**
     * @param mixed                  $stream an open stream resource
     * @param callable(mixed): mixed $callback receives the stream
     */
    public function addWrite($stream, string $key, callable $callback): void
    {
        $this->writers[$key] = [$this->accepted($stream), $callback(...)];
    }

    /** Stop the watcher under $key; an unknown key is ignored. */
    public function remove(string $key): void
    {
        unset($this->readers[$key], $this->writers[$key]);
    }

    /**
     * Run the callbacks of the streams reported ready, read callbacks first,
     * in the order they were added. An exception of a callback leaves
     * dispatch(); that callback then comes last and the other direction
     * first, so one that always throws does not keep the others waiting.
     *
     * @param array<array-key, resource> $readReady
     * @param array<array-key, resource> $writeReady
     */
    public function dispatch(array $readReady, array $writeReady): void
    {
        if ($this->writersFirst) {
            $this->writersFirst = false;
            $this->dispatchWriters($writeReady);
            $this->dispatchReaders($readReady);

            return;
        }

        $this->dispatchReaders($readReady);
        $this->dispatchWriters($writeReady);
    }

    /**
     * Keys whose stream was closed while watched.
     *
     * @return list<string>
     */
    public function closedKeys(): array
    {
        $closed = [];

        foreach ([$this->readers, $this->writers] as $watchers) {
            foreach ($watchers as $key => $watcher) {
                if (!\is_resource($watcher[0])) {
                    $closed[] = $key;
                }
            }
        }

        return $closed;
    }

    /**
     * Keys whose stream is open and can no longer be waited for.
     *
     * @return list<string>
     *
     * @internal Called by NativeAdapter after a wait that failed.
     */
    public function unwatchableKeys(): array
    {
        $lost = [];

        foreach ([$this->readers, $this->writers] as $watchers) {
            foreach ($watchers as $key => $watcher) {
                if (\is_resource($watcher[0]) && !$this->isWatchable($watcher[0])) {
                    $lost[] = $key;
                }
            }
        }

        return $lost;
    }

    public function hasStreams(): bool
    {
        return $this->readers !== [] || $this->writers !== [];
    }

    #[\Override]
    public function count(): int
    {
        return \count($this->readers) + \count($this->writers);
    }

    // ── Internal ─────────────────────────────────────────────────────────

    /**
     * @return resource
     */
    private function accepted(mixed $stream)
    {
        if (!\is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw InvalidStreamException::notAnOpenStream();
        }

        if (!$this->isWatchable($stream)) {
            throw InvalidStreamException::notSelectable();
        }

        return $stream;
    }

    /** @param resource $stream */
    private function isWatchable($stream): bool
    {
        return $this->watchable === null || ($this->watchable)($stream);
    }

    /** @param array<array-key, resource> $ready */
    private function dispatchReaders(array $ready): void
    {
        foreach (self::ready($this->readers, $ready) as $key) {
            $watcher = $this->readers[$key] ?? null;

            // A callback that ran before may have removed this watcher or closed its stream
            if ($watcher === null || !\is_resource($watcher[0])) {
                continue;
            }

            try {
                ($watcher[1])($watcher[0]);
            } catch (\Throwable $error) {
                $this->readers = self::withLast($this->readers, $key);
                $this->writersFirst = true;

                throw $error;
            }
        }
    }

    /** @param array<array-key, resource> $ready */
    private function dispatchWriters(array $ready): void
    {
        foreach (self::ready($this->writers, $ready) as $key) {
            $watcher = $this->writers[$key] ?? null;

            if ($watcher === null || !\is_resource($watcher[0])) {
                continue;
            }

            try {
                ($watcher[1])($watcher[0]);
            } catch (\Throwable $error) {
                $this->writers = self::withLast($this->writers, $key);

                throw $error;
            }
        }
    }

    /**
     * The watchers with the one under $key at the end, unless its callback removed it.
     *
     * @param array<string, array{mixed, \Closure(mixed): mixed}> $watchers
     *
     * @return array<string, array{mixed, \Closure(mixed): mixed}>
     */
    private static function withLast(array $watchers, string $key): array
    {
        $watcher = $watchers[$key] ?? null;
        unset($watchers[$key]);

        return $watcher === null ? $watchers : [...$watchers, $key => $watcher];
    }

    /**
     * Keys of the watchers whose stream is among the ready ones, in the order of the watchers.
     *
     * @param array<string, array{mixed, \Closure(mixed): mixed}> $watchers
     * @param array<array-key, resource>                             $ready
     *
     * @return list<string>
     */
    private static function ready(array $watchers, array $ready): array
    {
        $readyIds = [];

        foreach ($ready as $stream) {
            $readyIds[(int) $stream] = true;
        }

        $keys = [];

        foreach ($watchers as $key => $watcher) {
            if (\is_resource($watcher[0]) && isset($readyIds[(int) $watcher[0]])) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * The open streams watched for reading, each once.
     *
     * @var array<int, resource>
     *
     * @psalm-suppress PropertyNotSetInConstructor Psalm takes a property with only a get hook for a stored one (E-077)
     */
    public array $readStreams {
        get => self::openStreams($this->readers);
    }

    /**
     * The open streams watched for writing, each once.
     *
     * @var array<int, resource>
     *
     * @psalm-suppress PropertyNotSetInConstructor Psalm takes a property with only a get hook for a stored one (E-077)
     */
    public array $writeStreams {
        get => self::openStreams($this->writers);
    }

    /**
     * @param array<string, array{mixed, \Closure(mixed): mixed}> $watchers
     *
     * @return array<int, resource>
     */
    private static function openStreams(array $watchers): array
    {
        $streams = [];

        foreach ($watchers as $watcher) {
            if (\is_resource($watcher[0])) {
                $streams[(int) $watcher[0]] = $watcher[0];
            }
        }

        return $streams;
    }
}
