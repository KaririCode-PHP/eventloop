<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Unit;

use KaririCode\EventLoop\Exception\AdapterUnavailableException;
use KaririCode\EventLoop\Exception\CancelledException;
use KaririCode\EventLoop\Exception\EventLoopException;
use KaririCode\EventLoop\Exception\InvalidCallbackException;
use KaririCode\EventLoop\Exception\InvalidStreamException;
use KaririCode\EventLoop\Exception\LoopNotRunningException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(EventLoopException::class)]
#[CoversClass(AdapterUnavailableException::class)]
#[CoversClass(InvalidStreamException::class)]
#[CoversClass(LoopNotRunningException::class)]
#[CoversClass(InvalidCallbackException::class)]
#[CoversClass(CancelledException::class)]
final class ExceptionTest extends TestCase
{
    public function testAdapterUnavailableException(): void
    {
        $exception = AdapterUnavailableException::unavailable('swoole');

        self::assertInstanceOf(EventLoopException::class, $exception);
        self::assertSame(2400, $exception->getCode());
        self::assertStringContainsString('swoole', $exception->getMessage());
    }

    public function testInvalidStreamException(): void
    {
        $exception = InvalidStreamException::invalid();

        self::assertInstanceOf(EventLoopException::class, $exception);
        self::assertSame(2200, $exception->getCode());
        self::assertStringContainsString('stream', strtolower($exception->getMessage()));
    }

    public function testInvalidStreamExceptionCustomMessage(): void
    {
        $exception = InvalidStreamException::invalid('Custom reason');

        self::assertSame('Custom reason', $exception->getMessage());
        self::assertSame(2200, $exception->getCode());
    }

    public function testLoopNotRunningException(): void
    {
        $exception = LoopNotRunningException::notRunning();

        self::assertInstanceOf(EventLoopException::class, $exception);
        self::assertSame(2000, $exception->getCode());
        self::assertStringContainsString('not running', $exception->getMessage());
    }

    public function testBaseExceptionIsAnAbstractRuntimeException(): void
    {
        $reflection = new \ReflectionClass(EventLoopException::class);

        // Abstract so that only subclasses, each with one contract family, are thrown
        self::assertTrue($reflection->isAbstract());
        self::assertTrue($reflection->isSubclassOf(\RuntimeException::class));
    }

    public function testInvalidCallbackException(): void
    {
        $exception = InvalidCallbackException::notFound('delay_42');

        self::assertInstanceOf(EventLoopException::class, $exception);
        self::assertSame(2050, $exception->getCode());
        self::assertStringContainsString('delay_42', $exception->getMessage());
    }

    public function testCancelledException(): void
    {
        $exception = CancelledException::cancelled();

        self::assertInstanceOf(EventLoopException::class, $exception);
        self::assertSame(2060, $exception->getCode());
        self::assertStringContainsString('cancelled', strtolower($exception->getMessage()));
    }

    public function testCancelledExceptionCustomReason(): void
    {
        $exception = CancelledException::cancelled('timeout expired');

        self::assertSame('timeout expired', $exception->getMessage());
        self::assertSame(2060, $exception->getCode());
    }

    public function testErrorCodeRangesDoNotOverlap(): void
    {
        $codes = [
            'LoopNotRunning' => 2000,
            'InvalidCallback' => 2050,
            'CancelledException' => 2060,
            'InvalidStream' => 2200,
            'AdapterUnavailable' => 2400,
        ];

        $unique = array_unique(array_values($codes));
        self::assertCount(count($codes), $unique, 'Error codes must not overlap');
    }
}
