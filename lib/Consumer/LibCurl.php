<?php

declare(strict_types=1);

namespace Rudder\Consumer;

use Rudder\Retry\TransportResult;

class LibCurl extends QueueConsumer
{
    protected string $type = 'LibCurl';

    /**
     * Make a sync request to our API and retry transient failures under the shared retry policy.
     * @param array $messages array of all the messages to send
     * @return bool whether the request succeeded
     */
    public function flushBatch(array $messages): bool
    {
        return $this->deliverBatch($messages);
    }

    /**
     * @param array<int,mixed> $messages
     * @param array<string,string> $retryHeaders
     */
    protected function sendHttpRequest(
        array $messages,
        string $wirePayload,
        array $retryHeaders,
        int $timeoutMs,
        bool $forceFreshConnection = false
    ): TransportResult {
        $url = $this->protocol . $this->host . '/v1/batch';
        $ch = curl_init();
        $responseHeaders = [];
        $statusCode = 0;
        $statusReason = '';
        $headersComplete = false;
        $body = '';
        $bodyLimitReached = false;

        $effectiveTimeoutMs = $this->curl_timeout > 0
            ? min($this->curl_timeout * 1000, $timeoutMs)
            : $timeoutMs;
        $effectiveConnectTimeoutMs = $this->curl_connecttimeout > 0
            ? min($this->curl_connecttimeout * 1000, $effectiveTimeoutMs)
            : $effectiveTimeoutMs;

        curl_setopt($ch, CURLOPT_USERPWD, $this->secret . ':');
        curl_setopt($ch, CURLOPT_POSTFIELDS, $wirePayload);
        curl_setopt($ch, CURLOPT_NOSIGNAL, true);
        curl_setopt($ch, CURLOPT_TIMEOUT_MS, max(1, $effectiveTimeoutMs));
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, max(1, $effectiveConnectTimeoutMs));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $this->buildRequestHeaders($messages, $retryHeaders));
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt(
            $ch,
            CURLOPT_WRITEFUNCTION,
            static function ($handle, string $chunk) use (&$body, &$bodyLimitReached): int {
                $remaining = TransportResult::MAX_BODY_BYTES - strlen($body);
                $body .= substr($chunk, 0, $remaining);
                if (strlen($body) === TransportResult::MAX_BODY_BYTES) {
                    // Stop the transfer now, even when the server stalls after this chunk.
                    $bodyLimitReached = true;
                    return 0;
                }

                return strlen($chunk);
            }
        );

        if ($forceFreshConnection) {
            curl_setopt($ch, CURLOPT_FRESH_CONNECT, true);
            curl_setopt($ch, CURLOPT_FORBID_REUSE, true);
        }

        curl_setopt(
            $ch,
            CURLOPT_HEADERFUNCTION,
            static function (...$curlHeaderArgs) use (
                &$responseHeaders,
                &$statusCode,
                &$statusReason,
                &$headersComplete,
                &$body
            ): int {
                $curlHandle = $curlHeaderArgs[0];
                $headerLine = (string)$curlHeaderArgs[1];
                $headerLength = strlen($headerLine);
                $trimmed = rtrim($headerLine, "\r\n");

                if ($trimmed === '') {
                    $originStatus = (int)curl_getinfo($curlHandle, CURLINFO_HTTP_CODE);
                    if ($originStatus === 0) {
                        $statusCode = 0;
                        $statusReason = '';
                        $responseHeaders = [];
                        $headersComplete = false;
                    } elseif ($originStatus >= 200 && $statusCode >= 200) {
                        $headersComplete = true;
                    }

                    return $headerLength;
                }

                if (preg_match('#^HTTP/\d+(?:\.\d+)?\s+(\d{3})(?:\s+(.*))?$#i', $trimmed, $matches) === 1) {
                    $body = '';
                    $statusCode = (int)$matches[1];
                    $statusReason = isset($matches[2]) ? trim($matches[2]) : '';
                    $responseHeaders = [];
                    $headersComplete = false;

                    return $headerLength;
                }

                // Trailers cannot replace the retry policy from the final response headers.
                if ($headersComplete) {
                    return $headerLength;
                }

                $headerParts = explode(':', $trimmed, 2);
                if (count($headerParts) === 2) {
                    $responseHeaders[strtolower(trim($headerParts[0]))] = trim($headerParts[1]);
                }

                return $headerLength;
            }
        );

        curl_exec($ch);
        $err = curl_error($ch);
        $errorCode = curl_errno($ch);
        $resolvedStatus = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($headersComplete && $resolvedStatus >= 200 && $statusCode >= 200) {
            if ($err !== '' && !$bodyLimitReached && $this->debug()) {
                error_log(
                    sprintf('[Analytics][%s] Body read failed after HTTP %d: %s', $this->type, $resolvedStatus, $err)
                );
            }

            return TransportResult::httpResponse($resolvedStatus, $responseHeaders, $body, $statusReason);
        }

        if ($err === '' && $resolvedStatus > 0) {
            return TransportResult::httpResponse($resolvedStatus, $responseHeaders, $body, $statusReason);
        }

        $this->handleError($errorCode, $err !== '' ? $err : 'cURL transport failure');

        return TransportResult::transportFailure(
            $errorCode,
            $err !== '' ? $err : 'cURL transport failure',
            $errorCode === CURLE_OPERATION_TIMEDOUT,
            true
        );
    }
}
