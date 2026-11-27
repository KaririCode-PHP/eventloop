<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Unit\Adapter;

use KaririCode\EventLoop\Adapter\AdapterFactory;
use KaririCode\EventLoop\Adapter\LoopBackend;
use KaririCode\EventLoop\Adapter\NativeAdapter;
use KaririCode\EventLoop\Adapter\SwooleAdapter;
use KaririCode\EventLoop\Contract\LoopAdapter;
use KaririCode\EventLoop\Signal\SignalWatcher;
use KaririCode\EventLoop\Stream\StreamWatcher;
use KaririCode\EventLoop\Timer\TimerScheduler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AdapterFactory::class)]
final class AdapterFactoryTest extends TestCase
{
    public function testCreateReturnsBundle(): void
    {
        $bundle = AdapterFactory::create();

        self::assertInstanceOf(LoopBackend::class, $bundle);

        self::assertInstanceOf(LoopAdapter::class, $bundle->adapter);
        self::assertInstanceOf(TimerScheduler::class, $bundle->timers);
        self::assertInstanceOf(StreamWatcher::class, $bundle->streams);
        self::assertInstanceOf(SignalWatcher::class, $bundle->signals);
    }

    public function testCreateByNameNative(): void
    {
        $bundle = AdapterFactory::createByName('native');

        self::assertInstanceOf(NativeAdapter::class, $bundle->adapter);
        self::assertSame('native', $bundle->adapter->name);
    }

    public function testCreateByNameUnknownFallsToNative(): void
    {
        $bundle = AdapterFactory::createByName('nonexistent');

        self::assertInstanceOf(NativeAdapter::class, $bundle->adapter);
    }

    public function testAutoDetectUsesNativeWithoutSwoole(): void
    {
        if (\extension_loaded('swoole')) {
            self::markTestSkipped('Swoole is loaded — auto-detect will pick Swoole');
        }

        $bundle = AdapterFactory::create();

        self::assertInstanceOf(NativeAdapter::class, $bundle->adapter);
    }

    public function testSharedDependencies(): void
    {
        $bundle = AdapterFactory::create();

        // Timers/streams/signals are the same instances used by the adapter.
        // We verify this indirectly: adding a timer via the bundle's scheduler
        // should affect the adapter's tick behavior.
        $fired = false;
        $bundle->timers->addTimer(0.0, static function () use (&$fired): void {
            $fired = true;
        });

        // Keep the loop alive with a second timer
        $bundle->timers->addTimer(10.0, static fn() => null);

        $bundle->adapter->tick(0.0);

        self::assertTrue($fired);
    }
}
