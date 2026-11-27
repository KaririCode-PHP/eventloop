<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Stream;

use KaririCode\EventLoop\Exception\InvalidStreamException;

/**
 * Stream I/O watcher registry.
 *
 * Tracks which stream resources are being watched for readability
 * and/or writability, and dispatches callbacks when I/O is ready.
 *
 * The actual I/O polling (stream_select, Swoole Event) is performed
 * by the adapter; this class manages the callback registry.
 *
 * Preconditions: one read and one write callback per stream: adding another
 * replaces the previous one. Watch only open stream resources (the loop
 * rejects anything else with InvalidStreamException), and remove them before
 * closing.
 *
 * Thread-safety: one watcher per loop.
 *
 * References: ADR-001 (Composition-Based Loop Architecture); ADR-002
 * (Unified Callback Registry).
 *
 * Example:
 *
 *     use KaririCode\EventLoop\Stream\StreamWatcher;
 *
 *     // Adapters own one; the loop's onReadable() and onWritable() go through it
 *     $streams = new StreamWatcher();
 *     $streams->addRead($socket, static fn () => handle(fread($socket, 8192)));
 *     $watched = $streams->readStreams; // what an adapter hands to stream_select()
 *
 * @since 4.0.0
 */
final class StreamWatcher implements \Countable
{
    /** @var array<int, callable> Read callbacks keyed by stream id. */
    private array $readCallbacks = [];

    /** @var array<int, resource> Read streams keyed by stream id. */
    private array $readers = [];

    /** @var array<int, callable> Write callbacks keyed by stream id. */
    private array $writeCallbacks = [];

    /** @var array<int, resource> Write streams keyed by stream id. */
    private array $writers = [];

    /**
     * @param resource $stream
     */
    public function addRead($stream, callable $callback): void
    {
        self::assertValidStream($stream);
        $id = self::streamId($stream);
        $this->readers[$id] = $stream;
        $this->readCallbacks[$id] = $callback;
    }

    /**
     * @param resource $stream
     */
    public function addWrite($stream, callable $callback): void
    {
        self::assertValidStream($stream);
        $id = self::streamId($stream);
        $this->writers[$id] = $stream;
        $this->writeCallbacks[$id] = $callback;
    }

    /**
     * @param resource $stream
     */
    public function removeRead($stream): void
    {
        $id = self::streamId($stream);
        unset($this->readers[$id], $this->readCallbacks[$id]);
    }

    /**
     * @param resource $stream
     */
    public function removeWrite($stream): void
    {
        $id = self::streamId($stream);
        unset($this->writers[$id], $this->writeCallbacks[$id]);
    }

    /**
     * Dispatch callbacks for ready streams.
     *
     * @param resource[] $readReady  Streams ready for reading
     * @param resource[] $writeReady Streams ready for writing
     *
     * @return int Number of callbacks dispatched
     */
    public function dispatch(array $readReady, array $writeReady): int
    {
        $dispatched = 0;

        foreach ($readReady as $stream) {
            $id = self::streamId($stream);

            if (isset($this->readCallbacks[$id])) {
                ($this->readCallbacks[$id])($stream);
                ++$dispatched;
            }
        }

        foreach ($writeReady as $stream) {
            $id = self::streamId($stream);

            if (isset($this->writeCallbacks[$id])) {
                ($this->writeCallbacks[$id])($stream);
                ++$dispatched;
            }
        }

        return $dispatched;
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
     * @param resource $stream
     */
    private static function assertValidStream($stream): void
    {
        if (!\is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw InvalidStreamException::invalid();
        }
    }

    /**
     * @param resource $stream
     */
    private static function streamId($stream): int
    {
        return (int) $stream;
    }

    /**
     * @var list<resource>
     *
     * @psalm-suppress PropertyNotSetInConstructor virtual: computed by its get hook, nothing is stored
     */
    public array $readStreams {
        get => array_values($this->readers);
    }

    /**
     * @var list<resource>
     *
     * @psalm-suppress PropertyNotSetInConstructor virtual: computed by its get hook, nothing is stored
     */
    public array $writeStreams {
        get => array_values($this->writers);
    }
}
