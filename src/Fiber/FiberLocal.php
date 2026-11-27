<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Fiber;

/**
 * Per-Fiber scoped storage.
 *
 * Associates a value with the currently running Fiber. Different
 * fibers see different values for the same FiberLocal instance.
 * The {main} context has its own separate storage.
 *
 * Use cases: trace IDs, logging context, request-scoped state,
 * tenant isolation in async multi-tenant servers.
 *
 * Revolt added FiberLocal in v1.1. KaririCode goes further by
 * providing a typed generic interface and initializer callbacks.
 *
 * Usage:
 *   $traceId = new FiberLocal(fn() => Uuid::uuid4()->toString());
 *
 *   async(function() use ($traceId) {
 *       echo $traceId->get(); // auto-initialized per fiber
 *   });
 *
 * Preconditions: each fiber sees its own value and code outside any fiber
 * has one more; the initializer, when given, runs on a fiber's first get(),
 * and a value lives as long as its fiber.
 *
 * Thread-safety: share one instance freely: isolation is per fiber, not per
 * instance.
 *
 * @since 4.0.0
 *
 * @template TValue
 */
final class FiberLocal
{
    /**
     * WeakMap<Fiber, TValue> for fiber-scoped values.
     * {main} context is stored separately since there's no Fiber object for it.
     *
     * @var \WeakMap<object, mixed> keyed by Fiber
     */
    private \WeakMap $fiberValues;

    private mixed $mainValue;
    private bool $mainInitialized = false;

    /** @var (\Closure(): TValue)|null */
    private readonly ?\Closure $initializer;

    /**
     * @param (callable(): TValue)|null $initializer Called once per fiber on first access
     */
    public function __construct(?callable $initializer = null)
    {
        $this->fiberValues = new \WeakMap();
        $this->initializer = $initializer !== null ? $initializer(...) : null;
        $this->mainValue = null;
    }

    /**
     * Get the value for the current fiber.
     *
     * @return TValue
     */
    public function get(): mixed
    {
        $fiber = \Fiber::getCurrent();

        if ($fiber === null) {
            if (!$this->mainInitialized) {
                $this->mainValue = $this->initializer !== null ? ($this->initializer)() : null;
                $this->mainInitialized = true;
            }

            return $this->mainValue;
        }

        if (!isset($this->fiberValues[$fiber])) {
            $this->fiberValues[$fiber] = $this->initializer !== null ? ($this->initializer)() : null;
        }

        return $this->fiberValues[$fiber];
    }

    /**
     * Set the value for the current fiber.
     *
     * @param TValue $value
     */
    public function set(mixed $value): void
    {
        $fiber = \Fiber::getCurrent();

        if ($fiber === null) {
            $this->mainValue = $value;
            $this->mainInitialized = true;

            return;
        }

        $this->fiberValues[$fiber] = $value;
    }

    /**
     * Whether a value has been set for the current fiber.
     */
    public function isInitialized(): bool
    {
        $fiber = \Fiber::getCurrent();

        if ($fiber === null) {
            return $this->mainInitialized;
        }

        return isset($this->fiberValues[$fiber]);
    }

    /**
     * Clear the value for the current fiber.
     */
    public function clear(): void
    {
        $fiber = \Fiber::getCurrent();

        if ($fiber === null) {
            $this->mainValue = null;
            $this->mainInitialized = false;

            return;
        }

        unset($this->fiberValues[$fiber]);
    }
}
