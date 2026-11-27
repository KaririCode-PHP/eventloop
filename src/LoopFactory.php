<?php

declare(strict_types=1);

namespace KaririCode\EventLoop;

use KaririCode\EventLoop\Adapter\AdapterFactory;
use KaririCode\EventLoop\Callback\CallbackRegistry;

/**
 * Convenience factory for the most common loop configurations.
 *
 * Every call builds a new loop: create one per process or worker and pass it
 * to whatever needs it; there is no process-wide loop (Spec V4.3.3 §12).
 * Use LoopFactory when explicit DI wiring or testing is needed.
 *
 * References: ADR-007 (No Process-Wide Loop).
 *
 * Example:
 *
 *     use KaririCode\EventLoop\LoopFactory;
 *
 *     $loop = LoopFactory::create();               // Swoole when available, else native
 *     $native = LoopFactory::createWith('native'); // a specific adapter
 *
 * @since 4.0.0
 */
final class LoopFactory
{
    /**
     * Create a loop with auto-detected adapter.
     */
    public static function create(): LoopDriver
    {
        return new LoopDriver();
    }

    /**
     * Create a loop with a specific adapter by name.
     *
     * @param string $adapterName "native" | "swoole"
     */
    public static function createWith(string $adapterName): LoopDriver
    {
        return new LoopDriver(AdapterFactory::createByName($adapterName), new CallbackRegistry());
    }
}
