<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Unit\Exception;

use KaririCode\Contract\Exception\Configuration;
use KaririCode\Contract\Exception\NotFound;
use KaririCode\Contract\Exception\Runtime;
use KaririCode\EventLoop\Core\Cancellation\CancellationSource;
use KaririCode\EventLoop\Exception\CancelledException;
use KaririCode\EventLoop\Exception\CompositeTooSmallException;
use KaririCode\EventLoop\Exception\EventLoopCode;
use KaririCode\EventLoop\Exception\InvalidDelayException;
use KaririCode\EventLoop\Exception\InvalidStreamException;
use KaririCode\EventLoop\Exception\LoopEndedWhileSuspendedException;
use KaririCode\EventLoop\Exception\LoopMisuseException;
use KaririCode\EventLoop\Exception\MainSuspendedWhileRunningException;
use KaririCode\EventLoop\Exception\OperationCancelledException;
use KaririCode\EventLoop\Exception\OperationTimedOutException;
use KaririCode\EventLoop\Exception\RunWhileRunningException;
use KaririCode\EventLoop\Exception\SignalNotCatchableException;
use KaririCode\EventLoop\Exception\SignalsUnavailableException;
use KaririCode\EventLoop\Exception\SuspensionResumedTwiceException;
use KaririCode\EventLoop\Exception\SuspensionReusedException;
use KaririCode\EventLoop\Exception\UnknownCallbackException;
use KaririCode\EventLoop\Exception\UnsupportedSignalException;
use KaririCode\EventLoop\LoopDriver;
use KaririCode\Exception\CodeBlock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(EventLoopCode::class)]
#[CoversClass(SuspensionResumedTwiceException::class)]
#[CoversClass(SuspensionReusedException::class)]
#[CoversClass(MainSuspendedWhileRunningException::class)]
#[CoversClass(LoopEndedWhileSuspendedException::class)]
#[CoversClass(RunWhileRunningException::class)]
#[CoversClass(InvalidDelayException::class)]
#[CoversClass(CompositeTooSmallException::class)]
#[CoversClass(UnknownCallbackException::class)]
#[CoversClass(InvalidStreamException::class)]
#[CoversClass(SignalsUnavailableException::class)]
#[CoversClass(SignalNotCatchableException::class)]
#[CoversClass(OperationCancelledException::class)]
#[CoversClass(OperationTimedOutException::class)]
final class ExceptionCatalogueTest extends TestCase
{
    /**
     * @return iterable<string, array{\Closure(): \Throwable, EventLoopCode, class-string, string}>
     */
    public static function factories(): iterable
    {
        yield 'resumed twice' => [static fn() => SuspensionResumedTwiceException::resumed(), EventLoopCode::SuspensionResumedTwice, Configuration::class, 'The suspension was already resumed.'];
        yield 'reused' => [static fn() => SuspensionReusedException::suspendedAgain(), EventLoopCode::SuspensionReused, Configuration::class, 'The suspension is already suspended or was used before; create one per wait.'];
        yield 'main inside loop' => [static fn() => MainSuspendedWhileRunningException::fromACallback(), EventLoopCode::MainSuspendedWhileRunning, Configuration::class, 'A loop callback cannot suspend {main} or the fiber that runs the loop; start a fiber and suspend there.'];
        yield 'loop ended' => [static fn() => LoopEndedWhileSuspendedException::beforeResume(), EventLoopCode::LoopEndedWhileSuspended, Configuration::class, 'The loop stopped, out of work or by stop(), before the suspension in {main} was resumed.'];
        yield 'reentrant run' => [static fn() => RunWhileRunningException::notReentrant(), EventLoopCode::RunWhileRunning, Configuration::class, 'run() was called while the loop is running; it is not reentrant.'];
        yield 'delay' => [static fn() => InvalidDelayException::notFiniteOrNegative(), EventLoopCode::InvalidDelay, Configuration::class, 'A timer delay or interval must be a finite number of seconds, 0 or more.'];
        yield 'composite' => [static fn() => CompositeTooSmallException::fewerThanTwo(0), EventLoopCode::CompositeTooSmall, Configuration::class, 'A composite cancellation needs at least two tokens.'];
        yield 'unknown callback' => [static fn() => UnknownCallbackException::notRegistered('delay_3'), EventLoopCode::UnknownCallback, NotFound::class, 'No callback is registered under that id.'];
        yield 'stream' => [static fn() => InvalidStreamException::notAnOpenStream(), EventLoopCode::InvalidStream, Configuration::class, 'The value is not an open stream resource.'];
        yield 'unwatchable stream' => [static fn() => InvalidStreamException::notSelectable(), EventLoopCode::InvalidStream, Configuration::class, 'stream_select() cannot watch the stream: it has no descriptor, or one numbered PHP_FD_SETSIZE or above.'];
        yield 'stream lost' => [static fn() => InvalidStreamException::noLongerSelectable('readable_3'), EventLoopCode::InvalidStream, Configuration::class, 'stream_select() can no longer watch a stream: a filter was added to it, or its descriptor was closed.'];
        yield 'no pcntl' => [static fn() => SignalsUnavailableException::noPcntl(), EventLoopCode::SignalsUnavailable, Configuration::class, 'Signal watchers need ext-pcntl, which is not loaded.'];
        yield 'uncatchable' => [static fn() => SignalNotCatchableException::onThisPlatform(9), EventLoopCode::SignalNotCatchable, Configuration::class, 'The signal cannot be caught on this platform.'];
        yield 'cancelled' => [static fn() => OperationCancelledException::onRequest(''), EventLoopCode::Cancelled, Runtime::class, 'The operation was cancelled.'];
        yield 'timed out' => [static fn() => OperationTimedOutException::after(1.5), EventLoopCode::TimedOut, Runtime::class, 'The operation was cancelled after 1.5s without finishing.'];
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
        self::assertSame('[EL_' . $code->value . '] ' . $message, $exception->getMessage());
    }

    #[Test]
    public function everyCodeHasAFactoryAndSitsInTheElBlock(): void
    {
        $used = array_map(static fn(array $row): int => $row[1]->value, iterator_to_array(self::factories()));

        self::assertEqualsCanonicalizing(array_column(EventLoopCode::cases(), 'value'), array_values(array_unique($used)), 'no orphan codes');
        self::assertSame('EL', EventLoopCode::prefix());
        self::assertEquals(new CodeBlock(2000, 2499), EventLoopCode::block());
    }

    #[Test]
    public function whatTheCallerGaveIsDataNotTextOfTheMessage(): void
    {
        $cancelled = OperationCancelledException::onRequest("closed\r\nInjected: 1");

        self::assertSame('[EL_2400] The operation was cancelled.', $cancelled->getMessage(), 'a reason cannot break the log line, nor reach it (E-047)');
        self::assertSame("closed\r\nInjected: 1", $cancelled->reason);
        self::assertSame('delay_3', UnknownCallbackException::notRegistered('delay_3')->callbackId);
        self::assertSame(['readable_3', 'writable_4'], InvalidStreamException::noLongerSelectable('readable_3', 'writable_4')->callbackIds);
        self::assertSame([], InvalidStreamException::notSelectable()->callbackIds);
        self::assertSame(1, CompositeTooSmallException::fewerThanTwo(1)->tokens);
        self::assertSame(9, SignalNotCatchableException::onThisPlatform(9)->signal);
        self::assertInstanceOf(CancelledException::class, $cancelled, 'a catch of the 5.x name keeps working');
        self::assertInstanceOf(CancelledException::class, OperationTimedOutException::after(1.0));
        self::assertInstanceOf(LoopMisuseException::class, InvalidDelayException::notFiniteOrNegative());
        self::assertInstanceOf(UnsupportedSignalException::class, SignalsUnavailableException::noPcntl());
    }

    #[Group('fail-closed')]
    #[Test]
    public function controlCharactersOfTheCallerNeverReachAMessage(): void
    {
        $hostile = "delay_1\r\nInjected: 1";
        $source = new CancellationSource();
        $source->cancel($hostile);
        $loop = new LoopDriver();

        foreach ([$source->token->throwIfCancelled(...), static fn() => $loop->enable($hostile)] as $refused) {
            try {
                $refused();
                self::fail('refused');
            } catch (OperationCancelledException|UnknownCallbackException $e) {
                self::assertDoesNotMatchRegularExpression('/[[:cntrl:]]|Injected/', $e->getMessage());
            }
        }
    }

    #[Test]
    public function timeoutSecondsAreTrimmed(): void
    {
        $timedOut = OperationTimedOutException::after(30.0);

        self::assertStringContainsString('after 30s without', $timedOut->getMessage());
        self::assertSame(30.0, $timedOut->seconds);
        self::assertStringContainsString('after 0.25s without', OperationTimedOutException::after(0.25)->getMessage());
    }
}
