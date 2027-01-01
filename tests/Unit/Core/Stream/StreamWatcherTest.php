<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Unit\Core\Stream;

use KaririCode\EventLoop\Core\Stream\StreamWatcher;
use KaririCode\EventLoop\Exception\InvalidStreamException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(StreamWatcher::class)]
#[CoversClass(InvalidStreamException::class)]
final class StreamWatcherTest extends TestCase
{
    /** @var list<resource> */
    private array $open = [];

    protected function tearDown(): void
    {
        foreach ($this->open as $stream) {
            if (\is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    #[Test]
    public function severalCallbacksCanWatchOneStream(): void
    {
        [$a] = $this->pair();
        $watcher = new StreamWatcher();
        $calls = [];

        $watcher->addRead($a, 'readable_1', static function ($stream) use (&$calls, $a): void {
            $calls[] = ['first', $stream === $a];
        });
        $watcher->addRead($a, 'readable_2', static function () use (&$calls): void {
            $calls[] = ['second', true];
        });

        self::assertSame([(int) $a => $a], $watcher->readStreams, 'one entry per stream for select');
        $watcher->dispatch([$a], []);

        self::assertSame([['first', true], ['second', true]], $calls);
        self::assertCount(2, $watcher);
        self::assertSame([], $watcher->closedKeys(), 'an open stream is not reported');
    }

    #[Test]
    public function everyWatchedStreamGoesToSelectAndEveryWatcherIsCounted(): void
    {
        [$a, $b] = $this->pair();
        $watcher = new StreamWatcher();
        $watcher->addRead($a, 'readable_1', static fn(): null => null);
        $watcher->addRead($b, 'readable_2', static fn(): null => null);
        $watcher->addWrite($a, 'writable_3', static fn(): null => null);

        self::assertSame([(int) $a => $a, (int) $b => $b], $watcher->readStreams);
        self::assertSame([(int) $a => $a], $watcher->writeStreams);
        self::assertCount(3, $watcher);
    }

    #[Test]
    public function onlyTheReadyDirectionRuns(): void
    {
        [$a, $b] = $this->pair();
        $watcher = new StreamWatcher();
        $calls = [];
        $watcher->addRead($a, 'readable_1', static function () use (&$calls): void {
            $calls[] = 'read a';
        });
        $watcher->addWrite($a, 'writable_2', static function () use (&$calls): void {
            $calls[] = 'write a';
        });
        $watcher->addRead($b, 'readable_3', static function () use (&$calls): void {
            $calls[] = 'read b';
        });

        $watcher->dispatch([], [$a]);
        $watcher->dispatch([$b], []);

        self::assertSame(['write a', 'read b'], $calls);
        self::assertSame([(int) $a => $a], $watcher->writeStreams);
    }

    #[Test]
    public function aCallbackRemovedByAnEarlierOneDoesNotRun(): void
    {
        [$a] = $this->pair();
        $watcher = new StreamWatcher();
        $calls = [];
        $watcher->addRead($a, 'readable_1', static function () use (&$calls, $watcher): void {
            $calls[] = 'first';
            $watcher->remove('readable_2');
        });
        $watcher->addRead($a, 'readable_2', static function () use (&$calls): void {
            $calls[] = 'second';
        });

        $watcher->dispatch([$a], []);

        self::assertSame(['first'], $calls);
    }

    #[Test]
    public function aStreamClosedByAnEarlierCallbackIsSkippedThenReported(): void
    {
        [$a] = $this->pair();
        $watcher = new StreamWatcher();
        $calls = [];
        $watcher->addRead($a, 'readable_1', static function (mixed $stream) use (&$calls): void {
            self::assertIsResource($stream);
            $calls[] = 'read';
            fclose($stream);
        });
        $watcher->addWrite($a, 'writable_2', static function () use (&$calls): void {
            $calls[] = 'write';
        });

        $watcher->dispatch([$a], [$a]);

        self::assertSame(['read'], $calls);
        self::assertSame(['readable_1', 'writable_2'], $watcher->closedKeys());
        self::assertSame([], $watcher->readStreams, 'a closed stream is left out of select');
        self::assertSame([], $watcher->writeStreams);
    }

    #[Test]
    public function aWriterWhoseStreamAnEarlierWriterClosedIsSkipped(): void
    {
        [$a] = $this->pair();
        $watcher = new StreamWatcher();
        $calls = [];
        $watcher->addWrite($a, 'writable_1', static function (mixed $stream) use (&$calls): void {
            self::assertIsResource($stream);
            $calls[] = 'first';
            fclose($stream);
        });
        $watcher->addWrite($a, 'writable_2', static function () use (&$calls): void {
            $calls[] = 'second';
        });

        $watcher->dispatch([], [$a]);

        self::assertSame(['first'], $calls);
    }

    #[Test]
    public function removingStopsAWatcherAndUnknownKeysAreIgnored(): void
    {
        [$a] = $this->pair();
        $watcher = new StreamWatcher();
        $watcher->addRead($a, 'readable_1', static fn(): null => null);
        $watcher->addWrite($a, 'writable_2', static fn(): null => null);

        $watcher->remove('readable_1');
        $watcher->remove('readable_404');

        self::assertSame([], $watcher->readStreams);
        self::assertTrue($watcher->hasStreams());
        $watcher->remove('writable_2');
        self::assertFalse($watcher->hasStreams());
        self::assertSame([], $watcher->closedKeys());
    }

    #[Group('fail-closed')]
    #[Test]
    public function onlyOpenStreamResourcesAreAccepted(): void
    {
        [$a] = $this->pair();
        fclose($a);
        $watcher = new StreamWatcher();
        $context = stream_context_create();

        foreach (['not a resource', $a, $context] as $value) {
            try {
                $watcher->addRead($value, 'readable_1', static fn(): null => null);
                self::fail('refused');
            } catch (InvalidStreamException $e) {
                self::assertSame(2200, $e->getCode());
            }

            try {
                $watcher->addWrite($value, 'writable_2', static fn(): null => null);
                self::fail('refused');
            } catch (InvalidStreamException) {
            }
        }

        self::assertFalse($watcher->hasStreams());
    }

    /** @return array{resource, resource} */
    private function pair(): array
    {
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$a, $b] = $pair;
        $this->open[] = $a;
        $this->open[] = $b;

        return [$a, $b];
    }

    /** Without an error handler the exception ends the tick, and the next one began with the same callback. */
    #[Group('fail-closed')]
    #[Test]
    public function callbacksThatAlwaysThrowDoNotKeepTheOthersWaiting(): void
    {
        [$a, $b] = $this->pair();
        $watcher = new StreamWatcher();
        $ran = [];
        $add = static function (string $key, bool $throws) use (&$ran): \Closure {
            return static function () use (&$ran, $key, $throws): void {
                $ran[] = $key;

                if ($throws) {
                    throw new \RuntimeException($key);
                }
            };
        };
        $watcher->addRead($a, 'readable_1', $add('readable_1', true));
        $watcher->addRead($b, 'readable_2', $add('readable_2', false));
        $watcher->addWrite($a, 'writable_3', $add('writable_3', true));
        $watcher->addWrite($b, 'writable_4', $add('writable_4', false));
        $dispatches = [];

        for ($dispatch = 0; $dispatch < 5; ++$dispatch) {
            $ran = [];

            try {
                $watcher->dispatch([$a, $b], [$a, $b]);
            } catch (\RuntimeException $thrown) {
                self::assertSame(end($ran), $thrown->getMessage());
            }

            $dispatches[] = $ran;
        }

        self::assertSame([
            ['readable_1'],
            ['writable_3'],
            ['readable_2', 'readable_1'],
            ['writable_4', 'writable_3'],
            ['readable_2', 'readable_1'],
        ], $dispatches);
        self::assertCount(4, $watcher, 'none is lost');
    }

    #[Test]
    public function aCallbackThatRemovesItselfAndThrowsStaysRemoved(): void
    {
        [$a] = $this->pair();
        $watcher = new StreamWatcher();
        $failing = static function (string $key) use ($watcher): \Closure {
            return static function () use ($watcher, $key): never {
                $watcher->remove($key);

                throw new \RuntimeException('done');
            };
        };
        $watcher->addRead($a, 'readable_1', $failing('readable_1'));
        $watcher->addWrite($a, 'writable_2', $failing('writable_2'));

        foreach ([1, 0] as $left) {
            try {
                $watcher->dispatch([$a], [$a]);
                self::fail('the exception leaves dispatch()');
            } catch (\RuntimeException) {
                self::assertCount($left, $watcher);
            }
        }
    }

    #[Test]
    public function withoutALimitOfAnAdapterNoOpenStreamIsLost(): void
    {
        [$a, $b] = $this->pair();
        $watcher = new StreamWatcher();
        $watcher->addRead($a, 'readable_1', static fn(): null => null);
        self::assertSame([], $watcher->unwatchableKeys());

        $watcher->addWrite($b, 'writable_2', static fn(): null => null);
        $watcher->acceptOnly(static fn(mixed $stream): bool => $stream === $a);
        self::assertSame(['writable_2'], $watcher->unwatchableKeys());

        fclose($b);
        self::assertSame([], $watcher->unwatchableKeys(), 'a closed stream is cancelled, not lost');
    }
}
