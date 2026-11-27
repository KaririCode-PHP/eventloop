<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Exception;

use KaririCode\Contract\Exception\Configuration;

/**
 * The loop or one of its primitives was used in a way it does not allow:
 * resuming a suspension twice, a composite
 * cancellation without tokens.
 *
 * Family: Configuration (Spec V4.3.3 §8.4). Built by EventLoopException::suspensionAlreadyResumed(), EventLoopException::invalidComposite().
 *
 * @since 4.2.0
 */
final class LoopMisuseException extends EventLoopException implements Configuration {}
