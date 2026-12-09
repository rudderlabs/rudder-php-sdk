<?php

declare(strict_types=1);

namespace Rudder;

/**
 * Immutable summary of the most recent delivery lifecycle outcome.
 */
final class DeliveryOutcome
{
    public function __construct(
        public readonly DeliveryOutcomeKind $kind,
        public readonly ?string $reason,
        public readonly ?int $statusCode,
        public readonly int $attempts,
        public readonly int $elapsedMs,
        public readonly ?int $retryAfterMs = null,
        public readonly ?int $nextDelayMs = null,
        public readonly ?string $statusText = null,
        public readonly ?string $serverMessage = null
    ) {
    }
}
