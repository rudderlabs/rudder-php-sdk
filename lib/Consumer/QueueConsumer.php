<?php

declare(strict_types=1);

namespace Rudder\Consumer;

use LogicException;
use Rudder\DeliveryOutcome;
use Rudder\DeliveryOutcomeKind;
use Rudder\Retry\DeferredBatch;
use Rudder\Retry\DeliveryDecision;
use Rudder\Retry\RetryConfig;
use Rudder\Retry\RetryPolicy;
use Rudder\Retry\TransportResult;
use Rudder\RudderException;

abstract class QueueConsumer extends Consumer
{
    protected string $type = 'QueueConsumer';
    protected string $protocol = 'https://';

    /**
     * @var array<int,mixed>
     */
    protected array $queue;
    protected int $max_queue_size = 10000;
    protected int $max_queue_size_bytes = 33554432; //32M
    protected int $flush_at = 100;
    protected int $max_batch_size_bytes = 512000; //500kb
    protected int $max_item_size_bytes = 32000; // 32kb
    protected RetryConfig $retryConfig;
    protected string $host = '';
    protected bool $compress_request = true;
    protected int $flush_interval_in_mills = 10000; //frequency in milliseconds to send data, default 10
    protected int $curl_timeout = 0; // by default this is infinite
    protected int $curl_connecttimeout = 300;

    /**
     * @var array<int,DeferredBatch>
     */
    private array $deferredBatches = [];

    private bool $allowDeferral = false;
    private bool $isShuttingDown = false;
    private int $deliveredItemCount = 0;

    /**
     * messageIds of items acknowledged with HTTP 2xx, or null when tracking is off.
     *
     * @var array<int,string>|null
     */
    private ?array $deliveredMessageIds = null;

    /**
     * Process-wide 429 cooldown registry keyed by data plane URL + write key.
     *
     * @var array<string,int>
     */
    private static array $cooldownRegistry = [];

    /**
     * Process-start monotonic clock origin from hrtime(false) [seconds, nanoseconds].
     *
     * @var array{0:int,1:int}|null
     */
    private static ?array $monotonicOrigin = null;

    /**
     * Store our secret and options as part of this consumer
     * @param string $secret
     * @param array $options
     */
    public function __construct(string $secret, array $options = [])
    {
        parent::__construct($secret, $options);

        if (isset($options['max_queue_size'])) {
            $maxQueueSize = $this->parsePositiveIntOption($options['max_queue_size']);
            if ($maxQueueSize === null) {
                $msg = 'Max queue size must be a positive integer';
                error_log('[Analytics][' . $this->type . '] ' . $msg);
            } else {
                $this->max_queue_size = $maxQueueSize;
            }
        }

        if (isset($options['max_queue_size_bytes'])) {
            $maxQueueSizeBytes = $this->parsePositiveIntOption($options['max_queue_size_bytes']);
            if ($maxQueueSizeBytes === null) {
                $msg = 'Max queue size in bytes must be a positive integer';
                error_log('[Analytics][' . $this->type . '] ' . $msg);
            } else {
                $this->max_queue_size_bytes = $maxQueueSizeBytes;
            }
        }

        if (isset($options['max_item_size_bytes'])) {
            $maxItemSizeBytes = $this->parsePositiveIntOption($options['max_item_size_bytes']);
            if ($maxItemSizeBytes === null) {
                $msg = 'Max item size in bytes must be a positive integer';
                error_log('[Analytics][' . $this->type . '] ' . $msg);
            } else {
                $this->max_item_size_bytes = $maxItemSizeBytes;
            }
        }

        if (isset($options['batch_size'])) {
            if ($options['batch_size'] < 1) {
                $msg = 'Batch Size must not be less than 1';
                error_log('[Analytics][' . $this->type . '] ' . $msg);
            } else {
                $msg = 'WARNING: batch_size option to be deprecated soon, please use new option flush_at';
                error_log('[Analytics][' . $this->type . '] ' . $msg);
                $this->flush_at = $options['batch_size'];
            }
        }

        if (isset($options['flush_at'])) {
            if ($options['flush_at'] < 1) {
                $msg = 'Flush at Size must not be less than 1';
                error_log('[Analytics][' . $this->type . '] ' . $msg);
            } else {
                $this->flush_at = $options['flush_at'];
            }
        }

        $rawDataPlaneUrl = $options['data_plane_url'] ?? $options['host'] ?? null;
        if (!is_string($rawDataPlaneUrl) || trim($rawDataPlaneUrl) === '') {
            throw new RudderException("Missing required 'data_plane_url' option");
        }

        $normalizedHost = trim((string)preg_replace('(^https?://)i', '', trim($rawDataPlaneUrl)));
        if ($normalizedHost === '') {
            throw new RudderException("Missing required 'data_plane_url' option");
        }
        $this->host = $normalizedHost;

        if (isset($options['compress_request'])) {
            $this->compress_request = (bool)$options['compress_request'];
        }

        if (isset($options['flush_interval'])) {
            if ($options['flush_interval'] < 1000) {
                $msg = 'Flush interval must not be less than 1 second';
                error_log('[Analytics][' . $this->type . '] ' . $msg);
            } else {
                $this->flush_interval_in_mills = $options['flush_interval'];
            }
        }

        if (isset($options['curl_timeout'])) {
            $this->curl_timeout = $options['curl_timeout'];
        }

        if (isset($options['curl_connecttimeout'])) {
            $this->curl_connecttimeout = $options['curl_connecttimeout'];
        }

        if (isset($options['ssl']) && $options['ssl'] == false) {
            $this->protocol = 'http://';
        }

        $this->retryConfig = RetryConfig::fromOptions($options, $this->type);
        $this->queue = [];
    }

    public function __destruct()
    {
        // Flush our queue on destruction
        $this->isShuttingDown = true;
        $this->flush();
    }

    /**
     * Reset the process-wide 429 cooldown registry (primarily for test isolation).
     */
    public static function resetCooldowns(): void
    {
        self::$cooldownRegistry = [];
    }

    public function getRetryConfig(): RetryConfig
    {
        return $this->retryConfig;
    }

    /**
     * Return the cumulative count of event items delivered with HTTP 2xx on this consumer instance.
     *
     * The fork_curl consumer counts items only in debug mode, where it waits for the response.
     */
    public function getDeliveredItemCount(): int
    {
        return $this->deliveredItemCount;
    }

    /**
     * Remove and return all deferred and queued messages so callers can persist undelivered records externally.
     *
     * @return array<int,mixed>
     */
    public function drainPendingMessages(): array
    {
        $pending = $this->deferredMessages();
        foreach ($this->queue as $queuedItem) {
            $pending[] = $queuedItem;
        }

        $this->deferredBatches = [];
        $this->queue = [];

        return $pending;
    }

    /**
     * Start recording the messageId of each item that the data plane acknowledges with HTTP 2xx.
     *
     * Tracking is off by default so that long-running processes do not keep a growing list.
     * Call drainDeliveredMessageIds() to read and clear the recorded IDs.
     */
    public function trackDeliveredMessageIds(): void
    {
        $this->deliveredMessageIds ??= [];
    }

    /**
     * Remove and return the messageIds recorded since tracking started or since the last drain.
     *
     * Returns one entry for each acknowledged item, so a messageId that was delivered twice appears twice.
     *
     * @return array<int,string>
     */
    public function drainDeliveredMessageIds(): array
    {
        if ($this->deliveredMessageIds === null) {
            return [];
        }

        $ids = $this->deliveredMessageIds;
        $this->deliveredMessageIds = [];

        return $ids;
    }

    /**
     * Record items that the data plane acknowledged with HTTP 2xx.
     *
     * @param array<int,mixed> $messages
     */
    protected function recordDeliveredMessages(array $messages): void
    {
        $this->deliveredItemCount += count($messages);

        if ($this->deliveredMessageIds === null) {
            return;
        }

        foreach ($messages as $message) {
            if (is_array($message) && isset($message['messageId']) && is_string($message['messageId'])) {
                $this->deliveredMessageIds[] = $message['messageId'];
            }
        }
    }

    /**
     * Flushes our queue of messages by batching them to the server
     */
    public function flush(): bool
    {
        if ($this->deferredBatches === [] && $this->queue === []) {
            return true;
        }

        $noExpiredDeferred = $this->expireAttemptedDeferredBatches();
        $expiredOutcome = $noExpiredDeferred ? null : $this->lastDeliveryOutcome;

        if ($this->deferredBatches === [] && $this->queue === []) {
            return $noExpiredDeferred;
        }

        if (!$this->waitOrDeferScopeCooldown()) {
            if (!$noExpiredDeferred && $expiredOutcome !== null) {
                $this->lastDeliveryOutcome = $expiredOutcome;
            }
            if ($this->isShuttingDown) {
                $this->discardRemainingDeferredBatchesOnShutdown();
            }

            return false;
        }

        $this->allowDeferral = true;
        $success = true;

        try {
            $success = $this->flushDeferredBatches();
            $count = count($this->queue);

            while ($count > 0 && $success) {
                $batch = $this->takeNextBatch();

                if (strlen(serialize($batch)) >= $this->max_batch_size_bytes) {
                    $msg = 'Batch size is larger than 512KB';
                    error_log('[Analytics][' . $this->type . '] ' . $msg);
                    $this->lastDeliveryOutcome = null;

                    return false;
                }

                $success = $this->flushBatch($batch);

                $count = count($this->queue);

                if ($success && $count > 0 && $this->flush_interval_in_mills > 0) {
                    $this->sleepMicroseconds($this->flush_interval_in_mills * 1000);
                }
            }
        } finally {
            $this->allowDeferral = false;
            if ($this->isShuttingDown) {
                $this->discardRemainingDeferredBatchesOnShutdown();
            }
        }

        if (!$noExpiredDeferred && $success && $expiredOutcome !== null) {
            $this->lastDeliveryOutcome = $expiredOutcome;
        }

        return $noExpiredDeferred && $success;
    }

    /**
     * Tracks a user action
     *
     * @param array $message
     * @return bool whether the track call succeeded
     */
    public function track(array $message): bool
    {
        return $this->enqueue($message);
    }

    /**
     * Adds an item to our queue.
     * @param mixed $item
     * @return bool whether call has succeeded
     */
    protected function enqueue($item): bool
    {
        $count = count($this->queue) + $this->deferredItemCount();

        if ($count >= $this->max_queue_size) {
            $msg = sprintf('Queue size limit of %d items reached', $this->max_queue_size);
            $this->recordQueueFull($msg);

            return false;
        }

        $encodedItem = json_encode($item);
        if ($encodedItem === false) {
            $msg = 'Failed to encode item payload';
            error_log('[Analytics][' . $this->type . '] ' . $msg);
            $this->lastDeliveryOutcome = null;

            return false;
        }

        if (strlen($encodedItem) >= $this->max_item_size_bytes) {
            $msg = sprintf('Item size is larger than %d bytes', $this->max_item_size_bytes);
            error_log('[Analytics][' . $this->type . '] ' . $msg);
            $this->lastDeliveryOutcome = null;

            return false;
        }

        if (strlen(serialize([$item])) >= $this->max_batch_size_bytes) {
            $msg = sprintf('Item size exceeds max batch size of %d bytes', $this->max_batch_size_bytes);
            error_log('[Analytics][' . $this->type . '] ' . $msg);
            $this->lastDeliveryOutcome = null;

            return false;
        }

        $prospectiveQueue = $this->deferredMessages();
        foreach ($this->queue as $queuedItem) {
            $prospectiveQueue[] = $queuedItem;
        }
        $prospectiveQueue[] = $item;
        if (strlen(serialize($prospectiveQueue)) >= $this->max_queue_size_bytes) {
            $msg = sprintf('Queue size is larger than %d bytes', $this->max_queue_size_bytes);
            $this->recordQueueFull($msg);

            return false;
        }

        $count = array_push($this->queue, $item);

        if ($count >= $this->flush_at) {
            return $this->flush();
        }

        return true;
    }

    /**
     * Tags traits about the user.
     *
     * @param array $message
     * @return bool whether the identify call succeeded
     */
    public function identify(array $message): bool
    {
        return $this->enqueue($message);
    }

    /**
     * Tags traits about the group.
     *
     * @param array $message
     * @return bool whether the group call succeeded
     */
    public function group(array $message): bool
    {
        return $this->enqueue($message);
    }

    /**
     * Tracks a page view.
     *
     * @param array $message
     * @return bool whether the page call succeeded
     */
    public function page(array $message): bool
    {
        return $this->enqueue($message);
    }

    /**
     * Tracks a screen view.
     *
     * @param array $message
     * @return bool whether the screen call succeeded
     */
    public function screen(array $message): bool
    {
        return $this->enqueue($message);
    }

    /**
     * Aliases from one user id to another
     *
     * @param array $message
     * @return bool whether the alias call succeeded
     */
    public function alias(array $message): bool
    {
        return $this->enqueue($message);
    }

    /**
     * Deliver a single batch using the shared HTTP error retry policy.
     *
     * @param array<int,mixed> $messages
     */
    protected function deliverBatch(array $messages): bool
    {
        if ($messages === []) {
            return true;
        }

        $jsonPayload = json_encode($this->payload($messages));
        if ($jsonPayload === false) {
            $this->handleError(400, 'Failed to encode batch payload');
            $this->lastDeliveryOutcome = new DeliveryOutcome(
                DeliveryOutcomeKind::Terminal,
                'bad-request',
                null,
                0,
                0
            );

            return false;
        }

        return $this->deliverBatchState(new DeferredBatch($messages, $jsonPayload));
    }

    /**
     * Execute a single HTTP request attempt for a batch payload.
     *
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
        throw new LogicException(sprintf('%s must implement sendHttpRequest().', static::class));
    }

    /**
     * Build standard HTTP request headers shared by HTTP consumers.
     *
     * @param array<int,mixed> $messages
     * @param array<string,string> $retryHeaders
     * @return array<int,string>
     */
    protected function buildRequestHeaders(array $messages, array $retryHeaders = []): array
    {
        $headers = ['Content-Type: application/json'];

        if ($this->compress_request) {
            $headers[] = 'Content-Encoding: gzip';
        }

        $library = $messages[0]['context']['library'];
        $libName = $library['name'];
        $libVersion = $library['version'];
        $headers[] = "User-Agent: $libName/$libVersion";

        if (count($messages) === 1) {
            $anonymousIdRequestHeader = '';
            if (!empty($messages[0]['userId'])) {
                $anonymousIdRequestHeader = $messages[0]['userId'];
            } elseif (!empty($messages[0]['anonymousId'])) {
                $anonymousIdRequestHeader = $messages[0]['anonymousId'];
            }

            if (!empty($anonymousIdRequestHeader)) {
                $encodedAnonymousId = base64_encode((string)$anonymousIdRequestHeader);
                $headers[] = "AnonymousId: $encodedAnonymousId";
            }
        }

        foreach ($retryHeaders as $name => $value) {
            $headers[] = "$name: $value";
        }

        return $headers;
    }

    /**
     * Given a batch of messages the method returns
     * a valid payload.
     *
     * @param array $batch
     * @return array
     */
    protected function payload(array $batch): array
    {
        return [
            'batch'  => $batch,
            'sentAt' => date('c'),
        ];
    }

    protected function isSuccessStatusCode(int $statusCode): bool
    {
        return $statusCode >= 200 && $statusCode < 300;
    }

    protected function isRetryableStatusCode(int $statusCode): bool
    {
        if ($statusCode === 0) {
            return true;
        }

        return RetryPolicy::classifyResponse($statusCode)->isRetryable();
    }

    protected function canRetryStatusCode(int $statusCode, int $retries): bool
    {
        return $this->isRetryableStatusCode($statusCode) && $retries < $this->retryConfig->maxRetries;
    }

    /**
     * @param array<string,string> $headers
     */
    protected function retryDelayInMicroseconds(
        int $retryNumber,
        array $headers = [],
        string $reason = 'server-500'
    ): int {
        $decision = new DeliveryDecision(
            DeliveryDecision::CLASSIFICATION_RETRYABLE,
            $reason,
            null,
            RetryPolicy::parseRetryAfterMs($headers),
            DeliveryDecision::COOLDOWN_NONE
        );
        $floorMs = RetryPolicy::selectDelayFloorMs($this->retryConfig, $retryNumber, $decision);
        $delayMs = RetryPolicy::applyPositiveJitter(
            $floorMs,
            $this->retryConfig->retryJitterRatio,
            $this->sampleJitterUnit()
        );

        return $delayMs * 1000;
    }

    /**
     * @param array<string,string> $headers
     */
    protected function retryAfterDelayInMilliseconds(array $headers): int
    {
        return RetryPolicy::parseRetryAfterMs($headers) ?? 0;
    }

    protected function retryMaxTimeSeconds(): int
    {
        return max(1, (int)ceil($this->retryConfig->maxElapsedRetryTime / 1000));
    }

    protected function monotonicTimeMs(): int
    {
        /** @var array{0:int,1:int} $now */
        $now = hrtime(false);
        if (self::$monotonicOrigin === null) {
            self::$monotonicOrigin = $now;

            return 0;
        }

        return self::elapsedMsFromHrtime(self::$monotonicOrigin, $now);
    }

    /**
     * Calculate elapsed milliseconds from two hrtime(false) [seconds, nanoseconds] tuples.
     *
     * @param array{0:int,1:int} $origin
     * @param array{0:int,1:int} $current
     */
    protected static function elapsedMsFromHrtime(array $origin, array $current): int
    {
        $deltaSec = $current[0] - $origin[0];
        $deltaNano = $current[1] - $origin[1];
        if ($deltaNano < 0) {
            $deltaSec--;
            $deltaNano += 1_000_000_000;
        }

        return ($deltaSec * 1000) + intdiv($deltaNano, 1_000_000);
    }

    protected function sleepMicroseconds(int $microseconds): void
    {
        if ($microseconds > 0) {
            usleep($microseconds);
        }
    }

    protected function sampleJitterUnit(): float
    {
        return random_int(0, 1000000) / 1000000;
    }

    protected function scopeKey(): string
    {
        $rawUrl = rtrim($this->protocol . $this->host, '/');
        $parts = parse_url($rawUrl);
        if (!is_array($parts) || !isset($parts['host'])) {
            return $rawUrl . "\n" . $this->secret;
        }

        $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) . '://' : '';
        $userInfo = '';
        if (isset($parts['user'])) {
            $userInfo = $parts['user'];
            if (isset($parts['pass'])) {
                $userInfo .= ':' . $parts['pass'];
            }
            $userInfo .= '@';
        }
        $host = strtolower($parts['host']);
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $path = $parts['path'] ?? '';
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';
        $fragment = isset($parts['fragment']) ? '#' . $parts['fragment'] : '';

        return $scheme . $userInfo . $host . $port . $path . $query . $fragment . "\n" . $this->secret;
    }

    private function deliverBatchState(DeferredBatch $state, bool $resumingDeferred = false): bool
    {
        $messages = $state->messages;
        $wirePayload = $this->compress_request ? gzencode($state->jsonPayload) : $state->jsonPayload;
        if ($wirePayload === false) {
            $this->handleError(400, 'Failed to compress batch payload');
            $this->lastDeliveryOutcome = new DeliveryOutcome(
                DeliveryOutcomeKind::Terminal,
                'bad-request',
                null,
                $state->attempt,
                0
            );

            return false;
        }

        $forceFreshConnection = $state->attempt > 0;

        while (true) {
            if (!$this->deferIfCoolingDown($state, $resumingDeferred)) {
                return false;
            }

            $attemptStartMs = $this->monotonicTimeMs();
            if ($state->attempt === 0) {
                $state->firstAttemptAtMs = $attemptStartMs;
                $state->deadlineMs = $attemptStartMs + $this->retryConfig->maxElapsedRetryTime;
            }
            $deadlineMs = $state->deadlineMs
                ?? ($state->firstAttemptAtMs + $this->retryConfig->maxElapsedRetryTime);

            if ($attemptStartMs >= $deadlineMs) {
                return $this->finishExhaustedFromState($state, $attemptStartMs);
            }

            $retryHeaders = RetryPolicy::buildRetryHeaders(
                $state->attempt,
                $attemptStartMs - $state->lastAttemptAtMs,
                $attemptStartMs - $state->firstAttemptAtMs,
                $state->lastReason ?? 'client-network'
            );

            $state->attempt++;
            $state->lastAttemptAtMs = $attemptStartMs;
            $remainingBudgetMs = max(1, $deadlineMs - $attemptStartMs);

            $result = $this->sendHttpRequest(
                $messages,
                $wirePayload,
                $retryHeaders,
                $remainingBudgetMs,
                $forceFreshConnection
            );
            $afterAttemptMs = $this->monotonicTimeMs();

            if (!$result->headersComplete && $afterAttemptMs >= $deadlineMs) {
                return $this->finishExhausted(
                    'client-timeout',
                    null,
                    $result->errorCode,
                    $result->errorMessage,
                    $state->attempt,
                    $afterAttemptMs - $state->firstAttemptAtMs,
                    null,
                    !$result->errorReported
                );
            }

            $decision = $result->headersComplete
                ? RetryPolicy::classifyResponse($result->statusCode, $result->headers, count($messages), true)
                : RetryPolicy::classifyTransportFailure($result->isTimeout);

            if ($decision->isSuccess()) {
                $this->recordDeliveredMessages($messages);
                $this->lastDeliveryOutcome = new DeliveryOutcome(
                    DeliveryOutcomeKind::Success,
                    null,
                    $result->statusCode,
                    $state->attempt,
                    max(0, $afterAttemptMs - $state->firstAttemptAtMs)
                );

                return true;
            }

            if ($decision->isTerminal()) {
                if ($decision->statusCode === 413 && count($messages) > 1) {
                    return $this->splitAndDeliverBatch($messages);
                }

                $this->lastDeliveryOutcome = new DeliveryOutcome(
                    DeliveryOutcomeKind::Terminal,
                    $decision->reason,
                    $decision->statusCode,
                    $state->attempt,
                    max(0, $afterAttemptMs - $state->firstAttemptAtMs),
                    statusText: $result->statusReason !== '' ? $result->statusReason : null,
                    serverMessage: $result->serverMessage()
                );

                if ($result->headersComplete) {
                    $this->reportDeliveryError($result->statusCode, $result->errorMessage);
                }

                return false;
            }

            $floorMs = RetryPolicy::selectDelayFloorMs($this->retryConfig, $state->attempt, $decision);
            $selectedDelayMs = RetryPolicy::applyPositiveJitter(
                $floorMs,
                $this->retryConfig->retryJitterRatio,
                $this->sampleJitterUnit()
            );

            $state->lastReason = $decision->reason;
            $state->lastStatusCode = $decision->statusCode;
            $state->lastStatusText = $result->statusReason !== '' ? $result->statusReason : null;
            $state->lastServerMessage = $result->serverMessage();
            $state->lastErrorCode = $result->errorCode;
            $state->lastErrorMessage = $result->errorMessage;
            $state->lastErrorReported = !$result->headersComplete && $result->errorReported;
            $state->lastRetryAfterMs = $decision->retryAfterMs;

            if ($decision->cooldownScope === DeliveryDecision::COOLDOWN_SOURCE_WRITE_KEY) {
                $scopeKey = $this->scopeKey();
                self::$cooldownRegistry[$scopeKey] = max(
                    self::$cooldownRegistry[$scopeKey] ?? 0,
                    $afterAttemptMs + $selectedDelayMs
                );
            }

            $shouldReportAttemptError = $result->headersComplete
                ? ($decision->statusCode !== null)
                : !$result->errorReported;

            if ($state->attempt >= $this->retryConfig->maxTotalAttempts()) {
                return $this->finishExhaustedFromState($state, $afterAttemptMs);
            }

            if ($selectedDelayMs > $this->retryConfig->maxBlockingRetryDelay) {
                return $this->handleBlockingDelayExceeded(
                    $state,
                    $decision,
                    $selectedDelayMs,
                    $afterAttemptMs,
                    $shouldReportAttemptError,
                    $resumingDeferred
                );
            }

            if ($afterAttemptMs + $selectedDelayMs >= $deadlineMs) {
                return $this->finishExhaustedFromState($state, $afterAttemptMs);
            }

            $this->sleepMicroseconds($selectedDelayMs * 1000);
            $forceFreshConnection = true;
        }
    }

    private function deferIfCoolingDown(DeferredBatch $state, bool $resumingDeferred = false): bool
    {
        $nowMs = $this->monotonicTimeMs();
        $scopeKey = $this->scopeKey();
        $cooldownUntil = self::$cooldownRegistry[$scopeKey] ?? 0;

        if ($cooldownUntil <= $nowMs) {
            return true;
        }

        if ($state->deadlineMs !== null && $nowMs >= $state->deadlineMs) {
            return $this->finishExhaustedFromState($state, $nowMs);
        }

        $remainingCooldownMs = $cooldownUntil - $nowMs;
        if ($remainingCooldownMs <= $this->retryConfig->maxBlockingRetryDelay) {
            if ($state->deadlineMs !== null && $cooldownUntil >= $state->deadlineMs) {
                return $this->finishExhaustedFromState($state, $nowMs);
            }

            $this->sleepMicroseconds($remainingCooldownMs * 1000);
            if ((self::$cooldownRegistry[$scopeKey] ?? 0) <= $this->monotonicTimeMs()) {
                unset(self::$cooldownRegistry[$scopeKey]);
            }

            return true;
        }

        $state->nextRetryAtMs = max($state->nextRetryAtMs, $cooldownUntil);
        $this->lastDeliveryOutcome = new DeliveryOutcome(
            DeliveryOutcomeKind::RateLimited,
            'server-429',
            null,
            $state->attempt,
            $state->attempt > 0 ? max(0, $nowMs - $state->firstAttemptAtMs) : 0,
            null,
            $remainingCooldownMs
        );

        if ($this->allowDeferral && !$this->isShuttingDown) {
            $this->enqueueDeferredBatch($state, $resumingDeferred);
        } else {
            $this->handleError(429, 'Rate limit cooldown active');
        }

        return false;
    }

    private function handleBlockingDelayExceeded(
        DeferredBatch $state,
        DeliveryDecision $decision,
        int $selectedDelayMs,
        int $afterAttemptMs,
        bool $shouldReportError,
        bool $resumingDeferred = false
    ): bool {
        $kind = $decision->reason === 'server-429'
            ? DeliveryOutcomeKind::RateLimited
            : DeliveryOutcomeKind::RetryableLater;
        $state->nextRetryAtMs = $afterAttemptMs + $selectedDelayMs;
        $this->lastDeliveryOutcome = new DeliveryOutcome(
            $kind,
            $decision->reason,
            $decision->statusCode,
            $state->attempt,
            max(0, $afterAttemptMs - $state->firstAttemptAtMs),
            $decision->retryAfterMs,
            $selectedDelayMs,
            $state->lastStatusText,
            $state->lastServerMessage
        );

        if ($this->allowDeferral && !$this->isShuttingDown) {
            $this->enqueueDeferredBatch($state, $resumingDeferred);
        } elseif ($shouldReportError) {
            $this->handleError(
                $decision->statusCode ?? $state->lastErrorCode,
                $state->lastErrorMessage
            );
        }

        return false;
    }

    private function enqueueDeferredBatch(DeferredBatch $state, bool $prepend): void
    {
        if ($prepend) {
            array_unshift($this->deferredBatches, $state);
        } else {
            $this->deferredBatches[] = $state;
        }
    }

    private function finishExhaustedFromState(DeferredBatch $state, int $nowMs): bool
    {
        $shouldReportError = $state->lastStatusCode !== null
            ? true
            : ($state->attempt > 0 && !$state->lastErrorReported);

        return $this->finishExhausted(
            $state->lastReason ?? 'client-timeout',
            $state->lastStatusCode,
            $state->lastErrorCode,
            $state->lastErrorMessage,
            $state->attempt,
            $nowMs - $state->firstAttemptAtMs,
            $state->lastRetryAfterMs,
            $shouldReportError,
            $state->lastStatusText,
            $state->lastServerMessage
        );
    }

    private function finishExhausted(
        string $reason,
        ?int $statusCode,
        int $errorCode,
        string $errorMessage,
        int $attempts,
        int $elapsedMs,
        ?int $retryAfterMs,
        bool $shouldReportError,
        ?string $statusText = null,
        ?string $serverMessage = null
    ): bool {
        $this->lastDeliveryOutcome = new DeliveryOutcome(
            DeliveryOutcomeKind::RetryExhausted,
            $reason,
            $statusCode,
            $attempts,
            max(0, $elapsedMs),
            $retryAfterMs,
            statusText: $statusText,
            serverMessage: $serverMessage
        );
        if ($shouldReportError) {
            $this->reportDeliveryError($statusCode ?? $errorCode, $errorMessage);
        }

        return false;
    }

    private function reportDeliveryError(int $code, string $message): void
    {
        // A handler can send another event and inspect that nested outcome.
        $outerOutcome = $this->lastDeliveryOutcome;
        try {
            $this->handleError($code, $message);
        } finally {
            $this->lastDeliveryOutcome = $outerOutcome;
        }
    }

    /**
     * @param array<int,mixed> $messages
     */
    private function splitAndDeliverBatch(array $messages): bool
    {
        $mid = intdiv(count($messages), 2);
        $leftMessages = array_slice($messages, 0, $mid);
        $rightMessages = array_slice($messages, $mid);

        $leftOk = $this->deliverBatch($leftMessages);
        $leftOutcome = $this->lastDeliveryOutcome;
        $rightOk = $this->deliverBatch($rightMessages);

        if (!$leftOk && $rightOk) {
            $this->lastDeliveryOutcome = $leftOutcome;
        }

        return $leftOk && $rightOk;
    }

    /**
     * Expire any already-attempted deferred batches whose deadline has passed or cannot fit the active wait.
     */
    private function expireAttemptedDeferredBatches(): bool
    {
        if ($this->deferredBatches === []) {
            return true;
        }

        $nowMs = $this->monotonicTimeMs();
        $cooldownUntil = self::$cooldownRegistry[$this->scopeKey()] ?? 0;
        $remainingBatches = [];
        $allValid = true;

        foreach ($this->deferredBatches as $batch) {
            if ($batch->attempt > 0 && $batch->deadlineMs !== null) {
                $effectiveRetryAtMs = max($batch->nextRetryAtMs, $cooldownUntil);
                $remainingWaitMs = max(0, $effectiveRetryAtMs - $nowMs);
                $cannotFitBlockingWait = $remainingWaitMs <= $this->retryConfig->maxBlockingRetryDelay
                    && $effectiveRetryAtMs >= $batch->deadlineMs;

                if ($nowMs >= $batch->deadlineMs || $cannotFitBlockingWait) {
                    $this->finishExhaustedFromState($batch, $nowMs);
                    $allValid = false;
                    continue;
                }
            }

            $remainingBatches[] = $batch;
        }

        $this->deferredBatches = $remainingBatches;

        return $allValid;
    }

    private function waitOrDeferScopeCooldown(): bool
    {
        $nowMs = $this->monotonicTimeMs();
        $scopeKey = $this->scopeKey();
        $cooldownUntil = self::$cooldownRegistry[$scopeKey] ?? 0;

        if ($cooldownUntil <= $nowMs) {
            unset(self::$cooldownRegistry[$scopeKey]);

            return true;
        }

        $remainingCooldownMs = $cooldownUntil - $nowMs;
        if ($remainingCooldownMs > $this->retryConfig->maxBlockingRetryDelay) {
            $this->lastDeliveryOutcome = new DeliveryOutcome(
                DeliveryOutcomeKind::RateLimited,
                'server-429',
                null,
                0,
                0,
                null,
                $remainingCooldownMs
            );

            if ($this->isShuttingDown && $this->queue !== []) {
                $this->handleError(429, 'Rate limit cooldown active at shutdown');
            }

            return false;
        }

        $this->sleepMicroseconds($remainingCooldownMs * 1000);
        unset(self::$cooldownRegistry[$scopeKey]);

        return true;
    }

    private function flushDeferredBatches(): bool
    {
        while ($this->deferredBatches !== []) {
            $batch = array_shift($this->deferredBatches);
            $nowMs = $this->monotonicTimeMs();

            if ($batch->deadlineMs !== null && $nowMs >= $batch->deadlineMs) {
                return $this->finishExhaustedFromState($batch, $nowMs);
            }

            if ($batch->nextRetryAtMs > $nowMs) {
                $remainingWaitMs = $batch->nextRetryAtMs - $nowMs;
                if ($remainingWaitMs > $this->retryConfig->maxBlockingRetryDelay) {
                    if (!$this->isShuttingDown) {
                        array_unshift($this->deferredBatches, $batch);
                    }
                    $kind = $batch->lastReason === 'server-429'
                        ? DeliveryOutcomeKind::RateLimited
                        : DeliveryOutcomeKind::RetryableLater;
                    $this->lastDeliveryOutcome = new DeliveryOutcome(
                        $kind,
                        $batch->lastReason,
                        $batch->lastStatusCode,
                        $batch->attempt,
                        $batch->attempt > 0 ? max(0, $nowMs - $batch->firstAttemptAtMs) : 0,
                        $batch->lastRetryAfterMs,
                        $remainingWaitMs,
                        $batch->lastStatusText,
                        $batch->lastServerMessage
                    );

                    if ($this->isShuttingDown) {
                        $this->reportDiscardedDeferredBatchOnShutdown($batch);
                    }

                    return false;
                }

                if ($batch->deadlineMs !== null && $batch->nextRetryAtMs >= $batch->deadlineMs) {
                    return $this->finishExhaustedFromState($batch, $nowMs);
                }

                $this->sleepMicroseconds($remainingWaitMs * 1000);
            }

            if (!$this->deliverBatchState($batch, true)) {
                return false;
            }
        }

        return true;
    }

    private function discardRemainingDeferredBatchesOnShutdown(): void
    {
        foreach ($this->deferredBatches as $batch) {
            $this->reportDiscardedDeferredBatchOnShutdown($batch);
        }
        $this->deferredBatches = [];
    }

    private function reportDiscardedDeferredBatchOnShutdown(DeferredBatch $batch): void
    {
        $shouldReportShutdownError = $batch->lastStatusCode !== null
            || ($batch->attempt > 0 && !$batch->lastErrorReported);
        if ($shouldReportShutdownError) {
            $this->handleError(
                $batch->lastStatusCode ?? $batch->lastErrorCode,
                $batch->lastErrorMessage
            );
        } elseif ($batch->attempt === 0) {
            $this->handleError(429, 'Rate limit cooldown active at shutdown');
        }
    }

    private function deferredItemCount(): int
    {
        $total = 0;
        foreach ($this->deferredBatches as $batch) {
            $total += count($batch->messages);
        }

        return $total;
    }

    /**
     * @return array<int,mixed>
     */
    private function deferredMessages(): array
    {
        $messages = [];
        foreach ($this->deferredBatches as $batch) {
            foreach ($batch->messages as $message) {
                $messages[] = $message;
            }
        }

        return $messages;
    }

    /**
     * Take the next batch from the queue without exceeding max_batch_size_bytes when possible.
     *
     * @return array<int,mixed>
     */
    private function takeNextBatch(): array
    {
        $limit = min($this->flush_at, count($this->queue));
        $candidate = array_slice($this->queue, 0, $limit);

        if (strlen(serialize($candidate)) < $this->max_batch_size_bytes) {
            return array_splice($this->queue, 0, $limit);
        }

        $batch = [];
        for ($index = 0; $index < $limit; $index++) {
            $nextBatch = $batch;
            $nextBatch[] = $this->queue[$index];

            if ($batch !== [] && strlen(serialize($nextBatch)) >= $this->max_batch_size_bytes) {
                break;
            }

            $batch = $nextBatch;
        }

        return array_splice($this->queue, 0, count($batch));
    }

    /**
     * @param mixed $value
     */
    private function parsePositiveIntOption($value): ?int
    {
        if (is_bool($value)) {
            return null;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        if ($parsed === false || $parsed < 1) {
            return null;
        }

        return $parsed;
    }

    private function recordQueueFull(string $message): void
    {
        $this->lastDeliveryOutcome = new DeliveryOutcome(
            DeliveryOutcomeKind::QueueFull,
            'queue-full',
            null,
            0,
            0
        );

        if (!$this->debug()) {
            error_log('[Analytics][' . $this->type . '] ' . $message);
        }

        $this->handleError(0, $message);
    }
}
