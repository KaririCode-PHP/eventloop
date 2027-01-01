<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Integration;

use KaririCode\EventLoop\Core\Adapter\LoopBackend;
use KaririCode\EventLoop\Core\Adapter\NativeAdapter;
use KaririCode\EventLoop\Core\Callback\CallbackRegistry;
use KaririCode\EventLoop\Core\Signal\SignalWatcher;
use KaririCode\EventLoop\Core\Stream\StreamWatcher;
use KaririCode\EventLoop\Core\Timer\TimerScheduler;
use KaririCode\EventLoop\Exception\InvalidStreamException;
use KaririCode\EventLoop\Exception\LoopMisuseException;
use KaririCode\EventLoop\Exception\UnknownCallbackException;
use KaririCode\EventLoop\Exception\UnsupportedSignalException;
use KaririCode\EventLoop\LoopDriver;
use KaririCode\EventLoop\LoopFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(LoopDriver::class)]
#[CoversClass(LoopFactory::class)]
#[CoversClass(LoopBackend::class)]
#[CoversClass(NativeAdapter::class)]
#[CoversClass(CallbackRegistry::class)]
#[CoversClass(TimerScheduler::class)]
#[CoversClass(StreamWatcher::class)]
#[CoversClass(SignalWatcher::class)]
final class LoopDriverTest extends TestCase
{
    /** @var list<resource> */
    private array $open = [];

    protected function tearDown(): void
    {
        foreach ($this->open as $stream) {
            if (\is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    #[Test]
    public function runReturnsAtOnceWithNothingToDoAndAfterTheLastCallback(): void
    {
        $loop = LoopFactory::create();
        $loop->run();
        self::assertFalse($loop->isRunning());

        $running = null;
        $loop->delay(0.01, static function () use ($loop, &$running): void {
            $running = $loop->isRunning();
        });
        $loop->run();

        self::assertTrue($running);
        self::assertFalse($loop->isRunning());
        self::assertSame('native', $loop->adapterName);
    }

    #[Test]
    public function callbacksRunInLoopOrder(): void
    {
        $loop = new LoopDriver();
        $order = [];
        $loop->delay(0.0, static function () use (&$order, $loop): void {
            $order[] = 'delay';
            $loop->queue(static function () use (&$order): void {
                $order[] = 'microtask after delay';
            });
        });
        $loop->defer(static function () use (&$order, $loop): void {
            $order[] = 'defer';
            $loop->defer(static function () use (&$order): void {
                $order[] = 'deferred by a defer: next tick';
            });
        });
        $loop->queue(static function () use (&$order): void {
            $order[] = 'microtask queued before run';
        });

        $loop->run();

        self::assertSame(['microtask queued before run', 'defer', 'delay', 'microtask after delay', 'deferred by a defer: next tick'], $order);
    }

    #[Test]
    public function aDelayRunsOnceAndARepeatUntilCancelled(): void
    {
        $loop = new LoopDriver();
        $delays = 0;
        $repeats = 0;
        $repeat = $loop->repeat(0.001, static function () use (&$repeats): void {
            ++$repeats;
        });
        $loop->delay(0.001, static function () use (&$delays): void {
            ++$delays;
        });
        $loop->delay(0.05, static fn() => $loop->cancel($repeat));

        $loop->run();

        self::assertSame(1, $delays);
        self::assertGreaterThan(2, $repeats);
        self::assertSame(0, $loop->activeTimerCount);
    }

    #[Test]
    public function idsNameTheirKind(): void
    {
        $loop = new LoopDriver();
        [$a] = $this->pair();

        $ids = [
            $loop->delay(1.0, static fn(): null => null),
            $loop->repeat(1.0, static fn(): null => null),
            $loop->defer(static fn(): null => null),
            $loop->onReadable($a, static fn(): null => null),
            $loop->onWritable($a, static fn(): null => null),
        ];

        self::assertSame(['delay_1', 'repeat_2', 'defer_3', 'readable_4', 'writable_5'], $ids);
    }

    #[Test]
    public function aOneShotCallbackIsUnregisteredBeforeItRuns(): void
    {
        $loop = new LoopDriver();
        $id = '';
        $id = $loop->delay(0.0, static function () use ($loop, &$id): void {
            $loop->cancel($id); // a no-op: it is already gone

            try {
                $loop->enable($id);
            } catch (UnknownCallbackException) {
                $loop->queue(static fn(): null => null);
            }
        });

        $loop->run();
        $loop->disable($id); // releasing a callback that is gone is a no-op

        $this->expectException(UnknownCallbackException::class);
        $loop->reference($id);
    }

    #[Test]
    public function aDisabledTimerNeitherRunsNorKeepsTheLoopAlive(): void
    {
        $loop = new LoopDriver();
        $fired = false;
        $id = $loop->delay(0.0, static function () use (&$fired): void {
            $fired = true;
        });
        $loop->disable($id);
        $loop->disable($id); // twice changes nothing

        $started = hrtime(true);
        $loop->run();

        self::assertFalse($fired);
        self::assertLessThan(0.5, (hrtime(true) - $started) / 1e9);
        self::assertSame(0, $loop->activeTimerCount, 'disabling takes it off the scheduler');
    }

    #[Test]
    public function enablingAnEnabledCallbackChangesNothing(): void
    {
        $loop = new LoopDriver();
        $runs = [];
        $id = $loop->delay(0.0, static function () use (&$runs): void {
            $runs[] = 'ran';
        });

        $loop->enable($id);
        $loop->run();

        self::assertCount(1, $runs, 'armed once');
    }

    #[Test]
    public function theBackendItIsGivenIsTheOneItDrives(): void
    {
        $backend = LoopBackend::native();
        $loop = new LoopDriver($backend);

        $id = $loop->delay(10.0, static fn(): null => null);

        self::assertCount(1, $backend->timers, 'registered on the scheduler passed in');
        $loop->cancel($id);
        self::assertCount(0, $backend->timers);
    }

    #[Test]
    public function enablingADelayStartsItsFullDelayAgain(): void
    {
        $loop = new LoopDriver();
        $firedAt = null;
        $id = $loop->delay(0.05, static function () use (&$firedAt): void {
            $firedAt = hrtime(true);
        });
        $loop->disable($id);
        usleep(60_000); // past the original due time

        $enabledAt = hrtime(true);
        $loop->enable($id);
        $loop->enable($id); // twice changes nothing
        $loop->run();

        self::assertNotNull($firedAt);
        self::assertGreaterThanOrEqual(0.045, ($firedAt - $enabledAt) / 1e9);
        self::assertSame(0, $loop->activeTimerCount);
    }

    #[Test]
    public function aDisabledRepeatPausesAndResumes(): void
    {
        $loop = new LoopDriver();
        $runs = 0;
        $repeat = $loop->repeat(0.001, static function () use (&$runs): void {
            ++$runs;
        });
        $loop->disable($repeat);
        $loop->delay(0.03, static function () use ($loop, $repeat, &$runs): void {
            self::assertSame(0, $runs, 'it did not run while disabled');
            $loop->enable($repeat);
            $loop->delay(0.03, static fn() => $loop->cancel($repeat));
        });

        $loop->run();

        self::assertGreaterThan(0, $runs);
    }

    #[Test]
    public function aDisabledDeferRunsOnlyAfterEnable(): void
    {
        $loop = new LoopDriver();
        $runs = 0;
        $defer = $loop->defer(static function () use (&$runs): void {
            ++$runs;
        });
        $loop->disable($defer);
        $loop->run();
        self::assertSame(0, $runs, 'the queued tick is skipped');

        $loop->enable($defer);
        $loop->run();
        self::assertSame(1, $runs);
    }

    #[Test]
    public function anUnreferencedCallbackRunsButDoesNotKeepTheLoopAlive(): void
    {
        $loop = new LoopDriver();
        $runs = 0;
        $repeat = $loop->repeat(0.001, static function () use (&$runs): void {
            ++$runs;
        });
        $loop->unreference($repeat);
        $loop->delay(0.03, static fn(): null => null);

        $loop->run();

        self::assertGreaterThan(0, $runs, 'it ran while the delay kept the loop alive');
        self::assertSame(1, $loop->activeTimerCount, 'and is still registered');

        $loop->reference($repeat);
        $loop->delay(0.01, static fn() => $loop->cancel($repeat));
        $loop->run();
        self::assertSame(0, $loop->activeTimerCount);
    }

    #[Test]
    public function releasingAnUnknownIdIsANoOpButReactivatingOneIsReported(): void
    {
        $loop = new LoopDriver();
        $loop->cancel('delay_404');
        $loop->disable('delay_404');
        $loop->unreference('delay_404');

        foreach (['enable', 'reference'] as $operation) {
            try {
                $loop->{$operation}('delay_404');
                self::fail($operation);
            } catch (UnknownCallbackException $e) {
                self::assertSame(2050, $e->getCode());
            }
        }
    }

    #[Test]
    public function severalCallbacksCanReadOneStream(): void
    {
        $loop = new LoopDriver();
        [$a, $b] = $this->pair();
        $calls = [];
        $first = '';
        $first = $loop->onReadable($a, static function (mixed $stream) use (&$calls, $loop, &$first): void {
            self::assertIsResource($stream);
            $calls[] = 'first:' . fread($stream, 4);
            $loop->cancel($first);
        });
        $loop->onReadable($a, static function ($stream) use (&$calls, $loop): void {
            $calls[] = 'second';
            $loop->cancel('readable_2');
        });
        fwrite($b, 'ping');

        $loop->run();

        self::assertSame(['first:ping', 'second'], $calls, 'both ran, then the loop ended: nothing was left dangling');
        self::assertSame(0, $loop->activeStreamCount);
    }

    #[Test]
    public function aStreamCallbackWaitsAcrossTicksForItsStream(): void
    {
        $loop = new LoopDriver();
        [$a, $b] = $this->pair();
        $read = [];
        $id = '';
        $id = $loop->onReadable($a, static function (mixed $stream) use (&$read, $loop, &$id): void {
            self::assertIsResource($stream);
            $read[] = fread($stream, 16);
            $loop->cancel($id);
        });
        $loop->delay(0.12, static fn() => fwrite($b, 'late')); // a few idle ticks first

        $loop->run();

        self::assertSame(['late'], $read, 'an open stream keeps its callback from tick to tick');
    }

    #[Test]
    public function aWritableStreamRunsItsCallback(): void
    {
        $loop = new LoopDriver();
        [$a] = $this->pair();
        $written = 0;
        $id = '';
        $id = $loop->onWritable($a, static function (mixed $stream) use (&$written, $loop, &$id): void {
            self::assertIsResource($stream);
            $written = (int) fwrite($stream, 'pong');
            $loop->cancel($id);
        });

        $loop->run();

        self::assertSame(4, $written);
    }

    #[Test]
    public function closingAWatchedStreamCancelsItsCallbacks(): void
    {
        $loop = new LoopDriver();
        [$a, $b] = $this->pair();
        $reads = 0;
        $loop->onReadable($a, static function (mixed $stream) use (&$reads): void {
            self::assertIsResource($stream);
            ++$reads;
            fread($stream, 16);
            fclose($stream);
        });
        $loop->onWritable($a, static fn(): null => null);
        fwrite($b, 'bye');

        $started = hrtime(true);
        $loop->run();

        self::assertSame(1, $reads);
        self::assertSame(0, $loop->activeStreamCount);
        self::assertLessThan(1.0, (hrtime(true) - $started) / 1e9, 'the closed stream did not keep the loop alive');
    }

    #[Group('fail-closed')]
    #[Test]
    public function aClosedStreamCannotBeEnabledAgain(): void
    {
        $loop = new LoopDriver();
        [$a] = $this->pair();
        $id = $loop->onReadable($a, static fn(): null => null);
        $loop->disable($id);
        fclose($a);

        try {
            $loop->enable($id);
            self::fail('refused');
        } catch (InvalidStreamException) {
        }

        $loop->run(); // the disabled callback does not hold the loop
        self::assertSame(0, $loop->activeStreamCount);
        $loop->cancel($id);
    }

    #[Test]
    public function aStreamClosedWhileItsCallbackIsDisabledIsForgotten(): void
    {
        $loop = new LoopDriver();
        [$a] = $this->pair();
        $connection = new \stdClass();
        $held = \WeakReference::create($connection);
        $id = $loop->onReadable($a, static fn(): \stdClass => $connection);
        unset($connection);
        $loop->disable($id); // the consumer is behind
        $loop->run();
        self::assertNotNull($held->get(), 'while the stream is open the callback can be enabled again');

        fclose($a);
        $loop->run();

        self::assertNull($held->get(), 'nothing holds a connection that is gone');
        $this->expectException(UnknownCallbackException::class);
        $loop->enable($id);
    }

    #[Group('fail-closed')]
    #[Test]
    public function aRefusedRegistrationLeavesNothingBehind(): void
    {
        $loop = new LoopDriver();

        try {
            $loop->delay(-1.0, static fn(): null => null);
            self::fail('refused');
        } catch (LoopMisuseException $e) {
            self::assertSame(2100, $e->getCode());
        }

        $closed = fopen('php://memory', 'r');
        self::assertIsResource($closed);
        fclose($closed);
        $memory = fopen('php://memory', 'w+'); // open, but nothing select can wait for
        self::assertIsResource($memory);
        $this->open[] = $memory;

        foreach ([$closed, $memory] as $stream) {
            foreach ([$loop->onReadable(...), $loop->onWritable(...)] as $register) {
                try {
                    $register($stream, static fn(): null => null);
                    self::fail('refused');
                } catch (InvalidStreamException) {
                }
            }
        }

        $started = hrtime(true);
        $loop->run();
        self::assertLessThan(0.5, (hrtime(true) - $started) / 1e9, 'no dangling entry keeps the loop alive');

        $this->expectException(UnknownCallbackException::class);
        $loop->enable('delay_1');
    }

    #[RequiresFunction('posix_kill')]
    #[Test]
    public function aSignalCallbackRunsOnTheLoop(): void
    {
        $loop = new LoopDriver();
        $received = [];
        $id = '';
        $id = $loop->onSignal(\SIGUSR1, static function (int $signal) use (&$received, $loop, &$id): void {
            $received[] = $signal;
            $loop->cancel($id);
        });
        $loop->defer(static fn() => posix_kill(posix_getpid(), \SIGUSR1));

        $loop->run();

        self::assertSame([\SIGUSR1], $received);
        self::assertSame(0, $loop->activeSignalCount);
        self::assertSame(\SIG_DFL, pcntl_signal_get_handler(\SIGUSR1), 'the previous handler is back');
    }

    #[Group('fail-closed')]
    #[RequiresFunction('pcntl_signal')]
    #[Test]
    public function anUncatchableSignalIsRefused(): void
    {
        $loop = new LoopDriver();

        $this->expectException(UnsupportedSignalException::class);
        $loop->onSignal(\SIGKILL, static fn(): null => null);
    }

    #[Test]
    public function theErrorHandlerReceivesWhatCallbacksThrowAndCanBeCleared(): void
    {
        $loop = new LoopDriver();
        $errors = [];
        $loop->handleErrorsWith(static function (\Throwable $error) use (&$errors): void {
            $errors[] = $error->getMessage();
        });
        $loop->delay(0.0, static fn(): never => throw new \RuntimeException('first'));
        $loop->defer(static fn(): never => throw new \RuntimeException('second'));
        $loop->run();

        self::assertSame(['second', 'first'], $errors);

        $loop->handleErrorsWith(null);
        $loop->defer(static fn(): never => throw new \RuntimeException('unhandled'));

        try {
            $loop->run();
            self::fail('without a handler it leaves run()');
        } catch (\RuntimeException $e) {
            self::assertSame('unhandled', $e->getMessage());
        }

        self::assertFalse($loop->isRunning(), 'an exception does not leave the loop marked as running');
    }

    #[Test]
    public function afterAnExceptionRunGoesOnWithTheDeferredCallbacksAndReturns(): void
    {
        $loop = new LoopDriver();
        $ran = [];
        $loop->defer(static fn(): never => throw new \RuntimeException('mail server down'));
        $loop->defer(static function () use (&$ran): void {
            $ran[] = 'second';
        });
        $loop->defer(static function () use (&$ran): void {
            $ran[] = 'third';
        });
        self::runUntilItFails($loop);
        self::assertSame([], $ran);

        self::assertTrue(self::runReturnsByItself($loop), 'nothing is left to wait for');
        self::assertSame(['second', 'third'], $ran);
    }

    #[Test]
    public function aRepeatThatThrowsKeepsRepeating(): void
    {
        $loop = new LoopDriver();
        $runs = 0;
        $repeat = '';
        $repeat = $loop->repeat(0.001, static function () use ($loop, &$runs, &$repeat): void {
            if (++$runs === 3) {
                $loop->cancel($repeat);

                return;
            }

            throw new \RuntimeException('mail server down');
        });
        self::runUntilItFails($loop);
        self::runUntilItFails($loop);

        self::assertTrue(self::runReturnsByItself($loop));
        self::assertSame(3, $runs);
        self::assertSame(0, $loop->activeTimerCount);
    }

    #[Test]
    public function afterAnExceptionTheOtherReadyStreamsAreStillRead(): void
    {
        $loop = new LoopDriver();
        [$a, $b] = $this->pair();
        [$c, $d] = $this->pair();
        $read = [];
        $loop->onReadable($a, static function (mixed $stream): never {
            self::assertIsResource($stream);
            fclose($stream);

            throw new \RuntimeException('bad request');
        });
        $loop->onReadable($c, static function (mixed $stream) use (&$read): void {
            self::assertIsResource($stream);
            $read[] = fread($stream, 16);
            fclose($stream);
        });
        fwrite($b, 'one');
        fwrite($d, 'two');
        self::runUntilItFails($loop);
        self::assertSame([], $read);

        self::assertTrue(self::runReturnsByItself($loop));
        self::assertSame(['two'], $read);
        self::assertSame(0, $loop->activeStreamCount);
    }

    #[RequiresFunction('posix_kill')]
    #[Test]
    public function afterAnExceptionTheOtherSignalCallbacksStillRun(): void
    {
        $loop = new LoopDriver();
        $received = [];
        [$failing, $second] = ['', ''];
        $failing = $loop->onSignal(\SIGUSR1, static function () use ($loop, &$failing): never {
            $loop->cancel($failing);

            throw new \RuntimeException('mail server down');
        });
        $second = $loop->onSignal(\SIGUSR1, static function (int $signal) use ($loop, &$second, &$received): void {
            $received[] = $signal;
            $loop->cancel($second);
        });
        $loop->defer(static fn() => posix_kill(posix_getpid(), \SIGUSR1));
        self::runUntilItFails($loop);
        self::assertSame([], $received);

        self::assertTrue(self::runReturnsByItself($loop), 'the callback that waited for the signal received it');
        self::assertSame([\SIGUSR1], $received);
        self::assertSame(\SIG_DFL, pcntl_signal_get_handler(\SIGUSR1), 'the previous handler is back');
    }

    #[Test]
    public function microtasksQueuedByAFailingCallbackStillRun(): void
    {
        $loop = new LoopDriver();
        $ran = [];
        $loop->defer(static function () use ($loop, &$ran): never {
            $loop->queue(static function () use (&$ran): void {
                $ran[] = 'microtask';
            });

            throw new \RuntimeException('boom');
        });

        try {
            $loop->run();
        } catch (\RuntimeException) {
        }

        self::assertSame(['microtask'], $ran);
    }

    #[Test]
    public function aMicrotaskThatThrowsLeavesTheRestQueued(): void
    {
        $loop = new LoopDriver();
        $ran = [];
        $loop->queue(static fn(): never => throw new \RuntimeException('first'));
        $loop->queue(static function () use (&$ran): void {
            $ran[] = 'second';
        });

        try {
            $loop->run();
            self::fail('the first microtask throws');
        } catch (\RuntimeException) {
        }

        self::assertSame([], $ran);
        $loop->run();
        self::assertSame(['second'], $ran);
    }

    #[Test]
    public function microtasksQueuedByMicrotasksRunInTheSameDrain(): void
    {
        $loop = new LoopDriver();
        $order = [];
        $loop->defer(static function () use ($loop, &$order): void {
            $loop->queue(static function () use ($loop, &$order): void {
                $order[] = 'outer';
                $loop->queue(static function () use (&$order): void {
                    $order[] = 'inner';
                });
            });
            $order[] = 'callback';
        });

        $loop->run();

        self::assertSame(['callback', 'outer', 'inner'], $order);
    }

    #[Test]
    public function suspensionsWaitOnThisLoopInMainAndInAFiber(): void
    {
        $loop = new LoopDriver();
        $main = $loop->createSuspension();
        $loop->delay(0.01, static fn() => $main->resume('main'));

        self::assertSame('main', $main->suspend(), 'suspend() in {main} ran this loop');
        self::assertNotSame($main, $loop->createSuspension(), 'a new suspension per call');

        $got = [];
        $fiber = new \Fiber(static function () use ($loop, &$got): void {
            $suspension = $loop->createSuspension();
            $loop->delay(0.01, static fn() => $suspension->resume('fiber'));
            $got[] = $suspension->suspend();
        });
        $fiber->start();
        $loop->run();

        self::assertSame(['fiber'], $got);
        self::assertTrue($fiber->isTerminated());
    }

    #[Group('fail-closed')]
    #[Test]
    public function runIsNotReentrant(): void
    {
        $loop = new LoopDriver();
        $caught = null;
        $loop->defer(static function () use ($loop, &$caught): void {
            try {
                $loop->run();
            } catch (LoopMisuseException $e) {
                $caught = $e->getCode();
            }
        });

        $loop->run();

        self::assertSame(2004, $caught);
    }

    #[Group('fail-closed')]
    #[Test]
    public function afterStopACallbackCannotRunTheLoopEither(): void
    {
        $loop = new LoopDriver();
        $codes = [];
        $loop->defer(static function () use ($loop, &$codes): void {
            $loop->stop();
            self::assertTrue($loop->isRunning(), 'until run() returns');

            foreach ([$loop->run(...), $loop->createSuspension()->suspend(...)] as $runsTheLoop) {
                $codes[] = self::codeOfTheMisuse($runsTheLoop);
            }
        });

        $loop->run();

        self::assertSame([2004, 2002], $codes, 'run() has not returned yet');
        self::assertFalse($loop->isRunning());
    }

    #[Group('fail-closed')]
    #[Test]
    public function aCallbackCannotParkTheFiberTheLoopRunsIn(): void
    {
        $loop = new LoopDriver();
        $early = $loop->createSuspension(); // made before run()
        $codes = [];
        $others = 0;
        $loop->defer(static function () use ($loop, $early, &$codes): void {
            foreach ([$early, $loop->createSuspension()] as $suspension) {
                $codes[] = self::codeOfTheMisuse($suspension->suspend(...));
            }
        });
        $loop->delay(0.001, static function () use (&$others): void {
            ++$others;
        });

        $fiber = new \Fiber($loop->run(...));
        $fiber->start();

        self::assertTrue($fiber->isTerminated(), 'the loop ran to its end');
        self::assertSame([2002, 2002], $codes);
        self::assertSame(1, $others);
    }

    #[Test]
    public function aCallbackWaitsInAFiberOfItsOwn(): void
    {
        $loop = new LoopDriver();
        $got = [];
        $inMain = $loop->run(...);
        $inAFiber = static fn(): mixed => (new \Fiber($loop->run(...)))->start();

        foreach (['the loop runs in {main}' => $inMain, 'the loop runs in a fiber' => $inAFiber] as $where => $run) {
            $loop->defer(static function () use ($loop, $where, &$got): void {
                (new \Fiber(static function () use ($loop, $where, &$got): void {
                    $suspension = $loop->createSuspension();
                    $loop->delay(0.001, static fn() => $suspension->resume($where));
                    $got[] = $suspension->suspend();
                }))->start();
            });
            $run();
        }

        self::assertSame(['the loop runs in {main}', 'the loop runs in a fiber'], $got);
    }

    #[Test]
    public function aFiberThatRanTheLoopCanWaitOnItAfterwards(): void
    {
        $loop = new LoopDriver();
        $got = [];
        $fiber = new \Fiber(static function () use ($loop, &$got): void {
            $loop->run();
            $suspension = $loop->createSuspension();
            $loop->delay(0.001, static fn() => $suspension->resume('approved'));
            $got[] = $suspension->suspend();
        });
        $fiber->start();

        $loop->run();

        self::assertSame(['approved'], $got);
    }

    /** @return iterable<string, array{\Closure(LoopDriver, \Closure(): void): mixed}> */
    public static function waysToResumeMain(): iterable
    {
        yield 'from a deferred callback' => [static fn(LoopDriver $loop, \Closure $resume): string => $loop->defer($resume)];
        yield 'from a timer' => [static fn(LoopDriver $loop, \Closure $resume): string => $loop->delay(0.0, $resume)];
        yield 'from a microtask' => [static fn(LoopDriver $loop, \Closure $resume) => $loop->queue($resume)];
    }

    /** @param \Closure(LoopDriver, \Closure(): void): mixed $register */
    #[DataProvider('waysToResumeMain')]
    #[Test]
    public function mainGoesOnAsSoonAsItIsResumed(\Closure $register): void
    {
        $loop = new LoopDriver();
        [$a] = $this->pair();
        $loop->onReadable($a, static fn(): null => null); // something else to wait for
        $started = hrtime(true);

        for ($waits = 0; $waits < 10; ++$waits) {
            $suspension = $loop->createSuspension();
            $register($loop, static fn() => $suspension->resume());
            $suspension->suspend();
        }

        self::assertLessThan(0.25, (hrtime(true) - $started) / 1e9, 'without the 50 ms wait of a tick each time');
    }

    #[Test]
    public function stopEndsRunAfterTheCurrentTick(): void
    {
        $loop = new LoopDriver();
        $runs = 0;
        $loop->repeat(0.001, static function () use ($loop, &$runs): void {
            ++$runs;
            $loop->stop();
        });

        $loop->run();
        self::assertSame(1, $runs);

        $loop->run(); // the repeat is still there: run() goes on
        self::assertSame(2, $runs);
    }

    #[Test]
    public function stopDoesNothingWhenTheLoopIsNotRunning(): void
    {
        $loop = new LoopDriver();
        $ran = [];
        $loop->delay(0.001, static function () use (&$ran): void {
            $ran[] = 'delay';
        });

        $loop->stop();
        $loop->run();

        self::assertSame(['delay'], $ran, 'a stop() from before does not end this run()');
    }

    #[Test]
    public function countsFollowTheWatchers(): void
    {
        $loop = new LoopDriver();
        [$a] = $this->pair();

        $timer = $loop->delay(10.0, static fn(): null => null);
        $stream = $loop->onReadable($a, static fn(): null => null);

        self::assertSame([1, 1, 0], [$loop->activeTimerCount, $loop->activeStreamCount, $loop->activeSignalCount]);

        $loop->cancel($timer);
        $loop->cancel($stream);
        self::assertSame([0, 0], [$loop->activeTimerCount, $loop->activeStreamCount]);
    }

    /** @param \Closure(): mixed $misuse */
    private static function codeOfTheMisuse(\Closure $misuse): ?int
    {
        try {
            $misuse();
        } catch (LoopMisuseException $e) {
            return $e->getCode();
        }

        return null;
    }

    private static function runUntilItFails(LoopDriver $loop): void
    {
        try {
            self::runReturnsByItself($loop);
            self::fail('without a handler the exception leaves run()');
        } catch (\RuntimeException) {
        }
    }

    /** Whether run() ended because nothing was left, not because the guard stopped a loop that never would. */
    private static function runReturnsByItself(LoopDriver $loop): bool
    {
        $stopped = false;
        $guard = $loop->delay(1.0, static function () use ($loop, &$stopped): void {
            $stopped = true;
            $loop->stop();
        });
        $loop->unreference($guard);

        try {
            $loop->run();
        } finally {
            $loop->cancel($guard);
        }

        return !$stopped;
    }

    /** @return array{resource, resource} */
    private function pair(): array
    {
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        $this->open[] = $pair[0];
        $this->open[] = $pair[1];

        return [$pair[0], $pair[1]];
    }

    /** The id of each callback to cancel is on the exception; before, an application had to try every stream. */
    #[Group('fail-closed')]
    #[Test]
    public function runNamesTheCallbacksOfAStreamThatItCanNoLongerWatch(): void
    {
        [$a] = $this->pair();
        [$c, $d] = $this->pair();
        $loop = new LoopDriver();
        $read = [];
        $filtered = $loop->onReadable($a, static fn(): null => null);
        $loop->onReadable($c, static function (mixed $stream) use (&$read, $loop): void {
            self::assertIsResource($stream);
            $read[] = fread($stream, 16);

            if (\count($read) === 2) {
                $loop->stop();
            }
        });
        stream_filter_append($a, 'string.rot13');
        fwrite($d, 'order 1042');

        try {
            $loop->run();
            self::fail('the stream is reported');
        } catch (InvalidStreamException $lost) {
            self::assertSame([$filtered], $lost->callbackIds);
            array_map($loop->cancel(...), $lost->callbackIds);
        }

        fwrite($d, 'order 1043');
        $loop->run();
        self::assertSame(['order 1042', 'order 1043'], $read);
    }
}
