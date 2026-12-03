<?php

declare(strict_types=1);

namespace Rudder\Retry;

/**
 * Validated, bounded retry configuration for PHP SDK v3 consumers.
 */
final class RetryConfig
{
    public const DEFAULT_MAX_RETRIES = 3;
    public const MIN_MAX_RETRIES = 0;
    public const MAX_MAX_RETRIES = 10;

    public const DEFAULT_MAX_ELAPSED_RETRY_TIME_MS = 30000;
    public const MIN_MAX_ELAPSED_RETRY_TIME_MS = 100;
    public const MAX_MAX_ELAPSED_RETRY_TIME_MS = 300000;

    public const DEFAULT_BASE_DELAY_MS = 100;
    public const MIN_BASE_DELAY_MS = 10;
    public const MAX_BASE_DELAY_MS = 30000;

    public const DEFAULT_MAX_RETRY_DELAY_MS = 30000;
    public const MAX_RETRY_DELAY_CAP_MS = 300000;

    public const DEFAULT_JITTER_RATIO = 0.2;
    public const MIN_JITTER_RATIO = 0.0;
    public const MAX_JITTER_RATIO = 1.0;

    public const DEFAULT_MAX_BLOCKING_RETRY_DELAY_MS = 5000;
    public const MIN_MAX_BLOCKING_RETRY_DELAY_MS = 100;
    public const MAX_MAX_BLOCKING_RETRY_DELAY_MS = 300000;

    public const DEFAULT_RATE_LIMIT_FALLBACK_DELAY_MS = 1000;
    public const MIN_RATE_LIMIT_FALLBACK_DELAY_MS = 0;
    public const MAX_RATE_LIMIT_FALLBACK_DELAY_MS = 300000;

    public function __construct(
        public readonly int $maxRetries,
        public readonly int $maxElapsedRetryTime,
        public readonly int $retryBaseDelay,
        public readonly int $maxRetryDelay,
        public readonly float $retryJitterRatio,
        public readonly int $maxBlockingRetryDelay,
        public readonly int $rateLimitFallbackDelay
    ) {
    }

    /**
     * Build a validated configuration from consumer options, clamping values to SDK bounds.
     *
     * @param array<string,mixed> $options
     */
    public static function fromOptions(array $options, string $consumerType = 'QueueConsumer'): self
    {
        if (array_key_exists('respect_retry_after', $options)) {
            error_log(
                sprintf(
                    '[Analytics][%s] WARNING: respect_retry_after was removed in v3; Retry-After is always honored.',
                    $consumerType
                )
            );
        }

        if (array_key_exists('maximum_backoff_duration', $options)) {
            error_log(
                sprintf(
                    '[Analytics][%s] WARNING: maximum_backoff_duration was removed in v3; use max_retry_delay instead.',
                    $consumerType
                )
            );
        }

        $maxRetries = self::clampIntOption(
            $options['max_retries'] ?? null,
            self::DEFAULT_MAX_RETRIES,
            self::MIN_MAX_RETRIES,
            self::MAX_MAX_RETRIES
        );
        $maxElapsedRetryTime = self::clampIntOption(
            $options['max_elapsed_retry_time'] ?? null,
            self::DEFAULT_MAX_ELAPSED_RETRY_TIME_MS,
            self::MIN_MAX_ELAPSED_RETRY_TIME_MS,
            self::MAX_MAX_ELAPSED_RETRY_TIME_MS
        );
        $retryBaseDelay = self::clampIntOption(
            $options['retry_base_delay'] ?? null,
            self::DEFAULT_BASE_DELAY_MS,
            self::MIN_BASE_DELAY_MS,
            self::MAX_BASE_DELAY_MS
        );
        $maxRetryDelay = self::clampIntOption(
            $options['max_retry_delay'] ?? null,
            self::DEFAULT_MAX_RETRY_DELAY_MS,
            $retryBaseDelay,
            self::MAX_RETRY_DELAY_CAP_MS
        );
        $retryJitterRatio = self::clampJitterRatio($options['retry_jitter_ratio'] ?? null);
        $maxBlockingRetryDelay = self::clampIntOption(
            $options['max_blocking_retry_delay'] ?? null,
            self::DEFAULT_MAX_BLOCKING_RETRY_DELAY_MS,
            self::MIN_MAX_BLOCKING_RETRY_DELAY_MS,
            self::MAX_MAX_BLOCKING_RETRY_DELAY_MS
        );
        $rateLimitFallbackDelay = self::clampIntOption(
            $options['rate_limit_fallback_delay'] ?? null,
            self::DEFAULT_RATE_LIMIT_FALLBACK_DELAY_MS,
            self::MIN_RATE_LIMIT_FALLBACK_DELAY_MS,
            self::MAX_RATE_LIMIT_FALLBACK_DELAY_MS
        );

        return new self(
            $maxRetries,
            $maxElapsedRetryTime,
            $retryBaseDelay,
            $maxRetryDelay,
            $retryJitterRatio,
            $maxBlockingRetryDelay,
            $rateLimitFallbackDelay
        );
    }

    /**
     * Maximum HTTP attempts permitted per delivery cycle (initial attempt plus retries).
     */
    public function maxTotalAttempts(): int
    {
        return $this->maxRetries + 1;
    }

    /**
     * @param mixed $value
     */
    private static function clampIntOption($value, int $default, int $min, int $max): int
    {
        if ($value === null || is_bool($value)) {
            return $default;
        }

        if (is_int($value)) {
            $intValue = $value;
        } elseif (is_float($value)) {
            if (!is_finite($value)) {
                return $default;
            }
            $intValue = (int)round($value);
        } elseif (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '' || !is_numeric($trimmed)) {
                return $default;
            }
            $floatValue = (float)$trimmed;
            if (!is_finite($floatValue)) {
                return $default;
            }
            $intValue = (int)round($floatValue);
        } else {
            return $default;
        }

        return max($min, min($max, $intValue));
    }

    /**
     * @param mixed $value
     */
    private static function clampJitterRatio($value): float
    {
        if ($value === null || is_bool($value)) {
            return self::DEFAULT_JITTER_RATIO;
        }

        if (is_int($value) || is_float($value)) {
            $ratio = (float)$value;
        } elseif (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '' || !is_numeric($trimmed)) {
                return self::DEFAULT_JITTER_RATIO;
            }
            $ratio = (float)$trimmed;
        } else {
            return self::DEFAULT_JITTER_RATIO;
        }

        if (!is_finite($ratio)) {
            return self::MIN_JITTER_RATIO;
        }

        return max(self::MIN_JITTER_RATIO, min(self::MAX_JITTER_RATIO, $ratio));
    }
}
