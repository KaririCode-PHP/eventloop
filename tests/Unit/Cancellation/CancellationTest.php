<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Unit\Cancellation;

use KaririCode\EventLoop\Cancellation\CancellationSource;
use KaririCode\EventLoop\Cancellation\CancellationToken;
use KaririCode\EventLoop\Cancellation\CompositeCancellation;
use KaririCode\EventLoop\Exception\CancelledException;
use KaririCode\EventLoop\Exception\EventLoopException;
use PHPUnit\Framework\TestCase;

final class CancellationTest extends TestCase
{
    // ── CancellationToken ───────────────────────────────────────────────

    public function testTokenStartsUncancelled(): void
    {
        $token = new CancellationToken();
        $this->assertFalse($token->isCancelled());
    }

    public function testThrowIfCancelledDoesNothingWhenNotCancelled(): void
    {
        $token = new CancellationToken();
        $token->throwIfCancelled(); // should not throw
        $this->assertFalse($token->isCancelled());
    }

    public function testThrowIfCancelledThrowsWhenCancelled(): void
    {
        $token = new CancellationToken();
        $token->trigger();

        $this->expectException(CancelledException::class);
        $token->throwIfCancelled();
    }

    public function testOnCancelListenerFiresOnTrigger(): void
    {
        $token = new CancellationToken();
        $fired = false;

        $token->onCancel(function () use (&$fired): void {
            $fired = true;
        });

        $this->assertFalse($fired);
        $token->trigger();
        $this->assertTrue($fired);
    }

    public function testOnCancelFiresImmediatelyIfAlreadyCancelled(): void
    {
        $token = new CancellationToken();
        $token->trigger();

        $fired = false;
        $token->onCancel(function () use (&$fired): void {
            $fired = true;
        });

        $this->assertTrue($fired, 'Listener should fire immediately when registered on cancelled token');
    }

    public function testDoubleTriggerIsIdempotent(): void
    {
        $token = new CancellationToken();
        $count = 0;

        $token->onCancel(function () use (&$count): void {
            ++$count;
        });
        $token->trigger();
        $token->trigger(); // second trigger should be no-op

        $this->assertSame(1, $count);
    }

    public function testTriggerWithCustomReason(): void
    {
        $token = new CancellationToken();
        $token->trigger(CancelledException::cancelled('custom reason'));

        try {
            $token->throwIfCancelled();
            $this->fail('Should have thrown');
        } catch (CancelledException $e) {
            $this->assertSame('custom reason', $e->getMessage());
        }
    }

    // ── CancellationSource ──────────────────────────────────────────────

    public function testSourceCancelsToken(): void
    {
        $source = new CancellationSource();
        $this->assertFalse($source->isCancelled());

        $source->cancel();
        $this->assertTrue($source->isCancelled());
        $this->assertTrue($source->token->isCancelled());
    }

    public function testSourceCancelWithReason(): void
    {
        $source = new CancellationSource();
        $source->cancel('timeout');

        try {
            $source->token->throwIfCancelled();
            $this->fail('Should have thrown');
        } catch (CancelledException $e) {
            $this->assertSame('timeout', $e->getMessage());
        }
    }

    public function testSourceTokenIsReadOnly(): void
    {
        $source = new CancellationSource();
        $token = $source->token;

        // Token has no public cancel method — only trigger() which is @internal
        // Verify the token itself cannot cancel:
        $this->assertFalse($token->isCancelled());
    }

    // ── CompositeCancellation ───────────────────────────────────────────

    public function testCompositeRequiresAtLeastTwoTokens(): void
    {
        $this->expectException(EventLoopException::class);
        $this->expectExceptionCode(2061);
        $this->expectExceptionMessage('at least 2 tokens');

        new CompositeCancellation(new CancellationToken());
    }

    public function testCompositeCancelsWhenFirstSourceFires(): void
    {
        $source1 = new CancellationSource();
        $source2 = new CancellationSource();

        $composite = new CompositeCancellation($source1->token, $source2->token);

        $this->assertFalse($composite->token->isCancelled());

        $source1->cancel('first');
        $this->assertTrue($composite->token->isCancelled());
    }

    public function testCompositeCancelsWhenSecondSourceFires(): void
    {
        $source1 = new CancellationSource();
        $source2 = new CancellationSource();

        $composite = new CompositeCancellation($source1->token, $source2->token);

        $source2->cancel('second');
        $this->assertTrue($composite->token->isCancelled());
    }

    public function testCompositeWithPreCancelledToken(): void
    {
        $source1 = new CancellationSource();
        $source1->cancel('already');

        $source2 = new CancellationSource();

        $composite = new CompositeCancellation($source1->token, $source2->token);
        $this->assertTrue($composite->token->isCancelled(), 'Composite should be cancelled if any source is pre-cancelled');
    }

    public function testCompositeWithThreeTokens(): void
    {
        $s1 = new CancellationSource();
        $s2 = new CancellationSource();
        $s3 = new CancellationSource();

        $composite = new CompositeCancellation($s1->token, $s2->token, $s3->token);

        $this->assertFalse($composite->token->isCancelled());
        $s3->cancel();
        $this->assertTrue($composite->token->isCancelled());
    }
}
