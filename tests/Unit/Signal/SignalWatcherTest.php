<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Unit\Signal;

use KaririCode\EventLoop\Signal\SignalWatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SignalWatcher::class)]
final class SignalWatcherTest extends TestCase
{
    private SignalWatcher $watcher;

    protected function setUp(): void
    {
        $this->watcher = new SignalWatcher();
    }

    public function testEmptyWatcherHasNoListeners(): void
    {
        self::assertFalse($this->watcher->hasListeners());
        self::assertSame(0, $this->watcher->count());
    }

    public function testDispatchInvokesListeners(): void
    {
        if (!\function_exists('pcntl_signal')) {
            self::markTestSkipped('ext-pcntl not available');
        }

        $received = null;
        $this->watcher->add(SIGUSR1, static function (int $signal) use (&$received): void {
            $received = $signal;
        });

        self::assertTrue($this->watcher->hasListeners());
        self::assertSame(1, $this->watcher->count());

        // Direct dispatch (simulates signal delivery)
        $this->watcher->dispatch(SIGUSR1);

        self::assertSame(SIGUSR1, $received);
    }

    public function testMultipleListenersPerSignal(): void
    {
        if (!\function_exists('pcntl_signal')) {
            self::markTestSkipped('ext-pcntl not available');
        }

        $calls = [];

        $this->watcher->add(SIGUSR1, static function () use (&$calls): void {
            $calls[] = 'A';
        });
        $this->watcher->add(SIGUSR1, static function () use (&$calls): void {
            $calls[] = 'B';
        });

        self::assertSame(2, $this->watcher->count());

        $this->watcher->dispatch(SIGUSR1);

        self::assertSame(['A', 'B'], $calls);
    }

    public function testRemoveSpecificListener(): void
    {
        if (!\function_exists('pcntl_signal')) {
            self::markTestSkipped('ext-pcntl not available');
        }

        $callA = static function (): void {};
        $callB = static function (): void {};

        $this->watcher->add(SIGUSR2, $callA);
        $this->watcher->add(SIGUSR2, $callB);
        self::assertSame(2, $this->watcher->count());

        $this->watcher->remove(SIGUSR2, $callA);
        self::assertSame(1, $this->watcher->count());
    }

    public function testRemoveLastListenerRestoresDefault(): void
    {
        if (!\function_exists('pcntl_signal')) {
            self::markTestSkipped('ext-pcntl not available');
        }

        $callback = static function (): void {};
        $this->watcher->add(SIGUSR1, $callback);
        $this->watcher->remove(SIGUSR1, $callback);

        self::assertFalse($this->watcher->hasListeners());
        self::assertSame(0, $this->watcher->count());
    }

    public function testDispatchUnregisteredSignalIsNoOp(): void
    {
        // Should not throw
        $this->watcher->dispatch(99);

        self::assertFalse($this->watcher->hasListeners());
    }

    public function testRemoveNonExistentSignalIsNoOp(): void
    {
        $this->watcher->remove(99, static fn() => null);

        self::assertFalse($this->watcher->hasListeners());
    }

    public function testAddWithoutPcntlIsNoOp(): void
    {
        if (\function_exists('pcntl_signal')) {
            // Cannot test graceful degradation when pcntl is available.
            // The add() method works; just verify count.
            $this->watcher->add(SIGUSR1, static fn() => null);
            self::assertSame(1, $this->watcher->count());

            return;
        }

        // pcntl not available — add should silently do nothing
        $this->watcher->add(15, static fn() => null);
        self::assertFalse($this->watcher->hasListeners());
    }
}
