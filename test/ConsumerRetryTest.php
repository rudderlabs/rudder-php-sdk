<?php

declare(strict_types=1);

namespace Rudder\Test;

use PHPUnit\Framework\TestCase;
use Rudder\Consumer\QueueConsumer;
use Rudder\DeliveryOutcomeKind;
use Rudder\Retry\DeliveryDecision;
use Rudder\Retry\RetryConfig;
use Rudder\Retry\RetryPolicy;
use Rudder\Retry\TransportResult;

class ConsumerRetryTest extends TestCase
{
    protected function setUp(): void
    {
        QueueConsumer::resetCooldowns();
    }

    protected function tearDown(): void
    {
        QueueConsumer::resetCooldowns();
    }

    public function testRetryableStatusCodes(): void
    {
        $consumer = new RetryTestConsumer('secret');

        self::assertTrue($consumer->retryableStatusCode(0));
        self::assertTrue($consumer->retryableStatusCode(408));
        self::assertTrue($consumer->retryableStatusCode(418));
        self::assertTrue($consumer->retryableStatusCode(421));
        self::assertTrue($consumer->retryableStatusCode(425));
        self::assertTrue($consumer->retryableStatusCode(429));
        self::assertTrue($consumer->retryableStatusCode(500));
        self::assertTrue($consumer->retryableStatusCode(502));
        self::assertTrue($consumer->retryableStatusCode(503));
        self::assertTrue($consumer->retryableStatusCode(504));
        self::assertTrue($consumer->retryableStatusCode(599));

        self::assertFalse($consumer->retryableStatusCode(200));
        self::assertFalse($consumer->retryableStatusCode(301));
        self::assertFalse($consumer->retryableStatusCode(400));
        self::assertFalse($consumer->retryableStatusCode(401));
        self::assertFalse($consumer->retryableStatusCode(403));
        self::assertFalse($consumer->retryableStatusCode(404));
        self::assertFalse($consumer->retryableStatusCode(413));
        self::assertFalse($consumer->retryableStatusCode(415));
        self::assertFalse($consumer->retryableStatusCode(422));
    }

    public function testRetryAfterIsFloorOnBackoff(): void
    {
        $consumer = new RetryTestConsumer('secret', [
            'retry_base_delay' => 100,
            'retry_jitter_ratio' => 0,
        ]);

        self::assertSame(
            2_000_000,
            $consumer->retryDelay(1, ['Retry-After' => '2'], 'server-429')
        );
    }

    public function testFirstRetryUsesBaseDelay(): void
    {
        $consumer = new RetryTestConsumer('secret', [
            'retry_base_delay' => 100,
            'retry_jitter_ratio' => 0,
        ]);

        self::assertSame(100_000, $consumer->retryDelay(1));
        self::assertSame(200_000, $consumer->retryDelay(2));
        self::assertSame(400_000, $consumer->retryDelay(3));
    }

    public function testDefaultMaximumRetryDelayMatchesOtherSdks(): void
    {
        $consumer = new RetryTestConsumer('secret', [
            'retry_jitter_ratio' => 0,
        ]);

        self::assertSame(30_000_000, $consumer->retryDelay(20));
    }

    public function testRetryAfterDoesNotShortenBackoff(): void
    {
        $consumer = new RetryTestConsumer('secret', [
            'retry_base_delay' => 1000,
            'retry_jitter_ratio' => 0,
        ]);

        self::assertSame(
            1_000_000,
            $consumer->retryDelay(1, ['Retry-After' => '1'])
        );
    }

    public function testRetryBudget(): void
    {
        $consumer = new RetryTestConsumer('secret', [
            'max_retries' => 1,
        ]);

        self::assertTrue($consumer->canRetryStatus(429, 0));
        self::assertFalse($consumer->canRetryStatus(429, 1));
    }

    public function testTerminalStatusCodesAreNotRetryable(): void
    {
        $consumer = new RetryTestConsumer('secret');

        self::assertFalse($consumer->canRetryStatus(400, 0));
        self::assertFalse($consumer->canRetryStatus(401, 0));
        self::assertFalse($consumer->canRetryStatus(403, 0));
        self::assertFalse($consumer->canRetryStatus(404, 0));
        self::assertFalse($consumer->canRetryStatus(413, 0));
        self::assertFalse($consumer->canRetryStatus(415, 0));
        self::assertFalse($consumer->canRetryStatus(422, 0));
    }

    public function testRetryAfterHttpDateFallsBackToNormalBackoff(): void
    {
        $consumer = new RetryTestConsumer('secret', [
            'retry_base_delay' => 100,
            'retry_jitter_ratio' => 0,
        ]);
        $retryAt = gmdate('D, d M Y H:i:s \G\M\T', time() + 60);

        self::assertSame(
            100_000,
            $consumer->retryDelay(1, ['Retry-After' => $retryAt])
        );
    }

    public function testRemovedRespectRetryAfterOptionCannotDisableRetryAfter(): void
    {
        [$consumer, $log] = $this->captureErrorLog(
            static fn (): RetryTestConsumer => new RetryTestConsumer('secret', [
                'retry_base_delay' => 100,
                'retry_jitter_ratio' => 0,
                'respect_retry_after' => false,
                'maximum_backoff_duration' => 50,
            ])
        );

        self::assertSame(2_000_000, $consumer->retryDelay(1, ['Retry-After' => '2'], 'server-429'));
        self::assertSame(100_000, $consumer->retryDelay(1));
        self::assertStringContainsString('respect_retry_after was removed in v3', $log);
        self::assertStringContainsString('maximum_backoff_duration was removed in v3', $log);
    }

    public function testPositiveJitterOnlyAddsAboveFloor(): void
    {
        $consumer = new RetryTestConsumer('secret', [
            'retry_base_delay' => 100,
            'retry_jitter_ratio' => 0.25,
        ]);
        $consumer->setFixedJitterUnit(1.0);

        self::assertSame(2_500_000, $consumer->retryDelay(1, ['Retry-After' => '2'], 'server-429'));

        $consumer->setFixedJitterUnit(0.0);
        self::assertSame(2_000_000, $consumer->retryDelay(1, ['Retry-After' => '2'], 'server-429'));
    }

    public function testRetryConfigClampsOutOfRangeValues(): void
    {
        $low = RetryConfig::fromOptions([
            'max_retries' => -5,
            'max_elapsed_retry_time' => 10,
            'retry_base_delay' => 0,
            'max_retry_delay' => 5,
            'retry_jitter_ratio' => -0.5,
            'max_blocking_retry_delay' => 10,
            'rate_limit_fallback_delay' => -1,
        ]);

        self::assertSame(0, $low->maxRetries);
        self::assertSame(100, $low->maxElapsedRetryTime);
        self::assertSame(10, $low->retryBaseDelay);
        self::assertSame(10, $low->maxRetryDelay);
        self::assertSame(0.0, $low->retryJitterRatio);
        self::assertSame(100, $low->maxBlockingRetryDelay);
        self::assertSame(0, $low->rateLimitFallbackDelay);

        $high = RetryConfig::fromOptions([
            'max_retries' => 999,
            'max_elapsed_retry_time' => 999999,
            'retry_base_delay' => 999999,
            'max_retry_delay' => 999999,
            'retry_jitter_ratio' => 2.5,
            'max_blocking_retry_delay' => 999999,
            'rate_limit_fallback_delay' => 999999,
        ]);

        self::assertSame(10, $high->maxRetries);
        self::assertSame(300000, $high->maxElapsedRetryTime);
        self::assertSame(30000, $high->retryBaseDelay);
        self::assertSame(300000, $high->maxRetryDelay);
        self::assertSame(1.0, $high->retryJitterRatio);
        self::assertSame(300000, $high->maxBlockingRetryDelay);
        self::assertSame(300000, $high->rateLimitFallbackDelay);

        $nonFinite = RetryConfig::fromOptions([
            'max_retries' => true,
            'max_elapsed_retry_time' => INF,
            'retry_base_delay' => 'invalid',
            'max_retry_delay' => NAN,
            'retry_jitter_ratio' => NAN,
        ]);

        self::assertSame(RetryConfig::DEFAULT_MAX_RETRIES, $nonFinite->maxRetries);
        self::assertSame(RetryConfig::DEFAULT_MAX_ELAPSED_RETRY_TIME_MS, $nonFinite->maxElapsedRetryTime);
        self::assertSame(RetryConfig::DEFAULT_BASE_DELAY_MS, $nonFinite->retryBaseDelay);
        self::assertSame(RetryConfig::DEFAULT_MAX_RETRY_DELAY_MS, $nonFinite->maxRetryDelay);
        self::assertSame(0.0, $nonFinite->retryJitterRatio);
    }

    public function testRetryAfterParserAndRetryHeaders(): void
    {
        self::assertSame(0, RetryPolicy::parseRetryAfterMs(['Retry-After' => '0']));
        self::assertSame(120000, RetryPolicy::parseRetryAfterMs(['retry-after' => ' 120 ']));
        self::assertNull(RetryPolicy::parseRetryAfterMs([]));
        self::assertNull(RetryPolicy::parseRetryAfterMs(['Retry-After' => '-5']));
        self::assertNull(RetryPolicy::parseRetryAfterMs(['Retry-After' => '1.5']));
        self::assertNull(RetryPolicy::parseRetryAfterMs(['Retry-After' => 'later']));
        self::assertNull(RetryPolicy::parseRetryAfterMs(['Retry-After' => 'Mon, 08 Jun 2026 10:02:00 GMT']));

        self::assertSame([], RetryPolicy::buildRetryHeaders(0, 0, 0, 'server-429'));
        self::assertSame(
            [
                'Rsa-Retry-Attempt' => '2',
                'Rsa-Since-Last-Attempt' => '500',
                'Rsa-Since-First-Attempt' => '1500',
                'Rsa-Retry-Reason' => 'server-503',
            ],
            RetryPolicy::buildRetryHeaders(2, 500, 1500, 'server-503')
        );

        $unknownTransport = RetryPolicy::classifyTransportFailure(false, false);
        self::assertSame(DeliveryDecision::CLASSIFICATION_RETRYABLE, $unknownTransport->classification);
        self::assertSame('client-unknown', $unknownTransport->reason);
    }

    public function testReentrantHandlerPreservesOuterFailure(): void
    {
        foreach ([401, 503] as $status) {
            $consumer = new RetryTestConsumer('reentrant', [
                'flush_at' => 1,
                'max_retries' => 0,
                'error_handler' => static function () use (&$consumer, $status): void {
                    self::assertSame($status, $consumer->getLastDeliveryOutcome()?->statusCode);
                    self::assertTrue($consumer->track(['userId' => 'u', 'event' => 'inner']));
                    self::assertSame(200, $consumer->getLastDeliveryOutcome()?->statusCode);
                },
            ]);
            $consumer->enqueueTransportStep(TransportResult::httpResponse($status, [], 'outer failure'));
            $consumer->enqueueTransportStep(TransportResult::httpResponse(200, [], 'ok'));
            self::assertFalse($consumer->track(['userId' => 'u', 'event' => 'outer']));
            self::assertSame($status, $consumer->getLastDeliveryOutcome()?->statusCode);
        }
    }

    public function testTransportFailureAfter503HasOnlyTheFinalAttemptDetails(): void
    {
        $consumer = new RetryTestConsumer('retry-then-timeout', ['flush_at' => 1, 'max_retries' => 1]);
        $consumer->enqueueTransportStep(
            TransportResult::httpResponse(503, ['Retry-After' => '0'], 'maintenance', 'Service Unavailable')
        );
        $consumer->enqueueTransportStep(TransportResult::transportFailure(110, 'timed out', true));

        self::assertFalse($consumer->track(['userId' => 'u', 'event' => 'retry then timeout']));
        $outcome = $consumer->getLastDeliveryOutcome();
        self::assertSame(DeliveryOutcomeKind::RetryExhausted, $outcome?->kind);
        self::assertSame('client-timeout', $outcome->reason);
        self::assertSame(2, $outcome->attempts);
        self::assertNull($outcome->statusCode);
        self::assertNull($outcome->statusText);
        self::assertNull($outcome->serverMessage);
        self::assertNull($outcome->retryAfterMs);
    }

    public function testRetryableLaterAndShortCooldownWaitPaths(): void
    {
        $consumer = new RetryTestConsumer('retryable-later-key', [
            'data_plane_url' => 'http://retryable-later.local',
            'ssl' => false,
            'flush_at' => 1,
            'max_blocking_retry_delay' => 1000,
            'max_elapsed_retry_time' => 30000,
            'retry_jitter_ratio' => 0,
        ]);
        $consumer->enqueueTransportStep(
            TransportResult::httpResponse(503, ['Retry-After' => '10'], 'Unavailable', 'Service Unavailable')
        );
        $consumer->enqueueTransportStep(TransportResult::httpResponse(200, [], 'OK', 'OK'));

        self::assertFalse($consumer->track([
            'userId' => 'user-1',
            'event' => 'Deferred 503',
            'messageId' => 'msg-503-later',
        ]));
        self::assertSame(DeliveryOutcomeKind::RetryableLater, $consumer->getLastDeliveryOutcome()?->kind);
        self::assertSame('server-503', $consumer->getLastDeliveryOutcome()?->reason);
        self::assertSame(10000, $consumer->getLastDeliveryOutcome()?->nextDelayMs);
        self::assertSame('Service Unavailable', $consumer->getLastDeliveryOutcome()?->statusText);
        self::assertSame('Unavailable', $consumer->getLastDeliveryOutcome()?->serverMessage);
        self::assertSame(1, $consumer->getLastDeliveryOutcome()?->attempts);

        // Advance to within max_blocking_retry_delay so flushDeferredBatches waits the remaining 500ms and succeeds.
        $consumer->advanceVirtualTimeMs(9500);
        self::assertTrue($consumer->flush());
        self::assertSame(DeliveryOutcomeKind::Success, $consumer->getLastDeliveryOutcome()?->kind);
        self::assertSame([500000], $consumer->recordedSleepsUs);
        self::assertCount(2, $consumer->recordedRequests);
        self::assertSame('1', $consumer->recordedRequests[1]['retryHeaders'][RetryPolicy::HEADER_RETRY_ATTEMPT]);
        self::assertSame(
            'server-503',
            $consumer->recordedRequests[1]['retryHeaders'][RetryPolicy::HEADER_RETRY_REASON]
        );

        QueueConsumer::resetCooldowns();

        // Trigger a 10s scope cooldown in one instance, then short-wait (<= 5s) in a peer instance.
        $consumerA = new RetryTestConsumer('cooldown-peer-key', [
            'data_plane_url' => 'http://cooldown-peer.local',
            'ssl' => false,
            'flush_at' => 1,
            'max_blocking_retry_delay' => 5000,
            'max_elapsed_retry_time' => 30000,
            'retry_jitter_ratio' => 0,
        ]);
        $consumerA->enqueueTransportStep(
            TransportResult::httpResponse(429, ['Retry-After' => '10'], 'Rate limited', 'Too Many Requests')
        );
        self::assertFalse($consumerA->track([
            'userId' => 'user-1',
            'event' => 'Peer 429',
            'messageId' => 'msg-peer-1',
        ]));
        self::assertSame(DeliveryOutcomeKind::RateLimited, $consumerA->getLastDeliveryOutcome()?->kind);

        $consumerB = new RetryTestConsumer('cooldown-peer-key', [
            'data_plane_url' => 'http://cooldown-peer.local',
            'ssl' => false,
            'flush_at' => 1,
            'max_blocking_retry_delay' => 5000,
            'max_elapsed_retry_time' => 30000,
            'retry_jitter_ratio' => 0,
        ]);
        $consumerB->setVirtualTimeMs(8500);
        $consumerB->enqueueTransportStep(TransportResult::httpResponse(200, [], 'OK', 'OK'));

        self::assertTrue($consumerB->track([
            'userId' => 'user-1',
            'event' => 'Peer Resume',
            'messageId' => 'msg-peer-2',
        ]));
        self::assertSame([1500000], $consumerB->recordedSleepsUs);
        self::assertCount(1, $consumerB->recordedRequests);
    }

    public function testMonotonicClockUses32BitSafeHrtimeTupleRelativeToProcessStart(): void
    {
        $clockProbe = new class ('clock-key', ['data_plane_url' => 'https://dataplane.test']) extends QueueConsumer {
            public function flushBatch(array $batch): bool
            {
                return true;
            }

            public function nowMs(): int
            {
                return $this->monotonicTimeMs();
            }

            /**
             * @param array{0:int,1:int} $origin
             * @param array{0:int,1:int} $current
             */
            public static function diffMs(array $origin, array $current): int
            {
                return self::elapsedMsFromHrtime($origin, $current);
            }
        };

        // >24.85 days of host uptime (2,147,000,000s * 1000 would overflow 32-bit PHP_INT_MAX
        // without subtracting the process-start origin).
        self::assertSame(
            1250,
            $clockProbe::diffMs([2_147_000_000, 900_000_000], [2_147_000_002, 150_000_000])
        );

        // Exact floor millisecond borrow across second boundary (399.6ms -> 399ms, not 400ms)
        self::assertSame(
            399,
            $clockProbe::diffMs([100, 800_500_000], [101, 200_100_000])
        );
        self::assertSame(
            0,
            $clockProbe::diffMs([500, 123_456_789], [500, 123_456_789])
        );

        $firstMs = $clockProbe->nowMs();
        usleep(5000);
        $secondMs = $clockProbe->nowMs();
        self::assertGreaterThanOrEqual(0, $firstMs);
        self::assertGreaterThanOrEqual($firstMs + 3, $secondMs);
    }

    public function testDeferredBatchRetainsFirstAttemptDeadlineAcrossFlushes(): void
    {
        $errors = [];
        $consumer = new RetryTestConsumer('deadline-retain-key', [
            'data_plane_url' => 'http://deadline-retain.local',
            'ssl' => false,
            'flush_at' => 1,
            'max_elapsed_retry_time' => 200,
            'max_blocking_retry_delay' => 100,
            'retry_jitter_ratio' => 0,
            'error_handler' => static function (int $code, string $message) use (&$errors): void {
                $errors[] = [$code, $message];
            },
        ]);
        $consumer->enqueueTransportStep(
            TransportResult::httpResponse(503, ['Retry-After' => '1'], 'Unavailable', 'Service Unavailable')
        );
        $consumer->enqueueTransportStep(TransportResult::httpResponse(200, [], 'OK', 'OK'));

        self::assertFalse($consumer->track([
            'userId' => 'user-1',
            'event' => 'Deferred Past Deadline',
            'messageId' => 'msg-deadline-1',
        ]));
        self::assertSame(DeliveryOutcomeKind::RetryableLater, $consumer->getLastDeliveryOutcome()?->kind);
        self::assertCount(1, $consumer->recordedRequests);
        self::assertSame([], $errors);

        $consumer->advanceVirtualTimeMs(1000);
        self::assertFalse($consumer->flush());
        self::assertCount(1, $consumer->recordedRequests);
        self::assertSame([], $consumer->recordedSleepsUs);
        self::assertSame(DeliveryOutcomeKind::RetryExhausted, $consumer->getLastDeliveryOutcome()?->kind);
        self::assertSame('server-503', $consumer->getLastDeliveryOutcome()?->reason);
        self::assertSame(1, $consumer->getLastDeliveryOutcome()?->attempts);
        self::assertSame([[503, 'Unavailable']], $errors);

        // Also verify flushDeferredBatches does not sleep when nextRetryAtMs reaches the retained deadline.
        $consumerNoSleep = new RetryTestConsumer('deadline-fit-key', [
            'data_plane_url' => 'http://deadline-fit.local',
            'ssl' => false,
            'flush_at' => 1,
            'max_elapsed_retry_time' => 1000,
            'max_blocking_retry_delay' => 500,
            'retry_jitter_ratio' => 0,
        ]);
        $consumerNoSleep->setVirtualTimeMs(10);
        $consumerNoSleep->enqueueTransportStep(
            TransportResult::httpResponse(503, ['Retry-After' => '1'], 'Unavailable', 'Service Unavailable')
        );
        self::assertFalse($consumerNoSleep->track([
            'userId' => 'user-1',
            'event' => 'Deferred Exact Deadline',
            'messageId' => 'msg-deadline-2',
        ]));
        $consumerNoSleep->setVirtualTimeMs(600);
        self::assertFalse($consumerNoSleep->flush());
        self::assertSame([], $consumerNoSleep->recordedSleepsUs);
        self::assertCount(1, $consumerNoSleep->recordedRequests);
        self::assertSame(DeliveryOutcomeKind::RetryExhausted, $consumerNoSleep->getLastDeliveryOutcome()?->kind);

        // A batch deferred at attempt === 0 due to peer 429 cooldown starts its own deadline on its first attempt.
        QueueConsumer::resetCooldowns();
        $peerA = new RetryTestConsumer('peer-deadline-key', [
            'data_plane_url' => 'http://peer-deadline.local',
            'ssl' => false,
            'flush_at' => 1,
            'max_retries' => 0,
            'retry_jitter_ratio' => 0,
        ]);
        $peerA->enqueueTransportStep(
            TransportResult::httpResponse(429, ['Retry-After' => '1'], 'Rate limited', 'Too Many Requests')
        );
        self::assertFalse($peerA->track(['userId' => 'u1', 'event' => 'Trigger Cooldown', 'messageId' => 'm-a']));

        $peerB = new RetryTestConsumer('peer-deadline-key', [
            'data_plane_url' => 'http://peer-deadline.local',
            'ssl' => false,
            'flush_at' => 1,
            'max_elapsed_retry_time' => 500,
            'max_blocking_retry_delay' => 100,
            'retry_base_delay' => 100,
            'retry_jitter_ratio' => 0,
        ]);
        $peerB->setVirtualTimeMs(100);
        $peerB->enqueueTransportStep(TransportResult::httpResponse(503, [], 'Unavailable', 'Service Unavailable'));
        $peerB->enqueueTransportStep(TransportResult::httpResponse(200, [], 'OK', 'OK'));

        self::assertFalse($peerB->track(['userId' => 'u2', 'event' => 'Cooldown Deferred', 'messageId' => 'm-b']));
        self::assertCount(0, $peerB->recordedRequests);

        $peerB->setVirtualTimeMs(1100);
        self::assertTrue($peerB->flush());
        self::assertCount(2, $peerB->recordedRequests);
        self::assertSame(DeliveryOutcomeKind::Success, $peerB->getLastDeliveryOutcome()?->kind);
    }

    public function test413SplitWaitsOrDefersSecondHalfWhenFirstHalfTriggers429Cooldown(): void
    {
        // Case 1: cooldown <= max_blocking_retry_delay -> second half waits out cooldown before sending.
        $consumerWait = new RetryTestConsumer('split-wait-key', [
            'data_plane_url' => 'http://split-wait.local',
            'ssl' => false,
            'flush_at' => 10,
            'max_retries' => 0,
            'max_blocking_retry_delay' => 5000,
            'retry_jitter_ratio' => 0,
        ]);
        $consumerWait->enqueueTransportStep(
            TransportResult::httpResponse(413, [], 'Too large', 'Payload Too Large')
        );
        $consumerWait->enqueueTransportStep(
            TransportResult::httpResponse(429, ['Retry-After' => '1'], 'Rate limited', 'Too Many Requests')
        );
        $consumerWait->enqueueTransportStep(TransportResult::httpResponse(200, [], 'OK', 'OK'));

        self::assertTrue($consumerWait->track(['userId' => 'u1', 'event' => 'Left', 'messageId' => 'left-1']));
        self::assertTrue($consumerWait->track(['userId' => 'u2', 'event' => 'Right', 'messageId' => 'right-1']));
        self::assertFalse($consumerWait->flush());

        self::assertCount(3, $consumerWait->recordedRequests);
        self::assertSame(0, $consumerWait->recordedRequests[1]['sentAtMs']);
        self::assertSame(1000, $consumerWait->recordedRequests[2]['sentAtMs']);
        self::assertSame([1000000], $consumerWait->recordedSleepsUs);

        // Case 2: cooldown > max_blocking_retry_delay -> second half defers without sending at t=0.
        QueueConsumer::resetCooldowns();
        $consumerDefer = new RetryTestConsumer('split-defer-key', [
            'data_plane_url' => 'http://split-defer.local',
            'ssl' => false,
            'flush_at' => 10,
            'max_retries' => 0,
            'max_blocking_retry_delay' => 100,
            'retry_jitter_ratio' => 0,
        ]);
        $consumerDefer->enqueueTransportStep(
            TransportResult::httpResponse(413, [], 'Too large', 'Payload Too Large')
        );
        $consumerDefer->enqueueTransportStep(
            TransportResult::httpResponse(429, ['Retry-After' => '1'], 'Rate limited', 'Too Many Requests')
        );
        $consumerDefer->enqueueTransportStep(TransportResult::httpResponse(200, [], 'OK', 'OK'));

        self::assertTrue($consumerDefer->track(['userId' => 'u1', 'event' => 'Left', 'messageId' => 'left-2']));
        self::assertTrue($consumerDefer->track(['userId' => 'u2', 'event' => 'Right', 'messageId' => 'right-2']));
        self::assertFalse($consumerDefer->flush());

        self::assertCount(2, $consumerDefer->recordedRequests);
        self::assertSame([], $consumerDefer->recordedSleepsUs);

        $consumerDefer->advanceVirtualTimeMs(1000);
        self::assertTrue($consumerDefer->flush());
        self::assertCount(3, $consumerDefer->recordedRequests);
        self::assertSame('right-2', $consumerDefer->recordedRequests[2]['messages'][0]['messageId']);

        // Case 3: when both split halves defer, FIFO [left, right] order is preserved on resume.
        QueueConsumer::resetCooldowns();
        $consumerOrder = new RetryTestConsumer('split-order-key', [
            'data_plane_url' => 'http://split-order.local',
            'ssl' => false,
            'flush_at' => 10,
            'max_retries' => 1,
            'max_blocking_retry_delay' => 100,
            'retry_jitter_ratio' => 0,
        ]);
        $consumerOrder->enqueueTransportStep(
            TransportResult::httpResponse(413, [], 'Too large', 'Payload Too Large')
        );
        $consumerOrder->enqueueTransportStep(
            TransportResult::httpResponse(503, ['Retry-After' => '1'], 'Unavailable', 'Service Unavailable')
        );
        $consumerOrder->enqueueTransportStep(
            TransportResult::httpResponse(503, ['Retry-After' => '1'], 'Unavailable', 'Service Unavailable')
        );
        $consumerOrder->enqueueTransportStep(TransportResult::httpResponse(200, [], 'OK', 'OK'));
        $consumerOrder->enqueueTransportStep(TransportResult::httpResponse(200, [], 'OK', 'OK'));

        self::assertTrue($consumerOrder->track(['userId' => 'u1', 'event' => 'Left', 'messageId' => 'left-3']));
        self::assertTrue($consumerOrder->track(['userId' => 'u2', 'event' => 'Right', 'messageId' => 'right-3']));
        self::assertFalse($consumerOrder->flush());
        self::assertCount(3, $consumerOrder->recordedRequests);

        $consumerOrder->advanceVirtualTimeMs(1000);
        self::assertTrue($consumerOrder->flush());
        self::assertCount(5, $consumerOrder->recordedRequests);
        self::assertSame('left-3', $consumerOrder->recordedRequests[3]['messages'][0]['messageId']);
        self::assertSame('right-3', $consumerOrder->recordedRequests[4]['messages'][0]['messageId']);
    }

    public function testFlushExpiresAttempted429DeferredBatchesBeforeScopeCooldownWhilePreservingFreshCooldown(): void
    {
        // Case 1: 200ms budget + 429 Retry-After: 1 -> flush() at 250ms expires with RetryExhausted (attempts=1),
        // NOT RateLimited with attempts=0; fresh event afterward still honors the active 429 scope cooldown.
        $errors250 = [];
        $consumer250 = new RetryTestConsumer('cooldown-expire-250', [
            'data_plane_url' => 'http://cooldown-expire-250.local',
            'ssl' => false,
            'flush_at' => 1,
            'max_elapsed_retry_time' => 200,
            'max_blocking_retry_delay' => 500,
            'retry_jitter_ratio' => 0,
            'error_handler' => static function (int $code, string $message) use (&$errors250): void {
                $errors250[] = [$code, $message];
            },
        ]);
        $consumer250->enqueueTransportStep(
            TransportResult::httpResponse(429, ['Retry-After' => '1'], 'Rate limited', 'Too Many Requests')
        );
        $consumer250->enqueueTransportStep(TransportResult::httpResponse(200, [], 'OK', 'OK'));

        self::assertFalse($consumer250->track([
            'userId' => 'u1',
            'event' => 'Attempted 429',
            'messageId' => 'msg-429-250',
        ]));
        self::assertSame(DeliveryOutcomeKind::RateLimited, $consumer250->getLastDeliveryOutcome()?->kind);
        self::assertSame([], $errors250);

        $consumer250->setVirtualTimeMs(250);
        self::assertFalse($consumer250->flush());
        $outcome250 = $consumer250->getLastDeliveryOutcome();
        self::assertNotNull($outcome250);
        self::assertSame(DeliveryOutcomeKind::RetryExhausted, $outcome250->kind);
        self::assertSame('server-429', $outcome250->reason);
        self::assertSame(429, $outcome250->statusCode);
        self::assertSame('Too Many Requests', $outcome250->statusText);
        self::assertSame('Rate limited', $outcome250->serverMessage);
        self::assertSame(1, $outcome250->attempts);
        self::assertSame(250, $outcome250->elapsedMs);
        self::assertSame([], $consumer250->recordedSleepsUs);
        self::assertSame([[429, 'Rate limited']], $errors250);

        // Fresh event at 300ms still respects the 429 cooldown without issuing a request.
        $consumer250->setVirtualTimeMs(300);
        self::assertFalse($consumer250->track([
            'userId' => 'u2',
            'event' => 'Fresh Event During Cooldown',
            'messageId' => 'msg-fresh-300',
        ]));
        self::assertCount(1, $consumer250->recordedRequests);
        self::assertSame(DeliveryOutcomeKind::RateLimited, $consumer250->getLastDeliveryOutcome()?->kind);
        self::assertSame(0, $consumer250->getLastDeliveryOutcome()?->attempts);

        // Case 2: 200ms budget + 429 Retry-After: 1 -> flush() at 950ms expires immediately with 0ms sleep.
        QueueConsumer::resetCooldowns();
        $consumer950 = new RetryTestConsumer('cooldown-expire-950', [
            'data_plane_url' => 'http://cooldown-expire-950.local',
            'ssl' => false,
            'flush_at' => 1,
            'max_elapsed_retry_time' => 200,
            'max_blocking_retry_delay' => 100,
            'retry_jitter_ratio' => 0,
        ]);
        $consumer950->enqueueTransportStep(
            TransportResult::httpResponse(429, ['Retry-After' => '1'], 'Rate limited', 'Too Many Requests')
        );

        self::assertFalse($consumer950->track([
            'userId' => 'u1',
            'event' => 'Attempted 429 At 950',
            'messageId' => 'msg-429-950',
        ]));

        $consumer950->setVirtualTimeMs(950);
        self::assertFalse($consumer950->flush());
        self::assertSame([], $consumer950->recordedSleepsUs);
        self::assertCount(1, $consumer950->recordedRequests);
        self::assertSame(DeliveryOutcomeKind::RetryExhausted, $consumer950->getLastDeliveryOutcome()?->kind);
        self::assertSame(1, $consumer950->getLastDeliveryOutcome()?->attempts);

        // Case 3: Mixed queue -> attempted deferred batch expires at 250ms while fresh queued event stays held
        // by cooldown until 950ms, when flush() waits the remaining 50ms and delivers the fresh event.
        QueueConsumer::resetCooldowns();
        $consumerMixed = new RetryTestConsumer('cooldown-mixed', [
            'data_plane_url' => 'http://cooldown-mixed.local',
            'ssl' => false,
            'flush_at' => 2,
            'max_elapsed_retry_time' => 200,
            'max_blocking_retry_delay' => 100,
            'retry_jitter_ratio' => 0,
        ]);
        $consumerMixed->enqueueTransportStep(
            TransportResult::httpResponse(429, ['Retry-After' => '1'], 'Rate limited', 'Too Many Requests')
        );
        $consumerMixed->enqueueTransportStep(TransportResult::httpResponse(200, [], 'OK', 'OK'));

        self::assertTrue($consumerMixed->track(['userId' => 'u1', 'event' => 'E1', 'messageId' => 'mix-1']));
        self::assertFalse($consumerMixed->track(['userId' => 'u2', 'event' => 'E2', 'messageId' => 'mix-2']));
        self::assertCount(1, $consumerMixed->recordedRequests);

        // Enqueue 1 fresh event (below flush_at=2 so it sits in $queue), then flush at 250ms.
        $consumerMixed->setVirtualTimeMs(250);
        self::assertTrue($consumerMixed->track(['userId' => 'u3', 'event' => 'Fresh', 'messageId' => 'mix-fresh']));
        self::assertFalse($consumerMixed->flush());
        self::assertSame(DeliveryOutcomeKind::RetryExhausted, $consumerMixed->getLastDeliveryOutcome()?->kind);
        self::assertSame(1, $consumerMixed->getLastDeliveryOutcome()?->attempts);
        self::assertCount(1, $consumerMixed->recordedRequests);
        self::assertSame([], $consumerMixed->recordedSleepsUs);

        // At 950ms, only the fresh event remains; flush() sleeps 50ms to finish cooldown and delivers it.
        $consumerMixed->setVirtualTimeMs(950);
        self::assertTrue($consumerMixed->flush());
        self::assertSame([50000], $consumerMixed->recordedSleepsUs);
        self::assertCount(2, $consumerMixed->recordedRequests);
        self::assertSame('mix-fresh', $consumerMixed->recordedRequests[1]['messages'][0]['messageId']);
    }

    public function testShutdownReportsAllDiscardedDeferredBatchesFrom413Split(): void
    {
        $errors = [];
        $consumer = new RetryTestConsumer('split-shutdown-key', [
            'data_plane_url' => 'http://split-shutdown.local',
            'ssl' => false,
            'flush_at' => 10,
            'max_retries' => 1,
            'max_blocking_retry_delay' => 100,
            'retry_jitter_ratio' => 0,
            'error_handler' => static function (int $code, string $message) use (&$errors): void {
                $errors[] = [$code, $message];
            },
        ]);
        $consumer->enqueueTransportStep(
            TransportResult::httpResponse(413, [], 'Too large', 'Payload Too Large')
        );
        $consumer->enqueueTransportStep(
            TransportResult::httpResponse(503, ['Retry-After' => '1'], 'Left unavailable', 'Left Unavailable')
        );
        $consumer->enqueueTransportStep(
            TransportResult::httpResponse(503, ['Retry-After' => '1'], 'Right unavailable', 'Right Unavailable')
        );

        self::assertTrue($consumer->track(['userId' => 'u1', 'event' => 'Left', 'messageId' => 'sd-left']));
        self::assertTrue($consumer->track(['userId' => 'u2', 'event' => 'Right', 'messageId' => 'sd-right']));
        self::assertFalse($consumer->flush());
        self::assertSame([], $errors);

        $consumer->__destruct();

        self::assertSame([], $consumer->drainPendingMessages());
        self::assertSame(
            [
                [503, 'Left unavailable'],
                [503, 'Right unavailable'],
            ],
            $errors
        );
    }

    public function testCooldownScopeNormalizesSchemeAndHostnameCaseWhilePreservingPathCase(): void
    {
        $peerUpper = new RetryTestConsumer('case-key', [
            'data_plane_url' => 'HTTPS://DP.Example.TEST/Data-Plane/',
            'ssl' => true,
            'flush_at' => 10,
            'max_retries' => 0,
            'max_blocking_retry_delay' => 100,
            'retry_jitter_ratio' => 0,
        ]);
        $peerLower = new RetryTestConsumer('case-key', [
            'data_plane_url' => 'https://dp.example.test/Data-Plane',
            'ssl' => true,
            'flush_at' => 10,
            'max_retries' => 0,
            'max_blocking_retry_delay' => 100,
            'retry_jitter_ratio' => 0,
        ]);
        $peerDifferentPath = new RetryTestConsumer('case-key', [
            'data_plane_url' => 'https://dp.example.test/data-plane',
            'ssl' => true,
            'flush_at' => 10,
            'max_retries' => 0,
            'max_blocking_retry_delay' => 100,
            'retry_jitter_ratio' => 0,
        ]);

        $peerUpper->enqueueTransportStep(
            TransportResult::httpResponse(429, ['Retry-After' => '2'], 'Rate limited', 'Too Many Requests')
        );
        $peerLower->enqueueTransportStep(TransportResult::httpResponse(200, [], 'OK', 'OK'));
        $peerDifferentPath->enqueueTransportStep(TransportResult::httpResponse(200, [], 'OK', 'OK'));

        self::assertTrue($peerUpper->track(['userId' => 'u1', 'event' => 'Trigger 429']));
        self::assertFalse($peerUpper->flush());

        // Same host (different case) and same path must honor the shared cooldown.
        self::assertTrue($peerLower->track(['userId' => 'u2', 'event' => 'Same Scope']));
        self::assertFalse($peerLower->flush());
        self::assertCount(0, $peerLower->recordedRequests);
        self::assertSame(DeliveryOutcomeKind::RateLimited, $peerLower->getLastDeliveryOutcome()?->kind);

        // Different path casing stays a distinct scope and delivers immediately.
        self::assertTrue($peerDifferentPath->track(['userId' => 'u3', 'event' => 'Other Path']));
        self::assertTrue($peerDifferentPath->flush());
        self::assertCount(1, $peerDifferentPath->recordedRequests);
    }

    public function testShutdownDuringScopeCooldownReportsBothDeferredAndNewlyQueuedBatches(): void
    {
        $errors = [];
        $consumer = new RetryTestConsumer('cooldown-mixed-shutdown', [
            'data_plane_url' => 'http://cooldown-mixed-shutdown.local',
            'ssl' => false,
            'flush_at' => 10,
            'max_retries' => 1,
            'max_blocking_retry_delay' => 100,
            'retry_jitter_ratio' => 0,
            'error_handler' => static function (int $code, string $message) use (&$errors): void {
                $errors[] = [$code, $message];
            },
        ]);
        $consumer->enqueueTransportStep(
            TransportResult::httpResponse(429, ['Retry-After' => '2'], 'Rate limited', 'Too Many Requests')
        );

        // First flush defers batch 1 and activates the 2s scope cooldown.
        self::assertTrue($consumer->track(['userId' => 'u1', 'event' => 'Deferred']));
        self::assertFalse($consumer->flush());
        self::assertSame([], $errors);

        // Queue a new event while the scope cooldown is still active, then destruct.
        self::assertTrue($consumer->track(['userId' => 'u2', 'event' => 'Newly Queued']));
        $consumer->__destruct();

        self::assertSame(
            [
                [429, 'Rate limit cooldown active at shutdown'],
                [429, 'Rate limited'],
            ],
            $errors
        );
    }

    /**
     * @template T
     * @param callable():T $callback
     * @return array{0:T,1:string}
     */
    private function captureErrorLog(callable $callback): array
    {
        $logFile = tempnam(sys_get_temp_dir(), 'rudder-php-sdk-retry-log-');
        self::assertNotFalse($logFile);

        $previousLog = ini_set('error_log', $logFile);
        try {
            $result = $callback();
            $logContents = file_get_contents($logFile);
            self::assertNotFalse($logContents);

            return [$result, $logContents];
        } finally {
            if ($previousLog !== false) {
                ini_set('error_log', $previousLog);
            }
            @unlink($logFile);
        }
    }
}
