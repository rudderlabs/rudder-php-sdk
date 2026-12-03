<?php

declare(strict_types=1);

namespace Rudder\Consumer;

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
    protected int $maxRetries = 3;
    protected int $retryBaseDelay = 100; // Set initial waiting time to 100ms
    protected int $maximum_backoff_duration = 30000; // Set maximum waiting limit to 30s
    protected float $retryJitterRatio = 0.2;
    protected bool $respectRetryAfter = true;
    protected string $host = 'hosted.rudderlabs.com';
    protected bool $compress_request = true;
    protected int $flush_interval_in_mills = 10000; //frequency in milliseconds to send data, default 10
    protected int $curl_timeout = 0; // by default this is infinite
    protected int $curl_connecttimeout = 300;

    /**
     * Store our secret and options as part of this consumer
     * @param string $secret
     * @param array $options
     */
    public function __construct(string $secret, array $options = [])
    {
        parent::__construct($secret, $options);

        if (isset($options['max_queue_size'])) {
            $this->max_queue_size = $options['max_queue_size'];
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

        if (isset($options['host'])) {
            $this->host = preg_replace('(^https?://)', '', $options['host']);
        }

        if (isset($options['data_plane_url'])) {
            $this->host = preg_replace('(^https?://)', '', $options['data_plane_url']);
        }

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

        if (isset($options['max_retries'])) {
            $this->maxRetries = max(0, (int)$options['max_retries']);
        }

        if (isset($options['retry_base_delay'])) {
            $this->retryBaseDelay = max(0, (int)$options['retry_base_delay']);
        }

        if (isset($options['maximum_backoff_duration'])) {
            $this->maximum_backoff_duration = max(0, (int)$options['maximum_backoff_duration']);
        }

        if (isset($options['max_retry_delay'])) {
            $this->maximum_backoff_duration = max(0, (int)$options['max_retry_delay']);
        }

        if (isset($options['retry_jitter_ratio'])) {
            $this->retryJitterRatio = max(0, min(1, (float)$options['retry_jitter_ratio']));
        }

        if (isset($options['respect_retry_after'])) {
            $this->respectRetryAfter = (bool)$options['respect_retry_after'];
        }

        if (isset($options['ssl']) && $options['ssl'] == false) {
            $this->protocol = 'http://';
        }

        $this->queue = [];
    }

    public function __destruct()
    {
        // Flush our queue on destruction
        $this->flush();
    }

    /**
     * Flushes our queue of messages by batching them to the server
     */
    public function flush(): bool
    {
        $count = count($this->queue);
        $success = true;

        while ($count > 0 && $success) {
            $batch = $this->takeNextBatch();

            if (strlen(serialize($batch)) >= $this->max_batch_size_bytes) {
                $msg = 'Batch size is larger than 512KB';
                error_log('[Analytics][' . $this->type . '] ' . $msg);

                return false;
            }

            $success = $this->flushBatch($batch);

            $count = count($this->queue);

            if ($count > 0) {
                usleep($this->flush_interval_in_mills * 1000);
            }
        }

        return $success;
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
        $count = count($this->queue);

        if ($count > $this->max_queue_size) {
            return false;
        }

        $encodedItem = json_encode($item);
        if ($encodedItem === false) {
            $msg = 'Failed to encode item payload';
            error_log('[Analytics][' . $this->type . '] ' . $msg);

            return false;
        }

        if (strlen($encodedItem) >= $this->max_item_size_bytes) {
            $msg = sprintf('Item size is larger than %d bytes', $this->max_item_size_bytes);
            error_log('[Analytics][' . $this->type . '] ' . $msg);

            return false;
        }

        if (strlen(serialize([$item])) >= $this->max_batch_size_bytes) {
            $msg = sprintf('Item size exceeds max batch size of %d bytes', $this->max_batch_size_bytes);
            error_log('[Analytics][' . $this->type . '] ' . $msg);

            return false;
        }

        $prospectiveQueue = $this->queue;
        $prospectiveQueue[] = $item;
        if (strlen(serialize($prospectiveQueue)) >= $this->max_queue_size_bytes) {
            $msg = sprintf('Queue size is larger than %d bytes', $this->max_queue_size_bytes);
            error_log('[Analytics][' . $this->type . '] ' . $msg);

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
        return $statusCode === 0 || $statusCode === 429 || ($statusCode >= 500 && $statusCode <= 599);
    }

    protected function canRetryStatusCode(int $statusCode, int $retries): bool
    {
        return $this->isRetryableStatusCode($statusCode) && $retries < $this->maxRetries;
    }

    /**
     * @param array<string,string> $headers
     */
    protected function retryDelayInMicroseconds(int $retryNumber, array $headers = []): int
    {
        $attemptIndex = max(0, $retryNumber - 1);
        $backoffDelay = min(
            $this->retryBaseDelay * (2 ** $attemptIndex),
            $this->maximum_backoff_duration
        );
        $retryAfterDelay = $this->respectRetryAfter ? $this->retryAfterDelayInMilliseconds($headers) : 0;
        $delay = max($backoffDelay, $retryAfterDelay);

        if ($delay > 0 && $this->retryJitterRatio > 0) {
            $delay += $delay * (random_int(0, 1000000) / 1000000) * $this->retryJitterRatio;
        }

        return (int)round($delay * 1000);
    }

    /**
     * @param array<string,string> $headers
     */
    protected function retryAfterDelayInMilliseconds(array $headers): int
    {
        $normalizedHeaders = array_change_key_case($headers, CASE_LOWER);
        $delay = 0;

        if (isset($normalizedHeaders['retry-after'])) {
            $value = trim($normalizedHeaders['retry-after']);
            if (preg_match('/^\d+$/', $value) === 1) {
                $delay = (int)$value * 1000;
            } else {
                $retryAt = strtotime($value);
                if ($retryAt !== false) {
                    $delay = max(0, $retryAt - time()) * 1000;
                }
            }
        }

        return $delay;
    }

    protected function retryMaxTimeSeconds(): int
    {
        return max(1, (int)ceil(($this->maximum_backoff_duration * max(1, $this->maxRetries)) / 1000));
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
}
