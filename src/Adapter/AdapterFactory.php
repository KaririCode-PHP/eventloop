<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Adapter;

use KaririCode\EventLoop\Contract\LoopAdapter;
use KaririCode\EventLoop\Signal\SignalWatcher;
use KaririCode\EventLoop\Stream\StreamWatcher;
use KaririCode\EventLoop\Timer\TimerScheduler;

/**
 * Auto-detects the best available loop adapter.
 *
 * Priority: Swoole → Native (always available).
 *
 * Shared dependencies (TimerScheduler, StreamWatcher, SignalWatcher)
 * are injected into the adapter so the LoopDriver can also reference
 * them directly for registration operations.
 *
 * @internal Implementation detail (LoopFactory is the public way to build a loop); not covered by semantic versioning.
 * @since 4.0.0
 */
final class AdapterFactory
{
    /**
     * Create the best available adapter with shared dependencies.
     *
     * @return LoopBackend the adapter with the scheduler and watchers it was built with
     */
    public static function create(): LoopBackend
    {
        $timers = new TimerScheduler();
        $streams = new StreamWatcher();
        $signals = new SignalWatcher();

        $swoole = new SwooleAdapter($timers, $streams, $signals);

        if ($swoole->isAvailable()) {
            return new LoopBackend($swoole, $timers, $streams, $signals);
        }

        return new LoopBackend(
            new NativeAdapter($timers, $streams, $signals),
            $timers,
            $streams,
            $signals,
        );
    }

    /**
     * Create a specific adapter by name.
     *
     * @return LoopBackend the adapter with the scheduler and watchers it was built with
     */
    public static function createByName(string $name): LoopBackend
    {
        $timers = new TimerScheduler();
        $streams = new StreamWatcher();
        $signals = new SignalWatcher();

        $adapter = match ($name) {
            'swoole' => new SwooleAdapter($timers, $streams, $signals),
            'native' => new NativeAdapter($timers, $streams, $signals),
            default => new NativeAdapter($timers, $streams, $signals),
        };

        return new LoopBackend($adapter, $timers, $streams, $signals);
    }

}
