<?php

declare(strict_types=1);

namespace Rudder\Test;

use Closure;
use Rudder\Consumer\QueueConsumer;
use Rudder\Retry\TransportResult;

class RetryTestConsumer extends QueueConsumer
{
    private int $virtualTimeMs = 0;
    private float $fixedJitterUnit = 0.0;

    /**
     * @var array<int,TransportResult|Closure(array<int,mixed>,string,array<string,string>,int,bool,int):TransportResult>
     */
    private array $scriptedResponses = [];

    /**
     * @var array<int,array{messages:array<int,mixed>,wirePayload:string,retryHeaders:array<string,string>,timeoutMs:int,forceFresh:bool,sentAtMs:int}>
     */
    public array $recordedRequests = [];

    /**
     * @var array<int,int>
     */
    public array $recordedSleepsUs = [];

    /**
     * @param array<string,mixed> $options
     */
    public function __construct(string $secret, array $options = [])
    {
        if (!array_key_exists('compress_request', $options)) {
            $options['compress_request'] = false;
        }
        if (!array_key_exists('data_plane_url', $options) && !array_key_exists('host', $options)) {
            $options['data_plane_url'] = 'https://dataplane.test';
        }

        parent::__construct($secret, $options);
        $this->flush_interval_in_mills = 0;
    }

    public function setVirtualTimeMs(int $timeMs): void
    {
        $this->virtualTimeMs = $timeMs;
    }

    public function advanceVirtualTimeMs(int $deltaMs): void
    {
        $this->virtualTimeMs += $deltaMs;
    }

    public function setFixedJitterUnit(float $jitterUnit): void
    {
        $this->fixedJitterUnit = $jitterUnit;
    }

    /**
     * @param TransportResult|Closure(array<int,mixed>,string,array<string,string>,int,bool,int):TransportResult $step
     */
    public function enqueueTransportStep(TransportResult|Closure $step): void
    {
        $this->scriptedResponses[] = $step;
    }

    public function flushBatch(array $batch): bool
    {
        if ($this->scriptedResponses !== [] || $this->recordedRequests !== []) {
            return $this->deliverBatch($batch);
        }

        return true;
    }

    public function deliver(array $batch): bool
    {
        return $this->deliverBatch($batch);
    }

    public function retryableStatusCode(int $statusCode): bool
    {
        return $this->isRetryableStatusCode($statusCode);
    }

    /**
     * @param array<string,string> $headers
     */
    public function retryDelay(int $retryNumber, array $headers = [], string $reason = 'server-500'): int
    {
        return $this->retryDelayInMicroseconds($retryNumber, $headers, $reason);
    }

    public function canRetryStatus(int $statusCode, int $retries): bool
    {
        return $this->canRetryStatusCode($statusCode, $retries);
    }

    protected function monotonicTimeMs(): int
    {
        return $this->virtualTimeMs;
    }

    protected function sleepMicroseconds(int $microseconds): void
    {
        $this->recordedSleepsUs[] = $microseconds;
        if ($microseconds > 0) {
            $this->virtualTimeMs += (int)round($microseconds / 1000);
        }
    }

    protected function sampleJitterUnit(): float
    {
        return $this->fixedJitterUnit;
    }

    protected function sendHttpRequest(
        array $messages,
        string $wirePayload,
        array $retryHeaders,
        int $timeoutMs,
        bool $forceFreshConnection = false
    ): TransportResult {
        $this->recordedRequests[] = [
            'messages' => $messages,
            'wirePayload' => $wirePayload,
            'retryHeaders' => $retryHeaders,
            'timeoutMs' => $timeoutMs,
            'forceFresh' => $forceFreshConnection,
            'sentAtMs' => $this->virtualTimeMs,
        ];

        $step = array_shift($this->scriptedResponses);
        if ($step instanceof Closure) {
            return $step(
                $messages,
                $wirePayload,
                $retryHeaders,
                $timeoutMs,
                $forceFreshConnection,
                $this->virtualTimeMs
            );
        }

        if ($step instanceof TransportResult) {
            return $step;
        }

        return TransportResult::httpResponse(200, [], 'OK', 'OK');
    }
}
