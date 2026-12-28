<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Core\Adapter;

use KaririCode\EventLoop\Contract\LoopAdapter;
use KaririCode\EventLoop\Core\Signal\SignalWatcher;
use KaririCode\EventLoop\Core\Stream\StreamWatcher;
use KaririCode\EventLoop\Core\Timer\TimerScheduler;

/**
 * An adapter together with the timer scheduler and watchers it dispatches
 * through, handed to LoopDriver as one value: the loop registers callbacks
 * on these watchers and the adapter must drive the very same instances.
 * native() builds a matched set (the Parameter Object of LoopDriver's
 * constructor, KaririCode Specification 4.8.1 §13).
 *
 * Preconditions: the adapter was built with these timers, streams and
 * signals; a set assembled by hand must keep that true, or callbacks are
 * registered where the adapter never looks.
 *
 * Thread-safety: immutable; the watchers it holds belong to one loop.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\EventLoop\Core\Adapter\LoopBackend;
 * use KaririCode\EventLoop\LoopDriver;
 *
 * $backend = LoopBackend::native();
 * $loop = new LoopDriver($backend);
 * $loop->delay(0.0, static fn () => null);
 *
 * assert(count($backend->timers) === 1);   // the loop and the adapter share these instances
 * ```
 *
 * References: ADR-001 (Composition-Based Loop Architecture); ADR-010 (The
 * Native Adapter Only).
 *
 * @see https://refactoring.guru/introduce-parameter-object
 *
 * @since 4.2.0
 *
 * @api
 */
final readonly class LoopBackend
{
    public function __construct(
        public LoopAdapter $adapter,
        public TimerScheduler $timers,
        public StreamWatcher $streams,
        public SignalWatcher $signals,
    ) {}

    /** NativeAdapter on stream_select, with new watchers. */
    public static function native(): self
    {
        $timers = new TimerScheduler();
        $streams = new StreamWatcher();
        $signals = new SignalWatcher();

        return new self(adapter: new NativeAdapter(timers: $timers, streams: $streams, signals: $signals), timers: $timers, streams: $streams, signals: $signals);
    }
}
