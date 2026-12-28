<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Unit\Core\Fiber;

use KaririCode\EventLoop\Core\Fiber\Suspension;
use KaririCode\EventLoop\Exception\LoopMisuseException;
use KaririCode\EventLoop\LoopDriver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(Suspension::class)]
final class SuspensionTest extends TestCase
{
    #[Test]
    public function inMainItRunsTheLoopUntilResumed(): void
    {
        $loop = new LoopDriver();
        $suspension = $loop->createSuspension();
        $loop->delay(0.01, static fn() => $suspension->resume('done'));
        $loop->repeat(0.5, static fn(): null => null); // more work: resume() must stop the loop itself

        self::assertTrue($suspension->isPending());
        self::assertSame('done', $suspension->suspend());
        self::assertFalse($suspension->isPending());
        self::assertFalse($suspension->isSuspended());
        self::assertFalse($loop->isRunning());
    }

    #[Test]
    public function inMainAThrowEndsTheWaitWithTheException(): void
    {
        $loop = new LoopDriver();
        $suspension = $loop->createSuspension();
        $failure = new \RuntimeException('connection refused');
        $loop->delay(0.0, static fn() => $suspension->throw($failure));

        try {
            $suspension->suspend();
            self::fail('the exception is thrown');
        } catch (\RuntimeException $e) {
            self::assertSame($failure, $e);
        }
    }

    #[Test]
    public function inAFiberItParksTheFiberAndTheLoopResumesIt(): void
    {
        $loop = new LoopDriver();
        $result = null;
        $fiber = new \Fiber(static function () use ($loop, &$result): void {
            $suspension = $loop->createSuspension();
            $loop->delay(0.0, static fn() => $suspension->resume(42));
            $result = $suspension->suspend();
        });

        $fiber->start();
        self::assertTrue($fiber->isSuspended());
        self::assertNull($result);

        $loop->run();
        self::assertSame(42, $result);
        self::assertTrue($fiber->isTerminated());
    }

    #[Test]
    public function aLoopThatDoesNotSayWhereItRunsLeavesAFiberUnchecked(): void
    {
        $nothing = static function (): void {};
        $suspension = new Suspension(runLoop: $nothing, stopLoop: $nothing, loopIsRunning: static fn(): bool => true);
        $fiber = new \Fiber(static fn(): mixed => $suspension->suspend());

        $fiber->start();
        $suspension->resume('approved');

        self::assertSame('approved', $fiber->getReturn());
    }

    #[Test]
    public function inAFiberAThrowArrivesAtTheSuspendPoint(): void
    {
        $loop = new LoopDriver();
        $caught = null;
        $fiber = new \Fiber(static function () use ($loop, &$caught): void {
            $suspension = $loop->createSuspension();
            $loop->delay(0.0, static fn() => $suspension->throw(new \DomainException('rejected')));

            try {
                $suspension->suspend();
            } catch (\DomainException $e) {
                $caught = $e->getMessage();
            }
        });

        $fiber->start();
        $loop->run();

        self::assertSame('rejected', $caught);
    }

    #[Test]
    public function aSuspensionSettledBeforeSuspendReturnsAtOnce(): void
    {
        $loop = new LoopDriver();
        $resumed = $loop->createSuspension();
        $thrown = $loop->createSuspension();

        $resumed->resume('early');
        $thrown->throw(new \LogicException('early failure'));

        self::assertFalse($resumed->isPending());
        self::assertSame('early', $resumed->suspend(), 'no loop run, no misuse');

        $this->expectException(\LogicException::class);
        $thrown->suspend();
    }

    #[Group('fail-closed')]
    #[Test]
    public function resumingTwiceIsMisuse(): void
    {
        $suspension = (new LoopDriver())->createSuspension();
        $suspension->resume(1);

        foreach ([static fn() => $suspension->resume(2), static fn() => $suspension->throw(new \RuntimeException())] as $again) {
            try {
                $again();
                self::fail('settled once');
            } catch (LoopMisuseException $e) {
                self::assertSame(2000, $e->getCode());
            }
        }
    }

    #[Group('fail-closed')]
    #[Test]
    public function aSuspensionServesOneWait(): void
    {
        $suspension = (new LoopDriver())->createSuspension();
        $suspension->resume('once');
        $suspension->suspend();

        $this->expectException(LoopMisuseException::class);
        $this->expectExceptionCode(2001);
        $suspension->suspend();
    }

    #[Group('fail-closed')]
    #[Test]
    public function suspendingASuspendedOneFromAnotherFiberIsMisuse(): void
    {
        $loop = new LoopDriver();
        $suspension = $loop->createSuspension();
        $first = new \Fiber(static fn() => $suspension->suspend());
        $first->start();

        $caught = null;
        $second = new \Fiber(static function () use ($suspension, &$caught): void {
            try {
                $suspension->suspend();
            } catch (LoopMisuseException $e) {
                $caught = $e->getCode();
            }
        });
        $second->start();

        self::assertSame(2001, $caught);
        self::assertTrue($suspension->isSuspended());
        $suspension->resume(null);
        self::assertTrue($first->isTerminated());
    }

    #[Group('fail-closed')]
    #[Test]
    public function mainCannotSuspendFromInsideARunningLoop(): void
    {
        $loop = new LoopDriver();
        $caught = null;
        $loop->defer(static function () use ($loop, &$caught): void {
            try {
                $loop->createSuspension()->suspend();
            } catch (LoopMisuseException $e) {
                $caught = $e->getCode();
            }
        });

        $loop->run();

        self::assertSame(2002, $caught);
    }

    #[Group('fail-closed')]
    #[Test]
    public function theLoopEndingBeforeResumeIsReported(): void
    {
        $loop = new LoopDriver();
        $suspension = $loop->createSuspension();
        $loop->delay(0.0, static fn(): null => null); // runs, but nothing resumes the suspension

        try {
            $suspension->suspend();
            self::fail('a wait that cannot end is reported');
        } catch (LoopMisuseException $e) {
            self::assertSame(2003, $e->getCode());
        }

        self::assertFalse($suspension->isSuspended());
    }

    #[Test]
    public function aWaitAnExceptionEndedNoLongerStopsTheLoop(): void
    {
        $loop = new LoopDriver();
        $suspension = $loop->createSuspension();
        $loop->defer(static fn(): never => throw new \RuntimeException('mail server down'));

        try {
            $suspension->suspend();
            self::fail('the exception of the callback leaves suspend()');
        } catch (\RuntimeException) {
        }

        $ran = [];
        $loop->defer(static function () use ($suspension, &$ran): void {
            $ran[] = 'late resume';
            $suspension->resume('nobody waits');
        });
        $loop->delay(0.01, static function () use (&$ran): void {
            $ran[] = 'other work';
        });
        $loop->run();

        self::assertSame(['late resume', 'other work'], $ran, 'run() goes on until nothing is left');
    }

    #[Test]
    public function resumeWithoutAValueResumesWithNull(): void
    {
        $loop = new LoopDriver();
        $suspension = $loop->createSuspension();
        $loop->defer(static fn() => $suspension->resume());

        self::assertNull($suspension->suspend());
    }
}
