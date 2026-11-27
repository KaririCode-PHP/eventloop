<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Unit\Exception;

use KaririCode\Contract\Exception\Configuration;
use KaririCode\Contract\Exception\NotFound;
use KaririCode\Contract\Exception\Runtime;
use KaririCode\EventLoop\Exception\CancelledException;
use KaririCode\EventLoop\Exception\EventLoopCode;
use KaririCode\EventLoop\Exception\InvalidStreamException;
use KaririCode\EventLoop\Exception\LoopMisuseException;
use KaririCode\EventLoop\Exception\UnknownCallbackException;
use KaririCode\EventLoop\Exception\UnsupportedSignalException;
use KaririCode\Exception\CodeBlock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(EventLoopCode::class)]
#[CoversClass(LoopMisuseException::class)]
#[CoversClass(UnknownCallbackException::class)]
#[CoversClass(InvalidStreamException::class)]
#[CoversClass(UnsupportedSignalException::class)]
#[CoversClass(CancelledException::class)]
final class ExceptionCatalogueTest extends TestCase
{
    /**
     * @return iterable<string, array{\Closure(): \Throwable, EventLoopCode, class-string, string}>
     */
    public static function factories(): iterable
    {
        yield 'resumed twice' => [static fn() => LoopMisuseException::suspensionResumedTwice(), EventLoopCode::SuspensionResumedTwice, Configuration::class, 'The suspension was already resumed.'];
        yield 'reused' => [static fn() => LoopMisuseException::suspensionReused(), EventLoopCode::SuspensionReused, Configuration::class, 'already suspended or was used before; create one per wait.'];
        yield 'main inside loop' => [static fn() => LoopMisuseException::mainSuspendedWhileRunning(), EventLoopCode::MainSuspendedWhileRunning, Configuration::class, 'suspend from a fiber.'];
        yield 'loop ended' => [static fn() => LoopMisuseException::loopEndedWhileSuspended(), EventLoopCode::LoopEndedWhileSuspended, Configuration::class, 'before the suspension in {main} was resumed.'];
        yield 'reentrant run' => [static fn() => LoopMisuseException::runWhileRunning(), EventLoopCode::RunWhileRunning, Configuration::class, 'it is not reentrant.'];
        yield 'delay' => [static fn() => LoopMisuseException::invalidDelay(), EventLoopCode::InvalidDelay, Configuration::class, 'a finite number of seconds, 0 or more.'];
        yield 'composite' => [static fn() => LoopMisuseException::compositeTooSmall(0), EventLoopCode::CompositeTooSmall, Configuration::class, 'at least two tokens; 0 given.'];
        yield 'unknown callback' => [static fn() => UnknownCallbackException::notRegistered('delay_3'), EventLoopCode::UnknownCallback, NotFound::class, 'No callback is registered under "delay_3".'];
        yield 'stream' => [static fn() => InvalidStreamException::notAnOpenStream(), EventLoopCode::InvalidStream, Configuration::class, 'not an open stream resource.'];
        yield 'no pcntl' => [static fn() => UnsupportedSignalException::signalsUnavailable(), EventLoopCode::SignalsUnavailable, Configuration::class, 'need ext-pcntl, which is not loaded.'];
        yield 'uncatchable' => [static fn() => UnsupportedSignalException::notCatchable(9), EventLoopCode::SignalNotCatchable, Configuration::class, 'Signal 9 cannot be caught on this platform.'];
        yield 'cancelled' => [static fn() => CancelledException::cancelled(), EventLoopCode::Cancelled, Runtime::class, 'The operation was cancelled.'];
        yield 'timed out' => [static fn() => CancelledException::timedOut(1.5), EventLoopCode::TimedOut, Runtime::class, 'cancelled after 1.5s without finishing.'];
    }

    /**
     * @param \Closure(): \Throwable $factory
     * @param class-string           $family
     */
    #[Test]
    #[DataProvider('factories')]
    public function everyFactoryCarriesItsCodeFamilyAndPrefixedMessage(\Closure $factory, EventLoopCode $code, string $family, string $message): void
    {
        $exception = $factory();

        self::assertInstanceOf($family, $exception);
        self::assertSame($code->value, $exception->getCode());
        self::assertTrue(property_exists($exception, 'errorCode'));
        self::assertSame($code, $exception->errorCode);
        self::assertStringStartsWith('[EL_' . $code->value . '] ', $exception->getMessage());
        self::assertStringContainsString($message, $exception->getMessage());
    }

    #[Test]
    public function everyCodeHasAFactoryAndSitsInTheElBlock(): void
    {
        $used = array_map(static fn(array $row): EventLoopCode => $row[1], iterator_to_array(self::factories()));

        self::assertEqualsCanonicalizing(EventLoopCode::cases(), array_values($used), 'one factory per code, no orphan codes');
        self::assertSame('EL', EventLoopCode::prefix());
        self::assertEquals(new CodeBlock(2000, 2499), EventLoopCode::block());
    }

    #[Test]
    public function quotedValuesCannotBreakTheLogLine(): void
    {
        $message = CancelledException::cancelled("closed\r\nInjected: 1")->getMessage();

        self::assertStringNotContainsString("\n", $message);
        self::assertStringContainsString('"closed\r\nInjected: 1"', $message);
    }

    #[Test]
    public function timeoutSecondsAreTrimmed(): void
    {
        self::assertStringContainsString('after 30s without', CancelledException::timedOut(30.0)->getMessage());
        self::assertStringContainsString('after 0.25s without', CancelledException::timedOut(0.25)->getMessage());
    }
}
