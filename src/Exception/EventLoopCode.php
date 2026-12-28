<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Exception;

use KaririCode\Exception\CodeBlock;
use KaririCode\Exception\ErrorCode;

/**
 * The error codes of kariricode/eventloop: block 2000–2499 of the ecosystem
 * registry under the prefix EL, so a log line that starts with `[EL_2050]`
 * names this package and one failure. The layout follows the modules:
 *
 *     2000–2049  the loop and fiber suspensions
 *     2050–2099  callback ids
 *     2100–2199  timers
 *     2200–2299  streams
 *     2300–2399  signals
 *     2400–2499  cancellation
 *
 * Preconditions: a code is stable API (registry rule 4). A case is never
 * renumbered and a retired value is never reused.
 *
 * Thread-safety: enum cases are immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\EventLoop\Exception\EventLoopCode;
 *
 * $code = EventLoopCode::UnknownCallback;
 *
 * assert($code->value === 2050 && EventLoopCode::prefix() === 'EL');
 * ```
 *
 * References: KaririCode Specification 4.8.1 §8.4; kariricode/exception
 * ErrorCode and CODE-BLOCKS.md; ADR-008, ADR-013 (one final class per
 * case).
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
enum EventLoopCode: int implements ErrorCode
{
    case SuspensionResumedTwice = 2000;
    case SuspensionReused = 2001;
    case MainSuspendedWhileRunning = 2002;
    case LoopEndedWhileSuspended = 2003;
    case RunWhileRunning = 2004;

    case UnknownCallback = 2050;

    case InvalidDelay = 2100;

    case InvalidStream = 2200;

    case SignalsUnavailable = 2300;
    case SignalNotCatchable = 2301;

    case Cancelled = 2400;
    case TimedOut = 2401;
    case CompositeTooSmall = 2450;

    #[\Override]
    public static function prefix(): string
    {
        return 'EL';
    }

    #[\Override]
    public static function block(): CodeBlock
    {
        return new CodeBlock(2000, 2499);
    }
}
