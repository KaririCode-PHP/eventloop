<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Unit\Core\Signal;

use KaririCode\EventLoop\Core\Signal\SignalWatcher;
use KaririCode\EventLoop\Exception\SignalNotCatchableException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(SignalWatcher::class)]
#[RequiresFunction('pcntl_signal')]
#[RequiresFunction('posix_kill')]
final class SignalWatcherTest extends TestCase
{
    protected function tearDown(): void
    {
        pcntl_signal(\SIGUSR1, \SIG_DFL);
        pcntl_signal(\SIGUSR2, \SIG_DFL);
    }

    #[Test]
    public function callbacksRunOnTheLoopNotInsideTheHandler(): void
    {
        $watcher = new SignalWatcher();
        $calls = [];
        $watcher->add(\SIGUSR1, 'signal_1', static function (int $signal) use (&$calls): void {
            $calls[] = $signal;
        });

        posix_kill(posix_getpid(), \SIGUSR1);
        pcntl_signal_dispatch(); // what an async-signal interrupt would do
        self::assertSame([], $calls, 'the handler only records the signal');

        $watcher->processPending();
        self::assertSame([\SIGUSR1], $calls);

        $watcher->processPending();
        self::assertSame([\SIGUSR1], $calls, 'each arrival runs the callbacks once');
    }

    #[Test]
    public function everyCallbackOfASignalRunsInOrderAndOthersDoNot(): void
    {
        $watcher = new SignalWatcher();
        $calls = [];
        $watcher->add(\SIGUSR1, 'signal_1', static function () use (&$calls): void {
            $calls[] = 'usr1 first';
        });
        $watcher->add(\SIGUSR1, 'signal_2', static function () use (&$calls): void {
            $calls[] = 'usr1 second';
        });
        $watcher->add(\SIGUSR2, 'signal_3', static function () use (&$calls): void {
            $calls[] = 'usr2';
        });

        posix_kill(posix_getpid(), \SIGUSR1);
        $watcher->processPending();

        self::assertSame(['usr1 first', 'usr1 second'], $calls);
        self::assertCount(3, $watcher);
    }

    #[Test]
    public function aCallbackRemovedByAnEarlierOneDoesNotRun(): void
    {
        $watcher = new SignalWatcher();
        $calls = [];
        $watcher->add(\SIGUSR1, 'signal_1', static function () use (&$calls, $watcher): void {
            $calls[] = 'first';
            $watcher->remove('signal_2');
        });
        $watcher->add(\SIGUSR1, 'signal_2', static function () use (&$calls): void {
            $calls[] = 'second';
        });

        posix_kill(posix_getpid(), \SIGUSR1);
        $watcher->processPending();

        self::assertSame(['first'], $calls);
    }

    #[Test]
    public function theLastRemovalPutsBackThePreviousHandler(): void
    {
        $previous = static function (): void {};
        pcntl_signal(\SIGUSR1, $previous);
        $watcher = new SignalWatcher();

        $watcher->add(\SIGUSR1, 'signal_1', static fn(): null => null);
        $watcher->add(\SIGUSR1, 'signal_2', static fn(): null => null);
        self::assertNotSame($previous, pcntl_signal_get_handler(\SIGUSR1));

        $watcher->remove('signal_1');
        self::assertNotSame($previous, pcntl_signal_get_handler(\SIGUSR1), 'one callback still watches');

        $watcher->remove('signal_2');
        $watcher->remove('signal_2');
        self::assertSame($previous, pcntl_signal_get_handler(\SIGUSR1));
        self::assertFalse($watcher->hasListeners());
    }

    #[Test]
    public function aDefaultHandlerIsRestoredAsTheDefault(): void
    {
        pcntl_signal(\SIGUSR2, \SIG_IGN);
        $watcher = new SignalWatcher();

        $watcher->add(\SIGUSR2, 'signal_1', static fn(): null => null);
        $watcher->remove('signal_1');

        self::assertSame(\SIG_IGN, pcntl_signal_get_handler(\SIGUSR2));
    }

    #[Test]
    public function aSignalThatArrivedForARemovedCallbackIsDropped(): void
    {
        $watcher = new SignalWatcher();
        $calls = 0;
        $watcher->add(\SIGUSR1, 'signal_1', static function () use (&$calls): void {
            ++$calls;
        });
        posix_kill(posix_getpid(), \SIGUSR1);
        pcntl_signal_dispatch();

        $watcher->remove('signal_1');
        $watcher->add(\SIGUSR1, 'signal_2', static function () use (&$calls): void {
            ++$calls;
        });
        $watcher->processPending();

        self::assertSame(0, $calls, 'the arrival belonged to a callback that is gone');
    }

    #[Test]
    public function afterAnExceptionTheOtherCallbacksStillReceiveTheirSignals(): void
    {
        $watcher = new SignalWatcher();
        $calls = [];
        $watcher->add(\SIGUSR1, 'signal_1', static function () use (&$calls): never {
            $calls[] = 'usr1 fails';

            throw new \RuntimeException('mail server down');
        });
        $watcher->add(\SIGUSR1, 'signal_2', static function (int $signal) use (&$calls): void {
            $calls[] = 'usr1 second: ' . $signal;
        });
        $watcher->add(\SIGUSR2, 'signal_3', static function (int $signal) use (&$calls): void {
            $calls[] = 'usr2: ' . $signal;
        });
        posix_kill(posix_getpid(), \SIGUSR1);
        posix_kill(posix_getpid(), \SIGUSR2);

        self::processUntilItFails($watcher);
        self::assertSame(['usr1 fails'], $calls);

        $watcher->processPending();
        $watcher->processPending();

        self::assertSame(['usr1 fails', 'usr1 second: ' . \SIGUSR1, 'usr2: ' . \SIGUSR2], $calls, 'each runs once, and the one that failed is not run again');
    }

    #[Test]
    public function aCallbackRemovedAfterAnExceptionLosesTheSignalItWaitedFor(): void
    {
        $watcher = new SignalWatcher();
        $calls = [];
        $watcher->add(\SIGUSR1, 'signal_1', static fn(): never => throw new \RuntimeException('mail server down'));
        $watcher->add(\SIGUSR1, 'signal_2', static function () use (&$calls): void {
            $calls[] = 'second';
        });
        posix_kill(posix_getpid(), \SIGUSR1);
        self::processUntilItFails($watcher);

        $watcher->remove('signal_2');
        $watcher->add(\SIGUSR1, 'signal_2', static function () use (&$calls): void {
            $calls[] = 'added later';
        });
        $watcher->processPending();

        self::assertSame([], $calls, 'the arrival belonged to a callback that is gone');
    }

    #[Test]
    public function aSignalWhoseLastCallbackTheFailingOneRemovedIsDropped(): void
    {
        $watcher = new SignalWatcher();
        $calls = [];
        $watcher->add(\SIGUSR1, 'signal_1', static function () use ($watcher): never {
            $watcher->remove('signal_2');
            $watcher->remove('signal_3');

            throw new \RuntimeException('mail server down');
        });
        $late = static function () use (&$calls): void {
            $calls[] = 'late';
        };
        $watcher->add(\SIGUSR1, 'signal_2', $late);
        $watcher->add(\SIGUSR2, 'signal_3', $late);
        posix_kill(posix_getpid(), \SIGUSR1);
        posix_kill(posix_getpid(), \SIGUSR2);
        self::processUntilItFails($watcher);

        $watcher->add(\SIGUSR1, 'signal_2', $late);
        $watcher->add(\SIGUSR2, 'signal_3', $late);
        $watcher->processPending();

        self::assertSame([], $calls, 'both arrivals belonged to callbacks that are gone');
    }

    #[Test]
    public function aCallbackReplacedByAnEarlierOneOfTheSameTickReceivesTheSignal(): void
    {
        $watcher = new SignalWatcher();
        $calls = [];
        $watcher->add(\SIGUSR1, 'signal_1', static function () use (&$calls, $watcher): void {
            $watcher->remove('signal_2');
            $watcher->add(\SIGUSR2, 'signal_3', static function () use (&$calls): void {
                $calls[] = 'replacement';
            });
        });
        $watcher->add(\SIGUSR2, 'signal_2', static function () use (&$calls): void {
            $calls[] = 'replaced';
        });
        posix_kill(posix_getpid(), \SIGUSR1);
        posix_kill(posix_getpid(), \SIGUSR2);

        $watcher->processPending();

        self::assertSame(['replacement'], $calls);
    }

    #[Group('fail-closed')]
    #[Test]
    public function uncatchableSignalsAreRefusedBeforePhpEndsTheProcess(): void
    {
        foreach ([\SIGKILL, \SIGSTOP, 0, 9999] as $signal) {
            $watcher = new SignalWatcher();

            try {
                $watcher->add($signal, 'signal_1', static fn(): null => null);
                self::fail('signal ' . $signal . ' is refused');
            } catch (SignalNotCatchableException $e) {
                self::assertSame(2301, $e->getCode());
                self::assertSame($signal, $e->signal);
            }

            self::assertFalse($watcher->hasListeners(), 'nothing was registered');
        }
    }

    #[Group('fail-closed')]
    #[Test]
    public function withoutPcntlEverySignalIsRefused(): void
    {
        $script = <<<'PHP'
            require $argv[1];
            $watcher = new KaririCode\EventLoop\Core\Signal\SignalWatcher();
            try {
                $watcher->add(15, 'signal_1', static fn(): null => null);
                echo 'accepted';
            } catch (KaririCode\EventLoop\Exception\SignalsUnavailableException $refused) {
                echo $refused->getCode(), $watcher->hasListeners() ? ' registered' : ' nothing registered';
            }
            PHP;
        $command = [\PHP_BINARY, '-d', 'disable_functions=pcntl_signal', '-r', $script, '--', \dirname(__DIR__, 4) . '/vendor/autoload.php'];
        $process = proc_open($command, [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        self::assertSame('2300 nothing registered', $output);
    }

    #[Test]
    public function processingWithoutCallbacksDoesNothing(): void
    {
        $watcher = new SignalWatcher();
        $watcher->processPending();

        self::assertCount(0, $watcher);
    }

    #[Test]
    public function withoutCallbacksItLeavesTheApplicationsSignalsUndispatched(): void
    {
        $ran = [];
        pcntl_signal(\SIGUSR2, static function () use (&$ran): void {
            $ran[] = 'application handler';
        });
        posix_kill(posix_getpid(), \SIGUSR2);

        (new SignalWatcher())->processPending();
        self::assertCount(0, $ran, 'a watcher with no callbacks does not call pcntl_signal_dispatch()');

        pcntl_signal_dispatch();
        self::assertCount(1, $ran);
    }

    private static function processUntilItFails(SignalWatcher $watcher): void
    {
        try {
            $watcher->processPending();
            self::fail('the exception leaves the dispatch');
        } catch (\RuntimeException) {
        }
    }
}
