<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Unit\Core\Cancellation;

use KaririCode\EventLoop\Core\Cancellation\CancellationSource;
use KaririCode\EventLoop\Core\Cancellation\CancellationToken;
use KaririCode\EventLoop\Core\Cancellation\CompositeCancellation;
use KaririCode\EventLoop\Core\Cancellation\TimeoutCancellation;
use KaririCode\EventLoop\Exception\CancelledException;
use KaririCode\EventLoop\Exception\LoopMisuseException;
use KaririCode\EventLoop\LoopDriver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CancellationToken::class)]
#[CoversClass(CancellationSource::class)]
#[CoversClass(CompositeCancellation::class)]
#[CoversClass(TimeoutCancellation::class)]
#[CoversClass(CancelledException::class)]
#[CoversClass(LoopMisuseException::class)]
final class CancellationTest extends TestCase
{
    public function testATokenIsCancelledOnceWithTheSourcesReason(): void
    {
        $source = new CancellationSource();
        $token = $source->token;
        self::assertFalse($token->isCancelled());
        $token->throwIfCancelled(); // nothing yet

        $source->cancel('user closed the tab');
        $source->cancel('second reason');

        self::assertTrue($source->isCancelled());

        try {
            $token->throwIfCancelled();
            self::fail('cancelled');
        } catch (CancelledException $e) {
            self::assertSame(2400, $e->getCode());
            self::assertStringEndsWith('The operation was cancelled: "user closed the tab".', $e->getMessage());
        }
    }

    public function testWithoutAReasonTheMessageSaysCancelled(): void
    {
        $source = new CancellationSource();
        $source->cancel();

        $this->expectExceptionMessage('[EL_2400] The operation was cancelled.');
        $source->token->throwIfCancelled();
    }

    public function testListenersRunInOrderOnceAndAtOnceWhenAlreadyCancelled(): void
    {
        $source = new CancellationSource();
        $calls = [];
        $source->token->onCancel(static function (CancelledException $reason) use (&$calls): void {
            $calls[] = 'first ' . $reason->getCode();
        });
        $source->token->onCancel(static function () use (&$calls): void {
            $calls[] = 'second';
        });

        $source->cancel();
        $source->cancel();
        $source->token->onCancel(static function () use (&$calls): void {
            $calls[] = 'late';
        });

        self::assertSame(['first 2400', 'second', 'late'], $calls);
    }

    public function testAnUnsubscribedListenerDoesNotRun(): void
    {
        $source = new CancellationSource();
        $calls = [];
        $kept = $source->token->onCancel(static function () use (&$calls): void {
            $calls[] = 'kept';
        });
        $dropped = $source->token->onCancel(static function () use (&$calls): void {
            $calls[] = 'dropped';
        });

        $source->token->unsubscribe($dropped);
        $source->token->unsubscribe(999);
        $source->cancel();

        self::assertNotSame($kept, $dropped, 'each subscription has its own id');
        self::assertSame(['kept'], $calls);
    }

    public function testEveryListenerRunsEvenIfOneThrowsThenTheFirstFailureSurfaces(): void
    {
        $source = new CancellationSource();
        $calls = [];
        $source->token->onCancel(static function () use (&$calls): never {
            $calls[] = 'first';

            throw new \RuntimeException('first failure');
        });
        $source->token->onCancel(static function () use (&$calls): never {
            $calls[] = 'second';

            throw new \RuntimeException('second failure');
        });
        $source->token->onCancel(static function () use (&$calls): void {
            $calls[] = 'third';
        });

        try {
            $source->cancel();
            self::fail('the failure surfaces');
        } catch (\RuntimeException $e) {
            self::assertSame('first failure', $e->getMessage());
        }

        self::assertSame(['first', 'second', 'third'], $calls);
        self::assertTrue($source->isCancelled());
    }

    public function testACompositeIsCancelledByAnySourceWithThatSourcesReason(): void
    {
        foreach ([0, 1, 2] as $which) {
            $sources = [new CancellationSource(), new CancellationSource(), new CancellationSource()];
            $composite = new CompositeCancellation($sources[0]->token, $sources[1]->token, $sources[2]->token);

            $sources[$which]->cancel('source ' . $which);

            try {
                $composite->token->throwIfCancelled();
                self::fail('cancelled by source ' . $which);
            } catch (CancelledException $e) {
                self::assertStringContainsString('"source ' . $which . '"', $e->getMessage());
            }
        }
    }

    public function testACompositeOfAnAlreadyCancelledTokenKeepsItsReason(): void
    {
        $done = new CancellationSource();
        $done->cancel('shutdown');

        $composite = new CompositeCancellation((new CancellationSource())->token, $done->token);

        $this->expectExceptionMessage('"shutdown"');
        $composite->token->throwIfCancelled();
    }

    public function testADisposedCompositeLeavesItsSourcesAlone(): void
    {
        $shutdown = new CancellationSource();
        $request = new CancellationSource();
        $composite = new CompositeCancellation($shutdown->token, $request->token);

        $composite->dispose();
        $composite->dispose();
        $shutdown->cancel();

        self::assertFalse($composite->token->isCancelled(), 'no listener of the composite was left on the long-lived token');
    }

    public function testACompositeNeedsTwoTokens(): void
    {
        $this->expectException(LoopMisuseException::class);
        $this->expectExceptionCode(2450);
        $this->expectExceptionMessage('needs at least two tokens; 1 given.');

        new CompositeCancellation((new CancellationSource())->token);
    }

    public function testATimeoutCancelsTheTokenWithoutKeepingTheLoopAlive(): void
    {
        $loop = new LoopDriver();
        $timeout = new TimeoutCancellation($loop, 0.01);
        $loop->delay(0.05, static fn(): null => null);

        $loop->run();

        try {
            $timeout->token->throwIfCancelled();
            self::fail('timed out');
        } catch (CancelledException $e) {
            self::assertSame(2401, $e->getCode());
            self::assertStringEndsWith('The operation was cancelled after 0.01s without finishing.', $e->getMessage());
        }

        $timeout->dispose(); // after firing: nothing to cancel
    }

    public function testAPendingTimeoutDoesNotHoldRun(): void
    {
        $loop = new LoopDriver();
        $timeout = new TimeoutCancellation($loop, 60.0);
        $started = hrtime(true);

        $loop->run();

        self::assertLessThan(1.0, (hrtime(true) - $started) / 1e9, 'the timer is unreferenced');
        self::assertFalse($timeout->token->isCancelled());
        self::assertSame(1, $loop->activeTimerCount);
        $timeout->dispose();
        self::assertSame(0, $loop->activeTimerCount);
    }

    public function testADisposedTimeoutNeverCancels(): void
    {
        $loop = new LoopDriver();
        $timeout = new TimeoutCancellation($loop, 0.01);
        $timeout->dispose();
        $timeout->dispose();
        $loop->delay(0.05, static fn(): null => null);

        $loop->run();

        self::assertFalse($timeout->token->isCancelled());
    }

    public function testATimeoutMustBeAValidDelay(): void
    {
        $this->expectException(LoopMisuseException::class);
        $this->expectExceptionCode(2100);

        new TimeoutCancellation(new LoopDriver(), -1.0);
    }
}
