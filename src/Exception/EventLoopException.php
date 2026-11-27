<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Exception;

/**
 * Base exception for all EventLoop errors.
 *
 * Error code ranges:
 *   2000–2009  Loop lifecycle errors
 *   2050–2059  Callback registry errors
 *   2060–2069  Cancellation errors
 *   2100–2199  Timer errors
 *   2200–2299  Stream errors
 *   2300–2399  Signal errors
 *   2400–2499  Adapter errors
 *
 * Raised by this base class: 2002 suspensionAlreadyResumed,
 * 2061 invalidComposite.
 *
 * Ecosystem allocation (non-overlapping):
 *   1000–1499  AsyncPrimitives     (kariricode/async-primitives)
 *   2000–2499  EventLoop       (this package)
 *   3000–3049  Async           (kariricode/async)
 *   4000–4099  Queue           (kariricode/queue)
 *   7100–7199  CircuitBreaker  (kariricode/circuit-breaker)
 *   8100–8199  EventDispatcher (kariricode/event-dispatcher)
 *   8200–8249  Observability   (kariricode/observability)
 *   8300–8399  RateLimiter     (kariricode/rate-limiter)
 *
 * References: ADR-001 (Composition-Based Loop Architecture).
 *
 * @since 4.0.0
 */
abstract class EventLoopException extends \RuntimeException
{
    public static function suspensionAlreadyResumed(): LoopMisuseException
    {
        return new LoopMisuseException('Suspension has already been resumed.', 2002);
    }

    public static function invalidComposite(int $tokens): LoopMisuseException
    {
        return new LoopMisuseException("CompositeCancellation requires at least 2 tokens, {$tokens} given.", 2061);
    }
}
