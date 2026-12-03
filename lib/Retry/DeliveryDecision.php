<?php

declare(strict_types=1);

namespace Rudder\Retry;

/**
 * Normalized classification of an HTTP response or transport failure.
 */
final class DeliveryDecision
{
    public const CLASSIFICATION_SUCCESS = 'success';
    public const CLASSIFICATION_RETRYABLE = 'retryable';
    public const CLASSIFICATION_TERMINAL = 'terminal';

    public const COOLDOWN_NONE = 'none';
    public const COOLDOWN_SOURCE_WRITE_KEY = 'source_write_key';

    public function __construct(
        public readonly string $classification,
        public readonly ?string $reason,
        public readonly ?int $statusCode,
        public readonly ?int $retryAfterMs,
        public readonly string $cooldownScope,
        public readonly ?string $terminalAction = null
    ) {
    }

    public function isSuccess(): bool
    {
        return $this->classification === self::CLASSIFICATION_SUCCESS;
    }

    public function isRetryable(): bool
    {
        return $this->classification === self::CLASSIFICATION_RETRYABLE;
    }

    public function isTerminal(): bool
    {
        return $this->classification === self::CLASSIFICATION_TERMINAL;
    }
}
