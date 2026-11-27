<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Signal;

/**
 * POSIX signal watcher for the event loop.
 *
 * Registers pcntl signal handlers and dispatches to user callbacks.
 * Multiple listeners per signal are supported. Requires ext-pcntl;
 * degrades gracefully to a no-op when unavailable.
 *
 * Preconditions: needs ext-pcntl; a pcntl handler is installed while a
 * signal has listeners and the default restored when the last one leaves;
 * listeners run when the adapter dispatches pending signals.
 *
 * Thread-safety: signal handlers are process-wide: one watcher per process —
 * two loops in one process would compete for the same signals.
 *
 * Side effects: installs a pcntl handler for a signal while it has listeners
 * and restores the default handler when the last one leaves.
 *
 * References: ADR-001 (Composition-Based Loop Architecture); ADR-002
 * (Unified Callback Registry).
 *
 * Example:
 *
 *     use KaririCode\EventLoop\Signal\SignalWatcher;
 *
 *     // Adapters own one; the loop's onSignal() goes through it
 *     $signals = new SignalWatcher();
 *     $signals->add(SIGUSR1, static fn () => error_log('SIGUSR1'));
 *     $signals->processPending(); // runs the listeners of signals that arrived since the last call
 *
 * @since 4.0.0
 */
final class SignalWatcher implements \Countable
{
    /** @var array<int, list<callable>> Listeners keyed by signal number. */
    private array $listeners = [];

    private bool $asyncEnabled = false;

    /**
     * Register a listener for a signal.
     */
    public function add(int $signal, callable $callback): void
    {
        if (!\function_exists('pcntl_signal')) {
            return;
        }

        $this->ensureAsyncSignals();

        $this->listeners[$signal][] = $callback;

        pcntl_signal($signal, function (int $signo): void {
            $this->dispatch($signo);
        });
    }

    /**
     * Remove a specific listener for a signal.
     */
    public function remove(int $signal, callable $callback): void
    {
        if (!isset($this->listeners[$signal])) {
            return;
        }

        $this->listeners[$signal] = array_values(
            array_filter(
                $this->listeners[$signal],
                static fn(callable $listener): bool => $listener !== $callback,
            ),
        );

        if ($this->listeners[$signal] === []) {
            unset($this->listeners[$signal]);
            $this->restoreDefault($signal);
        }
    }

    /**
     * Dispatch all listeners for a signal.
     */
    public function dispatch(int $signal): void
    {
        foreach ($this->listeners[$signal] ?? [] as $listener) {
            $listener($signal);
        }
    }

    /**
     * Process any pending signals (for non-async mode).
     */
    public function processPending(): void
    {
        if (\function_exists('pcntl_signal_dispatch')) {
            pcntl_signal_dispatch();
        }
    }

    public function hasListeners(): bool
    {
        return $this->listeners !== [];
    }

    #[\Override]
    public function count(): int
    {
        $total = 0;

        foreach ($this->listeners as $list) {
            $total += \count($list);
        }

        return $total;
    }

    // ── Internal ─────────────────────────────────────────────────────────

    private function ensureAsyncSignals(): void
    {
        if ($this->asyncEnabled) {
            return;
        }

        if (\function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
        }

        $this->asyncEnabled = true;
    }

    private function restoreDefault(int $signal): void
    {
        if (\function_exists('pcntl_signal')) {
            pcntl_signal($signal, SIG_DFL);
        }
    }
}
