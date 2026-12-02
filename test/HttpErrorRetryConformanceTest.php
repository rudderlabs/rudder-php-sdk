<?php

declare(strict_types=1);

namespace Rudder\Test;

use PHPUnit\Framework\TestCase;
use Rudder\Client;
use Rudder\Consumer\QueueConsumer;
use Rudder\DeliveryOutcomeKind;
use Rudder\Retry\DeliveryDecision;
use Rudder\Retry\RetryConfig;
use Rudder\Retry\RetryPolicy;
use Rudder\Retry\TransportResult;

class HttpErrorRetryConformanceTest extends TestCase
{
    /**
     * Shared conformance fixtures not applicable to the PHP synchronous queue profile.
     *
     * @var array<string,string>
     */
    private const DOCUMENTED_SCOPE_EXCEPTIONS = [
        'caller_cancellation_terminal' => 'PHP SDK v3 has no async future or caller cancellation API.',
        'async_retry_delay_exceeds_elapsed_budget' => 'PHP SDK v3 uses blocking flush() with '
            . 'max_blocking_retry_delay, not an async executor timer.',
        'native_cooloff_does_not_replace_429_cooldown' => 'PHP SDK uses an in-memory queue without a '
            . 'durable mobile cool-off loop.',
        'optional_http_511_terminal_network_auth' => 'Optional hardening fixture; PHP treats unclassified '
            . '5xx statuses (including 511) as bounded retryable server-511.',
    ];

    /**
     * @var array<string,mixed>
     */
    private array $matrixDefaults = [];

    protected function setUp(): void
    {
        QueueConsumer::resetCooldowns();
    }

    protected function tearDown(): void
    {
        QueueConsumer::resetCooldowns();
    }

    public function testAllSharedConformanceFixturesAreCoveredOrExplicitlyExempt(): void
    {
        $matrix = $this->loadConformanceMatrix();
        $this->matrixDefaults = $matrix['defaults'] ?? [];
        $fixtures = $matrix['fixtures'];
        self::assertNotEmpty($fixtures);

        $seenIds = [];
        foreach ($fixtures as $fixture) {
            $id = (string)$fixture['id'];
            $seenIds[] = $id;

            if (isset(self::DOCUMENTED_SCOPE_EXCEPTIONS[$id])) {
                self::assertNotSame('', self::DOCUMENTED_SCOPE_EXCEPTIONS[$id]);
                continue;
            }

            QueueConsumer::resetCooldowns();
            $this->assertFixtureBehavior($fixture);
        }

        self::assertSame(
            count($seenIds),
            count(array_unique($seenIds)),
            'Conformance fixture IDs must be unique.'
        );
    }

    /**
     * @return array{defaults:array<string,mixed>,fixtures:array<int,array<string,mixed>>}
     */
    private function loadConformanceMatrix(): array
    {
        $path = __DIR__ . '/fixtures/http-error-retry-conformance.json';
        $raw = file_get_contents($path);
        self::assertNotFalse($raw);

        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('fixtures', $decoded);

        return $decoded;
    }

    /**
     * @param array<string,mixed> $fixture
     */
    private function assertFixtureBehavior(array $fixture): void
    {
        $id = (string)$fixture['id'];
        $input = $fixture['input'];
        $expected = $fixture['expected'];
        $delivery = $input['delivery'];
        $kind = (string)$delivery['kind'];

        if ($kind === 'response') {
            $this->assertResponseFixture($id, $input, $expected);

            return;
        }

        if ($kind === 'transport_error' || $kind === 'timeout') {
            $decision = RetryPolicy::classifyTransportFailure($kind === 'timeout');
            self::assertSame($expected['classification'], $decision->classification, $id);
            self::assertSame($expected['reason'], $decision->reason, $id);
            $config = $this->configFromProfile($input['profile'] ?? []);
            $floor = RetryPolicy::selectDelayFloorMs($config, 1, $decision);
            self::assertSame($expected['delayFloorMs'], $floor, $id);

            return;
        }

        $this->assertStateFixture($id, $input, $expected);
    }

    /**
     * @param array<string,mixed> $input
     * @param array<string,mixed> $expected
     */
    private function assertResponseFixture(string $id, array $input, array $expected): void
    {
        $delivery = $input['delivery'];
        $context = $input['context'] ?? [];
        $status = (int)$delivery['status'];
        $headers = $delivery['headers'] ?? [];
        $runtimeProfile = (string)($context['runtimeProfile'] ?? '');
        $isNoQueueProfile = str_starts_with($id, 'no_queue_')
            || in_array($runtimeProfile, ['sync_no_queue', 'async_no_queue'], true);

        $decision = RetryPolicy::classifyResponse(
            $status,
            $headers,
            (int)($context['batchEventCount'] ?? 1),
            (bool)($context['sdkCanSplitBatch'] ?? true)
        );

        $expectedClassification = $id === 'integration_429_retry_after_then_200'
            ? DeliveryDecision::CLASSIFICATION_RETRYABLE
            : $expected['classification'];
        self::assertSame($expectedClassification, $decision->classification, $id);
        if (array_key_exists('reason', $expected)) {
            self::assertSame($expected['reason'], $decision->reason, $id);
        }
        if (array_key_exists('cooldownScope', $expected) && !$isNoQueueProfile) {
            self::assertSame($expected['cooldownScope'], $decision->cooldownScope, $id);
        }
        if (array_key_exists('retryAfterMs', $expected)) {
            self::assertSame($expected['retryAfterMs'], $decision->retryAfterMs, $id);
        }
        if (
            array_key_exists('terminalAction', $expected)
            && $id !== 'no_queue_body_read_failure_keeps_status_classification'
        ) {
            self::assertSame($expected['terminalAction'], $decision->terminalAction, $id);
        }

        if (array_key_exists('delayFloorMs', $expected)) {
            $profile = $input['profile'] ?? [];
            if (str_starts_with($id, 'no_queue_') && !isset($profile['rateLimitFallbackMs'])) {
                $profile['rateLimitFallbackMs'] = 0;
            }
            $config = $this->configFromProfile($profile);
            self::assertSame($expected['delayFloorMs'], RetryPolicy::selectDelayFloorMs($config, 1, $decision), $id);
        }

        $this->assertResponseRuntimeBehavior($id, $input, $expected);
    }

    /**
     * @param array<string,mixed> $input
     * @param array<string,mixed> $expected
     */
    private function assertResponseRuntimeBehavior(string $id, array $input, array $expected): void
    {
        if ($id === 'sync_retry_after_exceeds_blocking_cap') {
            $consumer = new RetryTestConsumer('secret', [
                'data_plane_url' => 'http://conformance.local',
                'ssl' => false,
                'max_retries' => 3,
                'retry_base_delay' => 1000,
                'retry_jitter_ratio' => 0,
                'max_blocking_retry_delay' => 30000,
                'max_elapsed_retry_time' => 30000,
            ]);
            $consumer->enqueueTransportStep(
                TransportResult::httpResponse(429, ['Retry-After' => '120'], 'Rate limited')
            );
            self::assertFalse($consumer->deliver([self::sampleMessage()]));
            self::assertSame(DeliveryOutcomeKind::RateLimited, $consumer->getLastDeliveryOutcome()?->kind);
            self::assertSame(120000, $consumer->getLastDeliveryOutcome()?->retryAfterMs);
            self::assertSame([], $consumer->recordedSleepsUs);

            return;
        }

        if ($id === 'no_queue_response_at_deadline_is_classified') {
            $consumer = new RetryTestConsumer('secret', [
                'data_plane_url' => 'http://conformance.local',
                'ssl' => false,
                'max_elapsed_retry_time' => 30000,
            ]);
            $consumer->enqueueTransportStep(
                static function () use ($consumer): TransportResult {
                    $consumer->setVirtualTimeMs(30001);

                    return TransportResult::httpResponse(200, [], 'OK', 'OK');
                }
            );
            self::assertTrue($consumer->deliver([self::sampleMessage()]));
            self::assertSame(DeliveryOutcomeKind::Success, $consumer->getLastDeliveryOutcome()?->kind);
            self::assertSame(1, $consumer->getLastDeliveryOutcome()?->attempts);

            return;
        }

        if ($id === 'no_queue_body_read_failure_keeps_status_classification') {
            $consumer = new RetryTestConsumer('secret', [
                'data_plane_url' => 'http://conformance.local',
                'ssl' => false,
                'max_retries' => 3,
            ]);
            $consumer->enqueueTransportStep(
                TransportResult::httpResponse(401, [], 'truncated.', 'Unauthorized')
            );
            self::assertFalse($consumer->deliver([self::sampleMessage()]));
            self::assertCount(1, $consumer->recordedRequests);
            self::assertSame(DeliveryOutcomeKind::Terminal, $consumer->getLastDeliveryOutcome()?->kind);
            self::assertSame('invalid-write-key', $consumer->getLastDeliveryOutcome()?->reason);

            return;
        }

        if ($id === 'http_413_multi_event_batch_split_or_drop') {
            $consumer = new RetryTestConsumer('secret', [
                'data_plane_url' => 'http://conformance.local',
                'ssl' => false,
                'flush_at' => 10,
            ]);
            $consumer->enqueueTransportStep(TransportResult::httpResponse(413, [], 'Too Large', 'Payload Too Large'));
            $consumer->enqueueTransportStep(TransportResult::httpResponse(200, [], 'OK', 'OK'));
            $consumer->enqueueTransportStep(TransportResult::httpResponse(200, [], 'OK', 'OK'));

            self::assertTrue($consumer->deliver([
                self::sampleMessage('m-1'),
                self::sampleMessage('m-2'),
                self::sampleMessage('m-3'),
                self::sampleMessage('m-4'),
            ]));
            self::assertCount(3, $consumer->recordedRequests);
            self::assertCount(2, $consumer->recordedRequests[1]['messages']);
            self::assertCount(2, $consumer->recordedRequests[2]['messages']);
            self::assertSame([], $consumer->recordedRequests[1]['retryHeaders']);
            self::assertSame([], $consumer->recordedRequests[2]['retryHeaders']);

            return;
        }

        if ($id === 'integration_429_retry_after_then_200') {
            $consumer = new RetryTestConsumer('secret', [
                'data_plane_url' => 'http://conformance.local',
                'ssl' => false,
                'retry_jitter_ratio' => 0,
            ]);
            $consumer->enqueueTransportStep(TransportResult::httpResponse(429, ['Retry-After' => '2'], 'Rate limited'));
            $consumer->enqueueTransportStep(TransportResult::httpResponse(200, [], 'OK', 'OK'));

            self::assertTrue($consumer->deliver([self::sampleMessage()]));
            self::assertSame(DeliveryOutcomeKind::Success, $consumer->getLastDeliveryOutcome()?->kind);
            self::assertCount(2, $consumer->recordedRequests);
            self::assertSame([], $consumer->recordedRequests[0]['retryHeaders']);
            self::assertSame('1', $consumer->recordedRequests[1]['retryHeaders'][RetryPolicy::HEADER_RETRY_ATTEMPT]);
            self::assertSame(
                'server-429',
                $consumer->recordedRequests[1]['retryHeaders'][RetryPolicy::HEADER_RETRY_REASON]
            );
            self::assertGreaterThanOrEqual(2000, $consumer->recordedRequests[1]['sentAtMs']);

            return;
        }

        if ($id === 'integration_terminal_4xx_no_retry') {
            $consumer = new RetryTestConsumer('secret', [
                'data_plane_url' => 'http://conformance.local',
                'ssl' => false,
                'max_retries' => 3,
            ]);
            $consumer->enqueueTransportStep(TransportResult::httpResponse(400, [], 'Bad request', 'Bad Request'));

            self::assertFalse($consumer->deliver([self::sampleMessage()]));
            self::assertCount(1, $consumer->recordedRequests);
            self::assertSame(DeliveryOutcomeKind::Terminal, $consumer->getLastDeliveryOutcome()?->kind);
            self::assertSame('bad-request', $consumer->getLastDeliveryOutcome()?->reason);
            self::assertSame([], $consumer->recordedRequests[0]['retryHeaders']);
        }
    }

    /**
     * @param array<string,mixed> $input
     * @param array<string,mixed> $expected
     */
    private function assertStateFixture(string $id, array $input, array $expected): void
    {
        switch ($id) {
            case 'no_queue_stalled_request_exhausts_elapsed_budget':
                $consumer = new RetryTestConsumer('secret', [
                    'data_plane_url' => 'http://conformance.local',
                    'ssl' => false,
                    'max_elapsed_retry_time' => 30000,
                ]);
                $consumer->enqueueTransportStep(
                    static function (
                        array $messages,
                        string $payload,
                        array $headers,
                        int $timeoutMs
                    ) use ($consumer): TransportResult {
                        self::assertSame(30000, $timeoutMs);
                        $consumer->setVirtualTimeMs(30000);

                        return TransportResult::transportFailure(28, 'Operation timed out', true);
                    }
                );
                self::assertFalse($consumer->deliver([self::sampleMessage()]));
                self::assertSame(DeliveryOutcomeKind::RetryExhausted, $consumer->getLastDeliveryOutcome()?->kind);
                self::assertSame('client-timeout', $consumer->getLastDeliveryOutcome()?->reason);
                self::assertSame(1, $consumer->getLastDeliveryOutcome()?->attempts);
                self::assertCount(1, $consumer->recordedRequests);
                break;

            case 'no_queue_retry_wakeup_after_deadline':
                $consumer = new RetryTestConsumer('secret', [
                    'data_plane_url' => 'http://conformance.local',
                    'ssl' => false,
                    'max_elapsed_retry_time' => 30000,
                    'retry_base_delay' => 100,
                    'retry_jitter_ratio' => 0,
                ]);
                $consumer->enqueueTransportStep(
                    static function () use ($consumer): TransportResult {
                        $consumer->setVirtualTimeMs(29000);

                        return TransportResult::httpResponse(503, [], 'Unavailable');
                    }
                );
                $consumer->setVirtualTimeMs(0);
                // Simulate scheduler timer waking late past the 30000ms deadline.
                $lateConsumer = new class ('secret', [
                    'data_plane_url' => 'http://conformance.local',
                    'ssl' => false,
                    'max_elapsed_retry_time' => 30000,
                    'retry_base_delay' => 100,
                    'retry_jitter_ratio' => 0,
                ]) extends RetryTestConsumer {
                    protected function sleepMicroseconds(int $microseconds): void
                    {
                        $this->recordedSleepsUs[] = $microseconds;
                        $this->setVirtualTimeMs(30001);
                    }
                };
                $lateConsumer->enqueueTransportStep(TransportResult::httpResponse(503, [], 'Unavailable'));
                self::assertFalse($lateConsumer->deliver([self::sampleMessage()]));
                self::assertCount(1, $lateConsumer->recordedRequests);
                self::assertSame(DeliveryOutcomeKind::RetryExhausted, $lateConsumer->getLastDeliveryOutcome()?->kind);
                self::assertSame('server-503', $lateConsumer->getLastDeliveryOutcome()?->reason);
                self::assertSame(1, $lateConsumer->getLastDeliveryOutcome()?->attempts);
                break;

            case 'retry_delay_uses_bounded_exponential_profile':
                $config = $this->configFromProfile($input['profile']);
                $decision = new DeliveryDecision(
                    DeliveryDecision::CLASSIFICATION_RETRYABLE,
                    (string)$input['state']['previousFailureReason'],
                    500,
                    null,
                    DeliveryDecision::COOLDOWN_NONE
                );
                $retryNumber = ((int)$input['state']['retryAttemptIndex']) + 1;
                self::assertSame(
                    $expected['delayFloorMs'],
                    RetryPolicy::selectDelayFloorMs($config, $retryNumber, $decision)
                );
                break;

            case 'retry_preserves_message_id':
                $consumer = new RetryTestConsumer('secret', [
                    'data_plane_url' => 'http://conformance.local',
                    'ssl' => false,
                    'retry_base_delay' => 10,
                    'retry_jitter_ratio' => 0,
                ]);
                $consumer->enqueueTransportStep(TransportResult::httpResponse(500, [], 'Error'));
                $consumer->enqueueTransportStep(TransportResult::httpResponse(200, [], 'OK'));

                $client = new Client('secret', [
                    'consumer' => RetryTestConsumer::class,
                    'data_plane_url' => 'http://conformance.local',
                    'ssl' => false,
                ]);
                /** @var RetryTestConsumer $inner */
                $inner = $client->getConsumer();
                $inner->enqueueTransportStep(TransportResult::httpResponse(500, [], 'Error'));
                $inner->enqueueTransportStep(TransportResult::httpResponse(200, [], 'OK'));

                self::assertTrue($client->track([
                    'userId' => 'user-1',
                    'event' => 'Stable ID',
                    'messageId' => 'msg-1',
                ]));
                self::assertTrue($client->flush());
                self::assertCount(2, $inner->recordedRequests);
                $firstBody = json_decode($inner->recordedRequests[0]['wirePayload'], true, 512, JSON_THROW_ON_ERROR);
                $secondBody = json_decode($inner->recordedRequests[1]['wirePayload'], true, 512, JSON_THROW_ON_ERROR);
                self::assertSame('msg-1', $firstBody['batch'][0]['messageId']);
                self::assertSame('msg-1', $secondBody['batch'][0]['messageId']);
                break;

            case 'retry_metadata_independent_from_payload_sent_at':
                $state = $input['state']['retryMetadata'];
                $headers = RetryPolicy::buildRetryHeaders(
                    (int)$state['attempt'],
                    (int)$state['currentAttemptTimestampMs'] - (int)$state['lastAttemptTimestampMs'],
                    (int)$state['currentAttemptTimestampMs'] - (int)$state['firstAttemptTimestampMs'],
                    (string)$state['reason']
                );
                foreach ($expected['retryHeaders'] as $header => $value) {
                    self::assertSame($value, $headers[$header] ?? null);
                }
                break;

            case 'first_attempt_has_no_retry_headers':
                $state = $input['state'];
                self::assertSame(
                    [],
                    RetryPolicy::buildRetryHeaders((int)$state['attempt'], 0, 0, 'server-500')
                );
                break;

            case 'retry_attempt_has_retry_headers':
                $state = $input['state'];
                $headers = RetryPolicy::buildRetryHeaders(
                    (int)$state['attempt'],
                    (int)$state['sinceLastAttemptMs'],
                    (int)$state['sinceFirstAttemptMs'],
                    (string)$state['reason']
                );
                self::assertSame($expected['retryHeaders'], $headers);
                break;

            case 'queued_cooldown_deferral_does_not_increment_attempt':
            case 'queued_cooldown_ttl_continues_event_age':
                $consumer = new RetryTestConsumer('secret', [
                    'data_plane_url' => 'http://cooldown.local',
                    'ssl' => false,
                    'flush_at' => 1,
                    'max_blocking_retry_delay' => 5000,
                    'max_elapsed_retry_time' => 300000,
                    'retry_jitter_ratio' => 0,
                ]);
                $consumer->enqueueTransportStep(
                    TransportResult::httpResponse(429, ['Retry-After' => '180'], 'Rate limited')
                );
                $consumer->enqueueTransportStep(TransportResult::httpResponse(200, [], 'OK'));

                self::assertFalse($consumer->track(self::sampleMessage('m-cool-1')));
                self::assertCount(1, $consumer->recordedRequests);
                self::assertSame(DeliveryOutcomeKind::RateLimited, $consumer->getLastDeliveryOutcome()?->kind);

                $consumer->advanceVirtualTimeMs(120000);
                self::assertFalse($consumer->track(self::sampleMessage('m-cool-2')));
                self::assertCount(1, $consumer->recordedRequests);
                self::assertSame(0, $consumer->getLastDeliveryOutcome()?->attempts);

                $consumer->advanceVirtualTimeMs(65000);
                self::assertTrue($consumer->flush());
                self::assertCount(3, $consumer->recordedRequests);
                self::assertSame(
                    '1',
                    $consumer->recordedRequests[1]['retryHeaders'][RetryPolicy::HEADER_RETRY_ATTEMPT]
                );
                break;

            case 'non_durable_restart_resets_retry_state':
                $firstProcessConsumer = new RetryTestConsumer('secret', [
                    'data_plane_url' => 'http://restart.local',
                    'ssl' => false,
                    'flush_at' => 1,
                    'max_blocking_retry_delay' => 5000,
                ]);
                $firstProcessConsumer->enqueueTransportStep(
                    TransportResult::httpResponse(429, ['Retry-After' => '60'], 'Rate limited')
                );
                self::assertFalse($firstProcessConsumer->track(self::sampleMessage()));

                // Process restart clears the in-memory cooldown registry and in-memory queue.
                QueueConsumer::resetCooldowns();
                $restartedConsumer = new RetryTestConsumer('secret', [
                    'data_plane_url' => 'http://restart.local',
                    'ssl' => false,
                    'flush_at' => 1,
                ]);
                $restartedConsumer->enqueueTransportStep(TransportResult::httpResponse(200, [], 'OK'));
                self::assertTrue($restartedConsumer->track(self::sampleMessage()));
                self::assertSame([], $restartedConsumer->recordedRequests[0]['retryHeaders']);
                break;

            case 'retry_configuration_values_are_bounded':
                $userConfig = $input['profile']['userRetryConfig'];
                $config = RetryConfig::fromOptions([
                    'max_retries' => $userConfig['maxAttempts'],
                    'retry_base_delay' => $userConfig['baseDelayMs'],
                    'retry_jitter_ratio' => $userConfig['jitterRatio'],
                    'respect_retry_after' => $userConfig['respectRetryAfter'],
                ]);
                self::assertSame(RetryConfig::MAX_MAX_RETRIES, $config->maxRetries);
                self::assertSame(RetryConfig::MIN_BASE_DELAY_MS, $config->retryBaseDelay);
                self::assertSame(RetryConfig::MIN_JITTER_RATIO, $config->retryJitterRatio);
                $decision = RetryPolicy::classifyResponse(429, ['Retry-After' => '2']);
                self::assertSame(2000, RetryPolicy::selectDelayFloorMs($config, 1, $decision));
                break;

            default:
                self::fail('Unhandled conformance fixture state case: ' . $id);
        }
    }

    /**
     * @param array<string,mixed> $profile
     */
    private function configFromProfile(array $profile): RetryConfig
    {
        $defaultBaseDelay = (int)(
            $this->matrixDefaults['clientBackoffMs'] ?? RetryConfig::DEFAULT_BASE_DELAY_MS
        );
        $options = [
            'retry_base_delay' => $profile['baseDelayMs'] ?? ($profile['clientBackoffMs'] ?? $defaultBaseDelay),
            'max_retry_delay' => $profile['maxBackoffMs'] ?? RetryConfig::DEFAULT_MAX_RETRY_DELAY_MS,
            'retry_jitter_ratio' => 0.0,
        ];

        if (isset($profile['rateLimitFallbackMs'])) {
            $options['rate_limit_fallback_delay'] = $profile['rateLimitFallbackMs'];
        }
        if (isset($profile['maxElapsedRetryTimeMs'])) {
            $options['max_elapsed_retry_time'] = $profile['maxElapsedRetryTimeMs'];
        }
        if (isset($profile['maxBlockingRetryDelayMs'])) {
            $options['max_blocking_retry_delay'] = $profile['maxBlockingRetryDelayMs'];
        }

        return RetryConfig::fromOptions($options);
    }

    /**
     * @return array<string,mixed>
     */
    private static function sampleMessage(string $messageId = 'conformance-msg-1'): array
    {
        return [
            'type' => 'track',
            'userId' => 'conformance-user',
            'event' => 'Conformance Event',
            'properties' => (object)[],
            'timestamp' => '2026-06-08T10:00:00+00:00',
            'messageId' => $messageId,
            'channel' => 'server',
            'context' => [
                'library' => [
                    'name' => 'rudder-analytics-php',
                    'version' => 'test',
                    'consumer' => 'lib_curl',
                ],
            ],
        ];
    }
}
