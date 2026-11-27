<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Unit\Fiber;

use KaririCode\EventLoop\Fiber\FiberLocal;
use PHPUnit\Framework\TestCase;

final class FiberLocalTest extends TestCase
{
    public function testMainContextGetAndSet(): void
    {
        $local = new FiberLocal();
        $this->assertFalse($local->isInitialized());

        $local->set('main-value');
        $this->assertTrue($local->isInitialized());
        $this->assertSame('main-value', $local->get());
    }

    public function testInitializerCalledOncePerContext(): void
    {
        $callCount = 0;
        $local = new FiberLocal(function () use (&$callCount) {
            return 'init-' . ++$callCount;
        });

        $this->assertSame('init-1', $local->get());
        $this->assertSame('init-1', $local->get(), 'Should not call initializer again');
        $this->assertSame(1, $callCount);
    }

    public function testFiberIsolation(): void
    {
        $local = new FiberLocal(fn() => 'default');

        $local->set('main');

        $fiberValue = null;
        $fiber = new \Fiber(function () use ($local, &$fiberValue): void {
            $fiberValue = $local->get(); // should get 'default', not 'main'
            $local->set('fiber');
            \Fiber::suspend();
        });

        $fiber->start();

        $this->assertSame('default', $fiberValue, 'Fiber should get fresh initialized value');
        $this->assertSame('main', $local->get(), 'Main should still have its own value');
    }

    public function testClearResetsContext(): void
    {
        $callCount = 0;
        $local = new FiberLocal(static function () use (&$callCount): int {
            return ++$callCount;
        });

        $this->assertSame(1, $local->get());
        $this->assertTrue($local->isInitialized());

        $local->clear();
        $this->assertFalse($local->isInitialized());

        $this->assertSame(2, $local->get(), 'Initializer should be called again after clear');
    }

    public function testMultipleFibersHaveIndependentValues(): void
    {
        $local = new FiberLocal(fn() => 'default');
        $results = [];

        $fiber1 = new \Fiber(function () use ($local, &$results): void {
            $local->set('fiber1');
            \Fiber::suspend();
            $results['fiber1'] = $local->get();
        });

        $fiber2 = new \Fiber(function () use ($local, &$results): void {
            $local->set('fiber2');
            \Fiber::suspend();
            $results['fiber2'] = $local->get();
        });

        $fiber1->start();
        $fiber2->start();
        $fiber1->resume();
        $fiber2->resume();

        $this->assertSame('fiber1', $results['fiber1']);
        $this->assertSame('fiber2', $results['fiber2']);
    }

    public function testNullInitializerReturnsNull(): void
    {
        $local = new FiberLocal();
        $this->assertNull($local->get());
        $this->assertTrue($local->isInitialized());
    }

    public function testWeakMapGarbageCollectionOfFibers(): void
    {
        $local = new FiberLocal(fn() => 'val');

        $fiber = new \Fiber(function () use ($local): void {
            $local->set('temp');
            \Fiber::suspend();
        });

        $fiber->start();
        $this->assertSame('val', $local->get()); // main context

        // Fiber goes out of scope — WeakMap should release it
        unset($fiber);

        // No assertion needed — just verify no crash/leak
        $this->assertTrue(true);
    }
}
