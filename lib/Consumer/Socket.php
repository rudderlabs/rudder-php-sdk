<?php

declare(strict_types=1);

namespace Rudder\Consumer;

use Rudder\Retry\TransportResult;

class Socket extends QueueConsumer
{
    protected string $type = 'Socket';
    private int $currentAttemptTimeoutMs = 0;
    private int $attemptBudgetUs = 0;

    /**
     * @var array{0:int,1:int}|null
     */
    private ?array $attemptOriginHrtime = null;

    private bool $forceFreshSocket = false;
    private int $lastSocketErrno = 0;
    private string $lastSocketErrstr = '';

    /**
     * Creates a new socket consumer for dispatching async requests immediately.
     *
     * @param string $secret
     * @param array $options
     *     number "timeout" - the timeout for connecting
     *     function "error_handler" - function called back on errors.
     *     bool "debug" - whether to use debug output, wait for response.
     */
    public function __construct(string $secret, array $options = [])
    {
        if (!isset($options['timeout'])) {
            $options['timeout'] = 5;
        }

        if (!isset($options['tls'])) {
            $options['tls'] = '';
        }

        parent::__construct($secret, $options);
    }

    public function flushBatch($batch): bool
    {
        return $this->deliverBatch($batch);
    }

    /**
     * Open a connection to the target host.
     *
     * @return false|resource
     */
    protected function createSocket()
    {
        [$transport, $host, $port] = $this->resolveSocketTarget();
        $configuredTimeout = (float)$this->options['timeout'];
        $remainingSeconds = $this->attemptOriginHrtime !== null
            ? ($this->remainingAttemptMicroseconds() / 1_000_000.0)
            : ($this->currentAttemptTimeoutMs > 0 ? ($this->currentAttemptTimeoutMs / 1000.0) : $configuredTimeout);
        $timeout = max(0.001, min($configuredTimeout, $remainingSeconds));

        $errno = 0;
        $errstr = '';

        if ($this->forceFreshSocket) {
            $socket = @fsockopen($transport . '://' . $host, $port, $errno, $errstr, $timeout);
        } else {
            $socket = @pfsockopen($transport . '://' . $host, $port, $errno, $errstr, $timeout);
        }

        if ($socket === false) {
            $this->lastSocketErrno = (int)$errno;
            $this->lastSocketErrstr = (string)$errstr;
            $this->handleError($this->lastSocketErrno, $this->lastSocketErrstr);
        }

        return $socket;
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
        $request = $this->createBody($messages, $wirePayload, $retryHeaders);
        if ($request === false) {
            return TransportResult::httpResponse(
                413,
                [],
                '',
                '',
                'Payload size is larger than 512KB'
            );
        }

        $this->currentAttemptTimeoutMs = max(1, $timeoutMs);
        $configuredTimeoutUs = max(1000, (int)round(((float)$this->options['timeout']) * 1_000_000));
        $this->attemptBudgetUs = min($configuredTimeoutUs, $this->currentAttemptTimeoutMs * 1000);
        /** @var array{0:int,1:int} $attemptOrigin */
        $attemptOrigin = hrtime(false);
        $this->attemptOriginHrtime = $attemptOrigin;
        $this->forceFreshSocket = $forceFreshConnection;
        $this->lastSocketErrno = 0;
        $this->lastSocketErrstr = '';

        try {
            $socket = $this->createSocket();
            if (!$socket) {
                $isTimeout = $this->lastSocketErrno === 110
                    || stripos($this->lastSocketErrstr, 'timed out') !== false
                    || $this->remainingAttemptMicroseconds() <= 0;

                return TransportResult::transportFailure(
                    $this->lastSocketErrno,
                    $this->lastSocketErrstr !== '' ? $this->lastSocketErrstr : 'Failed to open socket.',
                    $isTimeout,
                    true
                );
            }

            $writeResult = $this->writeRequest($socket, $request);
            if ($writeResult !== null) {
                fclose($socket);

                return $writeResult;
            }

            $response = $this->readHttpResponse($socket);
            fclose($socket);

            return $response;
        } finally {
            $this->attemptOriginHrtime = null;
            $this->attemptBudgetUs = 0;
        }
    }

    /**
     * Create the raw HTTP/1.1 request payload.
     *
     * @param array<int,mixed> $messages
     * @param array<string,string> $retryHeaders
     * @return string|false
     */
    private function createBody(array $messages, string $wirePayload, array $retryHeaders)
    {
        $path = $this->resolveBatchPath();
        $req = "POST {$path} HTTP/1.1\r\n";
        $req .= 'Host: ' . $this->resolveHostHeader() . "\r\n";
        $req .= 'Authorization: Basic ' . base64_encode($this->secret . ':') . "\r\n";
        $req .= "Accept: application/json\r\n";

        foreach ($this->buildRequestHeaders($messages, $retryHeaders) as $headerLine) {
            $req .= $headerLine . "\r\n";
        }

        if ($this->forceFreshSocket) {
            $req .= "Connection: close\r\n";
        }

        $req .= 'Content-length: ' . strlen($wirePayload) . "\r\n";
        $req .= "\r\n";
        $req .= $wirePayload;

        // Verify payload size is below 512KB
        if (strlen($req) >= 500 * 1024) {
            $msg = 'Payload size is larger than 512KB';
            error_log('[Analytics][' . $this->type . '] ' . $msg);

            return false;
        }

        return $req;
    }

    /**
     * @param resource $socket
     */
    private function writeRequest($socket, string $request): ?TransportResult
    {
        $bytesTotal = strlen($request);
        $bytesWritten = 0;

        while ($bytesWritten < $bytesTotal) {
            if (!$this->applyRemainingStreamTimeout($socket)) {
                $message = 'Socket timed out writing request.';
                $this->handleError(110, $message);

                return TransportResult::transportFailure(110, $message, true, true);
            }

            $written = @fwrite($socket, substr($request, $bytesWritten));
            if ($written === false || $written === 0) {
                $meta = stream_get_meta_data($socket);
                $timedOut = (bool)($meta['timed_out'] ?? false) || $this->remainingAttemptMicroseconds() <= 0;
                $message = $timedOut ? 'Socket timed out writing request.' : 'Failed to write to socket.';
                $this->handleError($timedOut ? 110 : 13, $message);

                return TransportResult::transportFailure($timedOut ? 110 : 13, $message, $timedOut, true);
            }

            $bytesWritten += $written;
        }

        return null;
    }

    /**
     * Read HTTP status line, headers, and bounded response body after headers arrive.
     *
     * @param resource $socket
     */
    private function readHttpResponse($socket): TransportResult
    {
        while (true) {
            if (!$this->applyRemainingStreamTimeout($socket)) {
                return TransportResult::transportFailure(110, 'Socket timed out reading response headers.', true);
            }

            $statusLine = @fgets($socket, 8192);
            if ($statusLine === false || !str_ends_with($statusLine, "\n")) {
                $meta = stream_get_meta_data($socket);
                $timedOut = (bool)($meta['timed_out'] ?? false)
                    || ($statusLine === false && $this->remainingAttemptMicroseconds() <= 0);
                if ($statusLine === false || $timedOut) {
                    $message = $timedOut
                        ? 'Socket timed out reading response headers.'
                        : 'Failed to read response headers from socket.';

                    return TransportResult::transportFailure($timedOut ? 110 : 13, $message, $timedOut);
                }
            }

            $trimmedStatus = rtrim($statusLine, "\r\n");
            if ($trimmedStatus === '') {
                continue;
            }

            if (preg_match('#^HTTP/\d+(?:\.\d+)?\s+(\d{3})(?:\s+(.*))?$#i', $trimmedStatus, $matches) !== 1) {
                return TransportResult::transportFailure(13, 'Malformed HTTP status line from socket.', false);
            }

            $statusCode = (int)$matches[1];
            $statusReason = isset($matches[2]) ? trim($matches[2]) : '';
            $headers = [];
            $headersTerminated = false;
            $headerReadTimedOut = false;

            while (true) {
                if (!$this->applyRemainingStreamTimeout($socket)) {
                    $headerReadTimedOut = true;
                    break;
                }

                $headerLine = @fgets($socket, 8192);
                if ($headerLine === false) {
                    break;
                }

                if (!str_ends_with($headerLine, "\n")) {
                    $meta = stream_get_meta_data($socket);
                    if ((bool)($meta['timed_out'] ?? false)) {
                        $headerReadTimedOut = true;
                        break;
                    }
                }

                if (rtrim($headerLine, "\r\n") === '') {
                    $headersTerminated = true;
                    break;
                }

                $headerParts = explode(':', $headerLine, 2);
                if (count($headerParts) === 2) {
                    $headers[strtolower(trim($headerParts[0]))] = trim($headerParts[1]);
                }
            }

            if (!$headersTerminated) {
                $meta = stream_get_meta_data($socket);
                $timedOut = $headerReadTimedOut
                    || (bool)($meta['timed_out'] ?? false)
                    || $this->remainingAttemptMicroseconds() <= 0;
                $message = $timedOut
                    ? 'Socket timed out reading response headers.'
                    : 'Connection closed before HTTP headers completed.';

                return TransportResult::transportFailure($timedOut ? 110 : 13, $message, $timedOut);
            }

            if ($statusCode >= 100 && $statusCode < 200) {
                continue;
            }

            break;
        }

        $body = $this->readResponseBody($socket, $statusCode, $headers);

        return TransportResult::httpResponse($statusCode, $headers, $body, $statusReason);
    }

    /**
     * @param resource $socket
     * @param array<string,string> $headers
     */
    private function readResponseBody($socket, int $statusCode, array $headers): string
    {
        if ($statusCode === 204 || $statusCode === 304) {
            return '';
        }

        $limit = TransportResult::MAX_BODY_BYTES;
        if (strtolower($headers['transfer-encoding'] ?? '') === 'chunked') {
            $body = '';
            while (strlen($body) < $limit) {
                $size = $this->readChunkSize($socket, $statusCode);
                if ($size === 0) {
                    break;
                }

                $part = $this->readBodyBytes($socket, min($size, $limit - strlen($body)), $statusCode);
                $body .= $part;
                if (strlen($body) === $limit || strlen($part) < $size) {
                    break;
                }
                if ($this->readBodyBytes($socket, 2, $statusCode) !== "\r\n") {
                    break;
                }
            }

            return $body;
        }

        if (isset($headers['content-length']) && preg_match('/^\d+$/D', $headers['content-length']) === 1) {
            $limit = min($limit, (int)$headers['content-length']);
        }

        return $this->readBodyBytes($socket, $limit, $statusCode);
    }

    /**
     * @param resource $socket
     */
    private function readBodyBytes($socket, int $length, int $statusCode): string
    {
        $body = '';
        while (strlen($body) < $length) {
            if (!$this->applyRemainingStreamTimeout($socket)) {
                $this->logBodyReadTimeout($statusCode);
                break;
            }

            $chunk = @fread($socket, min(8192, $length - strlen($body)));
            if ($chunk === false || $chunk === '') {
                if (stream_get_meta_data($socket)['timed_out']) {
                    $this->logBodyReadTimeout($statusCode);
                }
                break;
            }
            $body .= $chunk;
        }

        return $body;
    }

    /**
     * Read a bounded chunk-size line under the same deadline as the payload.
     * @param resource $socket
     */
    private function readChunkSize($socket, int $statusCode): int
    {
        $line = '';
        while (strlen($line) < 8192) {
            $byte = $this->readBodyBytes($socket, 1, $statusCode);
            if ($byte === '') {
                break;
            }
            $line .= $byte;
            if ($byte === "\n") {
                if (preg_match('/^([0-9a-f]+)(?:[ \t]*;[^\r\n]*)?\r\n$/iD', $line, $match) !== 1) {
                    break;
                }

                return (int)min(TransportResult::MAX_BODY_BYTES, hexdec($match[1]));
            }
        }

        return 0;
    }

    private function logBodyReadTimeout(int $statusCode): void
    {
        if ($this->debug()) {
            error_log(sprintf('[Analytics][%s] Body read timed out after HTTP %d.', $this->type, $statusCode));
        }
    }

    /**
     * @param resource $socket
     */
    private function applyRemainingStreamTimeout($socket): bool
    {
        $remainingUs = $this->remainingAttemptMicroseconds();
        if ($remainingUs <= 0) {
            return false;
        }

        return stream_set_timeout(
            $socket,
            intdiv($remainingUs, 1_000_000),
            $remainingUs % 1_000_000
        );
    }

    private function remainingAttemptMicroseconds(): int
    {
        if ($this->attemptOriginHrtime === null) {
            return max(1, $this->currentAttemptTimeoutMs) * 1000;
        }

        /** @var array{0:int,1:int} $now */
        $now = hrtime(false);
        $deltaSec = $now[0] - $this->attemptOriginHrtime[0];
        $deltaNano = $now[1] - $this->attemptOriginHrtime[1];
        if ($deltaNano < 0) {
            $deltaSec--;
            $deltaNano += 1_000_000_000;
        }

        if ($deltaSec > 600) {
            return 0;
        }

        $elapsedUs = ($deltaSec * 1_000_000) + intdiv($deltaNano, 1000);

        return $this->attemptBudgetUs - $elapsedUs;
    }

    /**
     * @return array{0:string,1:string,2:int}
     */
    private function resolveSocketTarget(): array
    {
        $parts = parse_url($this->protocol . $this->host);
        $scheme = strtolower((string)($parts['scheme'] ?? ($this->protocol === 'http://' ? 'http' : 'https')));
        $host = $parts['host'] ?? $this->host;

        if ($scheme === 'http') {
            return ['tcp', $host, (int)($parts['port'] ?? 80)];
        }

        $transport = $this->options['tls'] ? 'tls' : 'ssl';

        return [$transport, $host, (int)($parts['port'] ?? 443)];
    }

    private function resolveHostHeader(): string
    {
        $parts = parse_url($this->protocol . $this->host);
        if (!isset($parts['host'])) {
            return $this->host;
        }

        return isset($parts['port']) ? $parts['host'] . ':' . $parts['port'] : $parts['host'];
    }

    private function resolveBatchPath(): string
    {
        $parts = parse_url($this->protocol . $this->host);
        $basePath = isset($parts['path']) ? rtrim($parts['path'], '/') : '';

        return $basePath . '/v1/batch';
    }
}
