<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Adapter;

use KaririCode\EventLoop\Signal\SignalWatcher;
use KaririCode\EventLoop\Stream\StreamWatcher;
use KaririCode\EventLoop\Timer\TimerScheduler;
use KaririCode\EventLoop\Contract\LoopAdapter;

/**
 * An adapter together with the timer scheduler and watchers it was built with.
 *
 * An adapter keeps references to its own scheduler and watchers, and the loop
 * must drive those same instances. Passing them as one value makes a
 * mismatched set impossible (Spec V4.3.3 §6) and is the Parameter Object of
 * LoopDriver's constructor (§13).
 *
 * Example:
 *
 *     use KaririCode\EventLoop\Adapter\LoopBackend;
 *     use KaririCode\EventLoop\Adapter\NativeAdapter;
 *     use KaririCode\EventLoop\LoopDriver;
 *     use KaririCode\EventLoop\Signal\SignalWatcher;
 *     use KaririCode\EventLoop\Stream\StreamWatcher;
 *     use KaririCode\EventLoop\Timer\TimerScheduler;
 *
 *     // An adapter must drive the very watchers the loop registers callbacks on
 *     $timers = new TimerScheduler();
 *     $streams = new StreamWatcher();
 *     $signals = new SignalWatcher();
 *     $loop = new LoopDriver(new LoopBackend(new NativeAdapter($timers, $streams, $signals), $timers, $streams, $signals));
 *
 * @since 4.2.0
 */
final readonly class LoopBackend
{
    public function __construct(
        public LoopAdapter $adapter,
        public TimerScheduler $timers,
        public StreamWatcher $streams,
        public SignalWatcher $signals,
    ) {}
}
