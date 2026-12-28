<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Core\Fiber;

/**
 * A value per fiber: each fiber reading the same instance sees its own
 * value, and code outside any fiber ({main}) has one more. Use it for
 * context that must not leak between concurrent tasks — a trace id, a
 * tenant, a log context.
 *
 * Preconditions: the initializer, when given, runs on a fiber's first
 * current() and must not throw; a fiber's value lives as long as the fiber
 * (a WeakMap keeps it). The value of {main} lives as long as the instance: a
 * worker that handles one request after the other outside a fiber calls
 * clear() between them.
 *
 * Thread-safety: share one instance freely: isolation is per fiber, not per
 * instance.
 *
 * Side effects: current() may run the initializer; assign() and clear()
 * change the current fiber's value only.
 *
 * Example:
 *
 * ```php
 * use KaririCode\EventLoop\Core\Fiber\FiberLocal;
 *
 * $tenant = new FiberLocal(static fn (): string => 'public');
 * $tenant->assign('acme');
 * $seen = null;
 * (new Fiber(static function () use ($tenant, &$seen): void {
 *     $seen = $tenant->current();   // a fiber has its own value
 * }))->start();
 *
 * assert($seen === 'public' && $tenant->current() === 'acme');
 * ```
 *
 * References: ADR-003 (Fiber-Based Suspension API); PHP manual, WeakMap.
 *
 * @see https://www.php.net/manual/en/class.weakmap.php
 *
 * @since 4.0.0
 *
 * @api
 */
final class FiberLocal
{
    /** @var \WeakMap<object, mixed> Values by fiber */
    private \WeakMap $fiberValues;

    private mixed $mainValue = null;

    private bool $mainInitialized = false;

    /** @var (\Closure(): mixed)|null */
    private readonly ?\Closure $initializer;

    /**
     * @param (callable(): mixed)|null $initializer Called once per fiber on first access
     */
    public function __construct(?callable $initializer = null)
    {
        $this->fiberValues = new \WeakMap();
        $this->initializer = $initializer !== null ? $initializer(...) : null;
    }

    /** The current fiber's value, initialised on first access. */
    public function current(): mixed
    {
        $fiber = \Fiber::getCurrent();

        if ($fiber === null) {
            if (!$this->mainInitialized) {
                $this->mainValue = $this->initial();
                $this->mainInitialized = true;
            }

            return $this->mainValue;
        }

        if (!$this->fiberValues->offsetExists($fiber)) {
            $this->fiberValues[$fiber] = $this->initial();
        }

        return $this->fiberValues[$fiber];
    }

    /** Replace the current fiber's value. */
    public function assign(mixed $value): void
    {
        $fiber = \Fiber::getCurrent();

        if ($fiber === null) {
            $this->mainValue = $value;
            $this->mainInitialized = true;

            return;
        }

        $this->fiberValues[$fiber] = $value;
    }

    /** Whether the current fiber has a value, set or initialised. */
    public function isInitialized(): bool
    {
        $fiber = \Fiber::getCurrent();

        return $fiber === null ? $this->mainInitialized : $this->fiberValues->offsetExists($fiber);
    }

    /** Forget the current fiber's value; the next current() initialises it again. */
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

    private function initial(): mixed
    {
        return $this->initializer !== null ? ($this->initializer)() : null;
    }
}
