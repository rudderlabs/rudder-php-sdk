<?php

declare(strict_types=1);

namespace Rudder\Retry;

/**
 * Low-level HTTP transport attempt outcome returned by consumer transport adapters.
 */
final class TransportResult
{
    public const MAX_BODY_BYTES = 65536;

    /**
     * @param array<string,string> $headers
     */
    public function __construct(
        public readonly bool $headersComplete,
        public readonly int $statusCode,
        public readonly array $headers,
        public readonly string $body,
        public readonly string $statusReason,
        public readonly int $errorCode,
        public readonly string $errorMessage,
        public readonly bool $isTimeout,
        public readonly bool $errorReported = false
    ) {
    }

    /**
     * @param array<string,string> $headers
     */
    public static function httpResponse(
        int $statusCode,
        array $headers,
        string $body,
        string $statusReason = '',
        string $errorMessage = ''
    ): self {
        return new self(
            true,
            $statusCode,
            $headers,
            $body,
            $statusReason,
            $statusCode,
            $errorMessage !== '' ? $errorMessage : ($body !== '' ? $body : $statusReason),
            false,
            false
        );
    }

    public function serverMessage(): ?string
    {
        if ($this->body === '' || preg_match('//u', $this->body) !== 1) {
            return null;
        }

        if (!str_starts_with(ltrim($this->body), '{')) {
            return $this->body;
        }

        $decoded = json_decode($this->body, true);

        return is_array($decoded) && is_string($decoded['message'] ?? null) ? $decoded['message'] : $this->body;
    }

    public static function transportFailure(
        int $errorCode,
        string $errorMessage,
        bool $isTimeout,
        bool $errorReported = false
    ): self {
        return new self(
            false,
            0,
            [],
            '',
            '',
            $errorCode,
            $errorMessage,
            $isTimeout,
            $errorReported
        );
    }
}
