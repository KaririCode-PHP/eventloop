<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Core\Signal;

use KaririCode\EventLoop\Exception\SignalNotCatchableException;
use KaririCode\EventLoop\Exception\SignalsUnavailableException;

/**
 * The signal callbacks of a loop, each under its callback id. The pcntl
 * handler only records that a signal arrived; processPending() runs the
 * callbacks, so they run on the loop, between other callbacks, never in the
 * middle of one. The first callback for a signal installs the handler and
 * the last one removed puts back the handler that was there before.
 *
 * Preconditions: needs ext-pcntl; SIGKILL, SIGSTOP and numbers outside the
 * platform's range are refused before PHP would end the process
 * (UnsupportedSignalException 2300, 2301). A signal that arrives several
 * times between two ticks runs its callbacks once.
 *
 * Thread-safety: signal handlers are process-wide: one loop per process
 * should watch a given signal.
 *
 * Side effects: installs and restores process-wide pcntl handlers;
 * processPending() calls pcntl_signal_dispatch() and runs callbacks.
 *
 * Example:
 *
 * ```php
 * use KaririCode\EventLoop\Core\Signal\SignalWatcher;
 *
 * $watcher = new SignalWatcher();
 * $received = 0;
 * $watcher->add(SIGUSR1, 'signal_1', static function (int $signal) use (&$received): void {
 *     $received = $signal;
 * });
 * posix_kill(getmypid(), SIGUSR1);
 * $watcher->processPending();   // the callback runs here, not inside the signal handler
 *
 * assert($received === SIGUSR1);
 * $watcher->remove('signal_1');
 * ```
 *
 * References: ADR-001 (Composition-Based Loop Architecture); ADR-006
 * (Signals, EINTR and the Error Handler); PHP manual, pcntl_signal() and
 * pcntl_signal_dispatch(); signal(7).
 *
 * @see https://www.php.net/manual/en/function.pcntl-signal-dispatch.php
 *
 * @since 4.0.0
 *
 * @api
 */
final class SignalWatcher implements \Countable
{
    /** @var array<int, array<string, \Closure(int): mixed>> Callbacks by signal, then key */
    private array $listeners = [];

    /** @var array<string, int> Signal of each key */
    private array $signalOf = [];

    /** @var array<int, mixed> Handler that was installed before, by signal */
    private array $previous = [];

    /** @var array<int, true> Signals recorded since the last dispatch */
    private array $pending = [];

    /** @var array<string, int> Signal of each callback that an exception of another one kept from running, by key */
    private array $undelivered = [];

    /**
     * @param callable(int): mixed $callback receives the signal number
     */
    public function add(int $signal, string $key, callable $callback): void
    {
        if (!isset($this->listeners[$signal])) {
            $this->install($signal);
        }

        $this->listeners[$signal][$key] = $callback(...);
        $this->signalOf[$key] = $signal;
    }

    /** Stop the callback under $key; an unknown key is ignored. */
    public function remove(string $key): void
    {
        if (!isset($this->signalOf[$key])) {
            return;
        }

        $signal = $this->signalOf[$key];
        unset($this->signalOf[$key], $this->listeners[$signal][$key], $this->undelivered[$key]);

        if ($this->listeners[$signal] === []) {
            unset($this->listeners[$signal], $this->pending[$signal]);
            $this->uninstall($signal);
        }
    }

    /**
     * Run the callbacks of every signal recorded since the last call. An
     * exception of a callback leaves processPending(); the callbacks it kept
     * from running receive their signal in the next call.
     */
    public function processPending(): void
    {
        if ($this->listeners === []) {
            return;
        }

        pcntl_signal_dispatch(); // runs record() for signals PHP has queued

        $arrived = $this->pending;
        $this->pending = [];

        try {
            $this->deliver($this->undelivered);

            foreach (array_keys($arrived) as $signal) {
                unset($arrived[$signal]);
                $this->deliver(array_fill_keys(array_keys($this->listeners[$signal] ?? []), $signal));
            }
        } finally {
            // Empty unless a callback threw: the signals not reached yet, if still watched
            $this->pending += array_intersect_key($arrived, $this->listeners);
        }
    }

    public function hasListeners(): bool
    {
        return $this->listeners !== [];
    }

    #[\Override]
    public function count(): int
    {
        return \count($this->signalOf);
    }

    // ── Internal ─────────────────────────────────────────────────────────

    /**
     * Run each callback with its signal, and keep the rest when one throws.
     *
     * @param array<string, int> $due signal of each callback, by key
     */
    private function deliver(array $due): void
    {
        $this->undelivered = [];

        try {
            foreach ($due as $key => $signal) {
                unset($due[$key]);

                // A callback that ran before may have removed this one
                if (isset($this->listeners[$signal][$key])) {
                    ($this->listeners[$signal][$key])($signal);
                }
            }
        } finally {
            $this->undelivered = array_filter($due, fn(int $signal, string $key): bool => isset($this->listeners[$signal][$key]), \ARRAY_FILTER_USE_BOTH);
        }
    }

    private function install(int $signal): void
    {
        if (!\function_exists('pcntl_signal')) {
            throw SignalsUnavailableException::noPcntl();
        }

        // PHP ends the process with a fatal error rather than report these two
        if ($signal === \SIGKILL || $signal === \SIGSTOP) {
            throw SignalNotCatchableException::onThisPlatform($signal);
        }

        try {
            $this->previous[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, $this->record(...));
        } catch (\ValueError) {
            throw SignalNotCatchableException::onThisPlatform($signal);
        }
    }

    private function record(int $signal): void
    {
        $this->pending[$signal] = true;
    }

    private function uninstall(int $signal): void
    {
        /** @psalm-suppress MixedArgumentTypeCoercion Psalm wants pcntl_signal()'s own callable shapes, and a handler pcntl returned is only known as a callable (E-077); pcntl_signal() accepted it before. */
        pcntl_signal($signal, self::restorable($this->previous[$signal]));
        unset($this->previous[$signal]);
    }

    /** The handler pcntl_signal_get_handler() returned, in the type pcntl_signal() takes back. */
    private static function restorable(mixed $handler): callable|int
    {
        return \is_int($handler) || \is_callable($handler) ? $handler : \SIG_DFL;
    }
}
