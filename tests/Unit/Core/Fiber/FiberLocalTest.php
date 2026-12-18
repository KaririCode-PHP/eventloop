<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Unit\Core\Fiber;

use KaririCode\EventLoop\Core\Fiber\FiberLocal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(FiberLocal::class)]
final class FiberLocalTest extends TestCase
{
    #[Test]
    public function mainContextGetAndSet(): void
    {
        $local = new FiberLocal();
        $this->assertFalse($local->isInitialized());

        $local->assign('main-value');
        $this->assertTrue($local->isInitialized());
        $this->assertSame('main-value', $local->current());
    }

    #[Test]
    public function initializerCalledOncePerContext(): void
    {
        $callCount = 0;
        $local = new FiberLocal(function () use (&$callCount) {
            return 'init-' . ++$callCount;
        });

        $this->assertSame('init-1', $local->current());
        $this->assertSame('init-1', $local->current(), 'Should not call initializer again');
        $this->assertSame(1, $callCount);
    }

    #[Test]
    public function fiberIsolation(): void
    {
        $local = new FiberLocal(fn() => 'default');

        $local->assign('main');

        $fiberValue = null;
        $fiber = new \Fiber(function () use ($local, &$fiberValue): void {
            $fiberValue = $local->current(); // should get 'default', not 'main'
            $local->assign('fiber');
            \Fiber::suspend();
        });

        $fiber->start();

        $this->assertSame('default', $fiberValue, 'Fiber should get fresh initialized value');
        $this->assertSame('main', $local->current(), 'Main should still have its own value');
    }

    #[Test]
    public function clearResetsContext(): void
    {
        $callCount = 0;
        $local = new FiberLocal(static function () use (&$callCount): int {
            return ++$callCount;
        });

        $this->assertSame(1, $local->current());
        $this->assertTrue($local->isInitialized());

        $local->clear();
        $this->assertFalse($local->isInitialized());

        $this->assertSame(2, $local->current(), 'Initializer should be called again after clear');
    }

    #[Test]
    public function clearInsideAFiberForgetsOnlyThatFibersValue(): void
    {
        $local = new FiberLocal(static fn(): string => 'fresh');
        $local->assign('main');
        $seen = [];

        $fiber = new \Fiber(static function () use ($local, &$seen): void {
            $local->assign('fiber');
            $local->clear();
            $seen[] = $local->isInitialized();
            $seen[] = $local->current();
        });
        $fiber->start();

        self::assertSame([false, 'fresh'], $seen, 'cleared, then initialised again on access');
        self::assertSame('main', $local->current(), '{main} keeps its value');
    }

    #[Test]
    public function multipleFibersHaveIndependentValues(): void
    {
        $local = new FiberLocal(fn() => 'default');
        $results = [];

        $fiber1 = new \Fiber(function () use ($local, &$results): void {
            $local->assign('fiber1');
            \Fiber::suspend();
            $results['fiber1'] = $local->current();
        });

        $fiber2 = new \Fiber(function () use ($local, &$results): void {
            $local->assign('fiber2');
            \Fiber::suspend();
            $results['fiber2'] = $local->current();
        });

        $fiber1->start();
        $fiber2->start();
        $fiber1->resume();
        $fiber2->resume();

        $this->assertSame('fiber1', $results['fiber1']);
        $this->assertSame('fiber2', $results['fiber2']);
    }

    #[Test]
    public function nullInitializerReturnsNull(): void
    {
        $local = new FiberLocal();
        $this->assertNull($local->current());
        $this->assertTrue($local->isInitialized());
    }

    #[Test]
    public function weakMapGarbageCollectionOfFibers(): void
    {
        $local = new FiberLocal(fn() => 'val');

        $fiber = new \Fiber(function () use ($local): void {
            $local->assign('temp');
            \Fiber::suspend();
        });

        $fiber->start();
        $this->assertSame('val', $local->current()); // main context

        // The fiber goes out of scope: the WeakMap drops its value
        unset($fiber);
        gc_collect_cycles();

        $values = (new \ReflectionProperty(FiberLocal::class, 'fiberValues'))->getValue($local);
        self::assertInstanceOf(\WeakMap::class, $values);
        self::assertCount(0, $values);
    }
}
