<?php

declare(strict_types=1);

namespace Rudder\Retry;

/**
 * Pure classification, Retry-After parsing, delay selection, and retry header helpers.
 */
final class RetryPolicy
{
    public const HEADER_RETRY_ATTEMPT = 'Rsa-Retry-Attempt';
    public const HEADER_SINCE_LAST_ATTEMPT = 'Rsa-Since-Last-Attempt';
    public const HEADER_SINCE_FIRST_ATTEMPT = 'Rsa-Since-First-Attempt';
    public const HEADER_RETRY_REASON = 'Rsa-Retry-Reason';

    /**
     * Explicit terminal 4xx statuses whose unchanged payloads must not be retried.
     *
     * @var array<int,array{0:string,1:string}>
     */
    private const TERMINAL_4XX_MAP = [
        400 => ['bad-request', 'drop_or_report_bad_payload'],
        401 => ['invalid-write-key', 'pause_or_stop_until_config_changes'],
        403 => ['forbidden', 'surface_authorization_or_dataplane_config_error'],
        404 => ['not-found', 'pause_source_or_surface_endpoint_config_error'],
        415 => ['unsupported-media-type', 'surface_sdk_or_gateway_content_type_error'],
        422 => ['unprocessable-payload', 'drop_or_report_schema_or_content_issue'],
    ];

    /**
     * Classify a completed HTTP response (status line and headers received).
     *
     * @param array<string,string> $headers
     */
    public static function classifyResponse(
        int $statusCode,
        array $headers = [],
        int $batchEventCount = 1,
        bool $sdkCanSplitBatch = true
    ): DeliveryDecision {
        if ($statusCode >= 200 && $statusCode < 300) {
            return new DeliveryDecision(
                DeliveryDecision::CLASSIFICATION_SUCCESS,
                null,
                $statusCode,
                null,
                DeliveryDecision::COOLDOWN_NONE
            );
        }

        if ($statusCode === 413) {
            $action = ($batchEventCount > 1 && $sdkCanSplitBatch)
                ? 'split_if_supported_otherwise_drop_or_report'
                : 'drop_or_report_oversized_payload';

            return new DeliveryDecision(
                DeliveryDecision::CLASSIFICATION_TERMINAL,
                'payload-too-large',
                $statusCode,
                null,
                DeliveryDecision::COOLDOWN_NONE,
                $action
            );
        }

        if (isset(self::TERMINAL_4XX_MAP[$statusCode])) {
            [$reason, $action] = self::TERMINAL_4XX_MAP[$statusCode];

            return new DeliveryDecision(
                DeliveryDecision::CLASSIFICATION_TERMINAL,
                $reason,
                $statusCode,
                null,
                DeliveryDecision::COOLDOWN_NONE,
                $action
            );
        }

        if ($statusCode === 429) {
            return new DeliveryDecision(
                DeliveryDecision::CLASSIFICATION_RETRYABLE,
                'server-429',
                $statusCode,
                self::parseRetryAfterMs($headers),
                DeliveryDecision::COOLDOWN_SOURCE_WRITE_KEY
            );
        }

        if ($statusCode >= 400 && $statusCode <= 599) {
            return new DeliveryDecision(
                DeliveryDecision::CLASSIFICATION_RETRYABLE,
                'server-' . $statusCode,
                $statusCode,
                self::parseRetryAfterMs($headers),
                DeliveryDecision::COOLDOWN_NONE
            );
        }

        return new DeliveryDecision(
            DeliveryDecision::CLASSIFICATION_TERMINAL,
            'protocol-incompatible',
            $statusCode,
            null,
            DeliveryDecision::COOLDOWN_NONE,
            'surface_config_error'
        );
    }

    /**
     * Classify a transport failure that occurred before a final HTTP status completed.
     */
    public static function classifyTransportFailure(bool $isTimeout, bool $isKnownNetwork = true): DeliveryDecision
    {
        if ($isTimeout) {
            $reason = 'client-timeout';
        } elseif ($isKnownNetwork) {
            $reason = 'client-network';
        } else {
            $reason = 'client-unknown';
        }

        return new DeliveryDecision(
            DeliveryDecision::CLASSIFICATION_RETRYABLE,
            $reason,
            null,
            null,
            DeliveryDecision::COOLDOWN_NONE
        );
    }

    /**
     * Parse Retry-After delay-seconds on retryable responses.
     *
     * HTTP-date and non-numeric values return null per V1 of the retry specification.
     *
     * @param array<string,string> $headers
     */
    public static function parseRetryAfterMs(array $headers): ?int
    {
        $normalizedHeaders = array_change_key_case($headers, CASE_LOWER);
        if (!isset($normalizedHeaders['retry-after'])) {
            return null;
        }

        $value = trim((string)$normalizedHeaders['retry-after']);
        if (preg_match('/^\d+$/', $value) !== 1) {
            return null;
        }

        $maxSeconds = intdiv(PHP_INT_MAX, 1000);
        if ((int)$value >= $maxSeconds && strlen($value) >= strlen((string)$maxSeconds)) {
            $secondsFloat = (float)$value;
            if ($secondsFloat >= (float)$maxSeconds) {
                return PHP_INT_MAX;
            }
        }

        return (int)$value * 1000;
    }

    /**
     * Compute the un-jittered delay floor in milliseconds for the given 1-based retry attempt.
     */
    public static function selectDelayFloorMs(RetryConfig $config, int $retryNumber, DeliveryDecision $decision): int
    {
        $attemptIndex = max(0, $retryNumber - 1);
        $backoff = $config->retryBaseDelay;

        for ($i = 0; $i < $attemptIndex; $i++) {
            if ($backoff >= $config->maxRetryDelay) {
                $backoff = $config->maxRetryDelay;
                break;
            }

            $backoff = min($config->maxRetryDelay, $backoff * 2);
        }

        $backoff = min($config->maxRetryDelay, $backoff);

        if ($decision->retryAfterMs !== null) {
            return max($backoff, $decision->retryAfterMs);
        }

        if ($decision->reason === 'server-429') {
            return max($backoff, $config->rateLimitFallbackDelay);
        }

        return $backoff;
    }

    /**
     * Apply non-negative additive jitter above the selected delay floor.
     */
    public static function applyPositiveJitter(int $floorMs, float $jitterRatio, float $jitterUnit): int
    {
        if ($floorMs <= 0) {
            return 0;
        }

        if (!is_finite($jitterRatio) || $jitterRatio <= 0.0) {
            return $floorMs;
        }

        $unit = is_finite($jitterUnit) ? max(0.0, min(1.0, $jitterUnit)) : 0.0;
        $ratio = max(0.0, min(1.0, $jitterRatio));
        $extra = (int)round($floorMs * $ratio * $unit);

        return $floorMs + max(0, $extra);
    }

    /**
     * Build Rsa-* retry metadata headers for retry attempts (empty on initial attempt 0).
     *
     * @return array<string,string>
     */
    public static function buildRetryHeaders(
        int $retryAttempt,
        int $sinceLastAttemptMs,
        int $sinceFirstAttemptMs,
        string $reason
    ): array {
        if ($retryAttempt < 1) {
            return [];
        }

        return [
            self::HEADER_RETRY_ATTEMPT => (string)$retryAttempt,
            self::HEADER_SINCE_LAST_ATTEMPT => (string)max(0, $sinceLastAttemptMs),
            self::HEADER_SINCE_FIRST_ATTEMPT => (string)max(0, $sinceFirstAttemptMs),
            self::HEADER_RETRY_REASON => $reason,
        ];
    }
}
