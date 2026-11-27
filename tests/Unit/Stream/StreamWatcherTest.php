<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Unit\Stream;

use KaririCode\EventLoop\Exception\InvalidStreamException;
use KaririCode\EventLoop\Stream\StreamWatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(StreamWatcher::class)]
final class StreamWatcherTest extends TestCase
{
    private StreamWatcher $watcher;

    /** @var resource[] Streams to close in tearDown */
    private array $streams = [];

    protected function setUp(): void
    {
        $this->watcher = new StreamWatcher();
    }

    protected function tearDown(): void
    {
        foreach ($this->streams as $stream) {
            if (\is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    public function testEmptyWatcherHasNoStreams(): void
    {
        self::assertFalse($this->watcher->hasStreams());
        self::assertSame(0, $this->watcher->count());
        self::assertSame([], $this->watcher->readStreams);
        self::assertSame([], $this->watcher->writeStreams);
    }

    public function testAddReadStreamRegistersCallback(): void
    {
        $stream = $this->createStream();
        $this->watcher->addRead($stream, static fn() => null);

        self::assertTrue($this->watcher->hasStreams());
        self::assertSame(1, $this->watcher->count());
        self::assertCount(1, $this->watcher->readStreams);
        self::assertSame([], $this->watcher->writeStreams);
    }

    public function testAddWriteStreamRegistersCallback(): void
    {
        $stream = $this->createStream();
        $this->watcher->addWrite($stream, static fn() => null);

        self::assertTrue($this->watcher->hasStreams());
        self::assertSame(1, $this->watcher->count());
        self::assertSame([], $this->watcher->readStreams);
        self::assertCount(1, $this->watcher->writeStreams);
    }

    public function testRemoveReadStreamUnregisters(): void
    {
        $stream = $this->createStream();
        $this->watcher->addRead($stream, static fn() => null);
        $this->watcher->removeRead($stream);

        self::assertFalse($this->watcher->hasStreams());
        self::assertSame(0, $this->watcher->count());
    }

    public function testRemoveWriteStreamUnregisters(): void
    {
        $stream = $this->createStream();
        $this->watcher->addWrite($stream, static fn() => null);
        $this->watcher->removeWrite($stream);

        self::assertFalse($this->watcher->hasStreams());
    }

    public function testDispatchInvokesReadCallbacks(): void
    {
        $stream = $this->createStream();
        $dispatched = false;

        $this->watcher->addRead($stream, static function () use (&$dispatched): void {
            $dispatched = true;
        });

        $count = $this->watcher->dispatch([$stream], []);

        self::assertTrue($dispatched);
        self::assertSame(1, $count);
    }

    public function testDispatchInvokesWriteCallbacks(): void
    {
        $stream = $this->createStream();
        $dispatched = false;

        $this->watcher->addWrite($stream, static function () use (&$dispatched): void {
            $dispatched = true;
        });

        $count = $this->watcher->dispatch([], [$stream]);

        self::assertTrue($dispatched);
        self::assertSame(1, $count);
    }

    public function testDispatchIgnoresUnregisteredStreams(): void
    {
        $registered = $this->createStream();
        $unregistered = $this->createStream();

        $this->watcher->addRead($registered, static fn() => null);

        $count = $this->watcher->dispatch([$unregistered], []);

        self::assertSame(0, $count);
    }

    public function testInvalidStreamThrowsException(): void
    {
        $this->expectException(InvalidStreamException::class);

        /** @phpstan-ignore-next-line intentional invalid argument */
        $this->watcher->addRead('not-a-stream', static fn() => null);
    }

    public function testSameStreamCanBeReadAndWriteWatched(): void
    {
        $stream = $this->createStream();
        $this->watcher->addRead($stream, static fn() => null);
        $this->watcher->addWrite($stream, static fn() => null);

        self::assertSame(2, $this->watcher->count());
        self::assertCount(1, $this->watcher->readStreams);
        self::assertCount(1, $this->watcher->writeStreams);
    }

    public function testReplaceCallbackOnSameStream(): void
    {
        $stream = $this->createStream();
        $first = false;
        $second = false;

        $this->watcher->addRead($stream, static function () use (&$first): void {
            $first = true;
        });
        $this->watcher->addRead($stream, static function () use (&$second): void {
            $second = true;
        });

        $this->watcher->dispatch([$stream], []);

        // Second callback replaces first (same stream id)
        self::assertFalse($first);
        self::assertTrue($second);
        self::assertSame(1, $this->watcher->count());
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * @return resource
     */
    private function createStream()
    {
        $stream = fopen('php://temp', 'r+');
        self::assertIsResource($stream);
        $this->streams[] = $stream;

        return $stream;
    }
}
