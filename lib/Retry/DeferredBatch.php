<?php

declare(strict_types=1);

namespace Rudder\Retry;

/**
 * Queued batch state preserved when a retry wait exceeds the blocking delay cap.
 */
final class DeferredBatch
{
    /**
     * @param array<int,mixed> $messages
     */
    public function __construct(
        public readonly array $messages,
        public readonly string $jsonPayload,
        public int $attempt = 0,
        public int $firstAttemptAtMs = 0,
        public int $lastAttemptAtMs = 0,
        public ?string $lastReason = null,
        public int $nextRetryAtMs = 0,
        public ?int $lastStatusCode = null,
        public string $lastErrorMessage = '',
        public ?int $lastRetryAfterMs = null,
        public ?int $deadlineMs = null,
        public int $lastErrorCode = 0,
        public bool $lastErrorReported = false,
        public ?string $lastStatusText = null,
        public ?string $lastServerMessage = null
    ) {
    }
}
