<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * onSignal() cannot watch the signal: ext-pcntl is not loaded, or the
 * signal cannot be caught (SIGKILL, SIGSTOP, a number outside the
 * platform's range). The watcher is refused instead of registered, so it
 * cannot keep the loop alive waiting for a signal that never arrives.
 *
 * ARFA 1.3: P5 (an environment problem reported at registration). Spec
 * V4.3.3: final, a kariricode/contract Configuration failure, built by
 * named constructors.
 *
 * Preconditions: none.
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $loop->onSignal(SIGKILL, $handler);   // UnsupportedSignalException 2301
 *
 * References: KaririCode Spec V4.3.3 §8.4; PHP manual, pcntl_signal();
 * ADR-006 (Signals, EINTR and the Error Handler); ADR-008.
 *
 * @see https://www.php.net/manual/en/function.pcntl-signal.php
 *
 * @api
 */
final class UnsupportedSignalException extends ConfigurationException
{
    public static function signalsUnavailable(): self
    {
        return new self(EventLoopCode::SignalsUnavailable, 'Signal watchers need ext-pcntl, which is not loaded.');
    }

    public static function notCatchable(int $signal): self
    {
        return new self(EventLoopCode::SignalNotCatchable, sprintf('Signal %d cannot be caught on this platform.', $signal));
    }
}
