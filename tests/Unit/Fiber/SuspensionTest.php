<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Unit\Fiber;

use KaririCode\EventLoop\Fiber\Suspension;
use KaririCode\EventLoop\Exception\EventLoopException;
use PHPUnit\Framework\TestCase;

final class SuspensionTest extends TestCase
{
    public function testResumeFromMainContext(): void
    {
        $loopRan = false;
        $value = null;

        $suspension = new Suspension(
            runLoop: function () use (&$loopRan, &$suspension): void {
                $loopRan = true;
                // Simulate the loop resuming the suspension
                $suspension->resume('result');
            },
            stopLoop: function (): void {
                // no-op in test
            },
        );

        $value = $suspension->suspend();

        $this->assertTrue($loopRan);
        $this->assertSame('result', $value);
    }

    public function testThrowFromMainContext(): void
    {
        $suspension = new Suspension(
            runLoop: function () use (&$suspension): void {
                $suspension->throw(new \RuntimeException('test error'));
            },
            stopLoop: fn() => null,
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('test error');
        $suspension->suspend();
    }

    public function testResumeFromFiber(): void
    {
        $result = null;
        $loopStarted = false;

        $suspension = new Suspension(
            runLoop: function () use (&$loopStarted): void {
                $loopStarted = true;
            },
            stopLoop: fn() => null,
        );

        $fiber = new \Fiber(function () use ($suspension, &$result): void {
            $result = $suspension->suspend();
        });

        $fiber->start();
        $this->assertTrue($fiber->isSuspended());
        $this->assertFalse($loopStarted, 'Loop should NOT start when suspending from a Fiber');

        $suspension->resume(42);
        $this->assertSame(42, $result);
        $this->assertTrue($fiber->isTerminated());
    }

    public function testThrowFromFiber(): void
    {
        $caught = null;

        $suspension = new Suspension(
            runLoop: fn() => null,
            stopLoop: fn() => null,
        );

        $fiber = new \Fiber(function () use ($suspension, &$caught): void {
            try {
                $suspension->suspend();
            } catch (\RuntimeException $e) {
                $caught = $e->getMessage();
            }
        });

        $fiber->start();
        $suspension->throw(new \RuntimeException('fiber error'));

        $this->assertSame('fiber error', $caught);
    }

    public function testDoubleResumeThrows(): void
    {
        $suspension = new Suspension(
            runLoop: function () use (&$suspension): void {
                $suspension->resume('a');
            },
            stopLoop: fn() => null,
        );

        $suspension->suspend();

        $this->expectException(EventLoopException::class);
        $this->expectExceptionCode(2002);
        $this->expectExceptionMessage('already been resumed');
        $suspension->resume('b');
    }

    public function testIsPendingAndIsSuspended(): void
    {
        $suspension = new Suspension(
            runLoop: function () use (&$suspension): void {
                $suspension->resume(null);
            },
            stopLoop: fn() => null,
        );

        $this->assertTrue($suspension->isPending());
        $this->assertFalse($suspension->isSuspended());

        $suspension->suspend();

        $this->assertFalse($suspension->isPending());
    }

    public function testResumeBeforeSuspend(): void
    {
        // resume() called before suspend() — value stored, no error
        $suspension = new Suspension(
            runLoop: fn() => null,
            stopLoop: fn() => null,
        );

        $suspension->resume('early');
        $this->assertFalse($suspension->isPending());
    }

    public function testResumeWithNullDefaultValue(): void
    {
        $suspension = new Suspension(
            runLoop: function () use (&$suspension): void {
                $suspension->resume();
            },
            stopLoop: fn() => null,
        );

        $result = $suspension->suspend();
        $this->assertNull($result);
    }
}
