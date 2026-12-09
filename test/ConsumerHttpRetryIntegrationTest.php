<?php

declare(strict_types=1);

namespace Rudder\Test;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Rudder\Client;
use Rudder\Consumer\LibCurl;
use Rudder\Consumer\QueueConsumer;
use Rudder\Consumer\Socket;
use Rudder\DeliveryOutcomeKind;
use Rudder\Retry\RetryPolicy;
use Rudder\Rudder;
use RuntimeException;

class ConsumerHttpRetryIntegrationTest extends TestCase
{
    /**
     * @var resource|null
     */
    private $serverProcess = null;

    /**
     * @var array<int,resource>
     */
    private array $serverPipes = [];

    private string $tempDir = '';

    protected function setUp(): void
    {
        QueueConsumer::resetCooldowns();
        $clientProp = new ReflectionProperty(Rudder::class, 'client');
        $clientProp->setValue(null, null);
    }

    protected function tearDown(): void
    {
        $this->stopFakeServer();
        QueueConsumer::resetCooldowns();
        $clientProp = new ReflectionProperty(Rudder::class, 'client');
        $clientProp->setValue(null, null);
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function consumerProvider(): array
    {
        return [
            'lib_curl' => ['lib_curl'],
            'socket' => ['socket'],
        ];
    }

    /**
     * @dataProvider consumerProvider
     */
    public function test429WithRetryAfterHonorsFloorAndSendsRetryHeaders(string $consumerType): void
    {
        $url = $this->startFakeServer([
            [
                'status' => 429,
                'reason' => 'Too Many Requests',
                'headers' => ['Retry-After' => '1'],
                'body' => 'slow down',
            ],
            ['status' => 200, 'reason' => 'OK', 'headers' => [], 'body' => 'OK'],
        ]);

        $errors = [];
        $client = new Client('wk-429-' . $consumerType, [
            'consumer' => $consumerType,
            'data_plane_url' => $url,
            'ssl' => false,
            'compress_request' => false,
            'flush_at' => 1,
            'max_retries' => 3,
            'retry_jitter_ratio' => 0,
            'error_handler' => static function (int $code, string $message) use (&$errors): void {
                $errors[] = [$code, $message];
            },
        ]);

        $start = microtime(true);
        $ok = $client->track([
            'userId' => 'user-429',
            'event' => 'Retry 429 Event',
            'messageId' => 'stable-id-429',
        ]);
        $elapsed = microtime(true) - $start;

        self::assertTrue($ok);
        self::assertGreaterThanOrEqual(0.95, $elapsed);
        self::assertSame([], $errors);

        $outcome = $client->getLastDeliveryOutcome();
        self::assertNotNull($outcome);
        self::assertSame(DeliveryOutcomeKind::Success, $outcome->kind);
        self::assertSame(200, $outcome->statusCode);
        self::assertSame(2, $outcome->attempts);

        $requests = $this->readRecordedRequests();
        self::assertCount(2, $requests);
        self::assertArrayNotHasKey('rsa-retry-attempt', $requests[0]['headers']);
        self::assertArrayNotHasKey('rsa-retry-reason', $requests[0]['headers']);
        self::assertSame('1', $requests[1]['headers']['rsa-retry-attempt'] ?? null);
        self::assertSame('server-429', $requests[1]['headers']['rsa-retry-reason'] ?? null);
        self::assertArrayHasKey('rsa-since-last-attempt', $requests[1]['headers']);
        self::assertArrayHasKey('rsa-since-first-attempt', $requests[1]['headers']);

        $firstPayload = json_decode($requests[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        $secondPayload = json_decode($requests[1]['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('stable-id-429', $firstPayload['batch'][0]['messageId']);
        self::assertSame('stable-id-429', $secondPayload['batch'][0]['messageId']);
    }

    /**
     * @dataProvider terminalStatusProvider
     */
    public function testTerminalStatusesDoNotRetry(string $consumerType, int $statusCode, string $expectedReason): void
    {
        $url = $this->startFakeServer([
            ['status' => $statusCode, 'reason' => 'Terminal', 'headers' => [], 'body' => 'rejected'],
            ['status' => 200, 'reason' => 'OK', 'headers' => [], 'body' => 'OK'],
        ]);

        $errors = [];
        $client = new Client('wk-term-' . $consumerType . '-' . $statusCode, [
            'consumer' => $consumerType,
            'data_plane_url' => $url,
            'ssl' => false,
            'compress_request' => false,
            'flush_at' => 1,
            'max_retries' => 3,
            'error_handler' => static function (int $code, string $message) use (&$errors): void {
                $errors[] = [$code, $message];
            },
        ]);

        self::assertFalse($client->track(['userId' => 'user-term', 'event' => 'Terminal Event']));
        self::assertCount(1, $this->readRecordedRequests());
        self::assertCount(1, $errors);
        self::assertSame($statusCode, $errors[0][0]);

        $outcome = $client->getLastDeliveryOutcome();
        self::assertNotNull($outcome);
        self::assertSame(DeliveryOutcomeKind::Terminal, $outcome->kind);
        self::assertSame($expectedReason, $outcome->reason);
        self::assertSame($statusCode, $outcome->statusCode);
        self::assertSame(1, $outcome->attempts);
    }

    /**
     * @return array<string,array{0:string,1:int,2:string}>
     */
    public static function terminalStatusProvider(): array
    {
        $cases = [];
        $statuses = [
            301 => 'protocol-incompatible',
            400 => 'bad-request',
            401 => 'invalid-write-key',
            403 => 'forbidden',
            404 => 'not-found',
            415 => 'unsupported-media-type',
            422 => 'unprocessable-payload',
        ];
        foreach (['lib_curl', 'socket'] as $consumer) {
            foreach ($statuses as $code => $reason) {
                $cases["{$consumer}_{$code}"] = [$consumer, $code, $reason];
            }
        }

        return $cases;
    }

    /**
     * @dataProvider unknown4xxProvider
     */
    public function testUnknown4xxStatusesRetryWithExactReason(string $consumerType, int $statusCode): void
    {
        $url = $this->startFakeServer([
            ['status' => $statusCode, 'reason' => 'Client Retryable', 'headers' => [], 'body' => 'retry me'],
            ['status' => 200, 'reason' => 'OK', 'headers' => [], 'body' => 'OK'],
        ]);

        $client = new Client('wk-4xx-' . $consumerType . '-' . $statusCode, [
            'consumer' => $consumerType,
            'data_plane_url' => $url,
            'ssl' => false,
            'compress_request' => false,
            'flush_at' => 1,
            'max_retries' => 2,
            'retry_base_delay' => 10,
            'retry_jitter_ratio' => 0,
        ]);

        self::assertTrue($client->track(['userId' => 'user-4xx', 'event' => 'Unknown 4xx Event']));
        $requests = $this->readRecordedRequests();
        self::assertCount(2, $requests);
        self::assertSame(
            'server-' . $statusCode,
            $requests[1]['headers']['rsa-retry-reason'] ?? null
        );
    }

    /**
     * @return array<string,array{0:string,1:int}>
     */
    public static function unknown4xxProvider(): array
    {
        $cases = [];
        foreach (['lib_curl', 'socket'] as $consumer) {
            foreach ([408, 418, 421, 425] as $code) {
                $cases["{$consumer}_{$code}"] = [$consumer, $code];
            }
        }

        return $cases;
    }

    /**
     * @dataProvider consumerProvider
     */
    public function test413SplitsMultiEventBatchAndDropsSingleOversizedEvent(string $consumerType): void
    {
        $url = $this->startFakeServer([
            ['status' => 413, 'reason' => 'Payload Too Large', 'headers' => [], 'body' => 'too large'],
            ['status' => 200, 'reason' => 'OK', 'headers' => [], 'body' => 'OK'],
            ['status' => 200, 'reason' => 'OK', 'headers' => [], 'body' => 'OK'],
            ['status' => 413, 'reason' => 'Payload Too Large', 'headers' => [], 'body' => 'single too large'],
        ]);

        $errors = [];
        $client = new Client('wk-413-' . $consumerType, [
            'consumer' => $consumerType,
            'data_plane_url' => $url,
            'ssl' => false,
            'compress_request' => false,
            'flush_at' => 10,
            'flush_interval' => 1000,
            'error_handler' => static function (int $code, string $message) use (&$errors): void {
                $errors[] = [$code, $message];
            },
        ]);

        for ($i = 1; $i <= 4; $i++) {
            self::assertTrue($client->track([
                'userId' => 'user-413',
                'event' => 'Split Event ' . $i,
                'messageId' => 'split-msg-' . $i,
            ]));
        }

        self::assertTrue($client->flush());
        self::assertSame(DeliveryOutcomeKind::Success, $client->getLastDeliveryOutcome()?->kind);
        self::assertSame([], $errors);

        $requests = $this->readRecordedRequests();
        self::assertCount(3, $requests);
        $b0 = json_decode($requests[0]['body'], true, 512, JSON_THROW_ON_ERROR)['batch'];
        $b1 = json_decode($requests[1]['body'], true, 512, JSON_THROW_ON_ERROR)['batch'];
        $b2 = json_decode($requests[2]['body'], true, 512, JSON_THROW_ON_ERROR)['batch'];
        self::assertCount(4, $b0);
        self::assertCount(2, $b1);
        self::assertCount(2, $b2);
        self::assertSame(['split-msg-1', 'split-msg-2'], array_column($b1, 'messageId'));
        self::assertSame(['split-msg-3', 'split-msg-4'], array_column($b2, 'messageId'));
        self::assertArrayNotHasKey('rsa-retry-attempt', $requests[1]['headers']);
        self::assertArrayNotHasKey('rsa-retry-attempt', $requests[2]['headers']);

        self::assertTrue($client->track([
            'userId' => 'user-413',
            'event' => 'Single Oversized Event',
            'messageId' => 'single-413',
        ]));
        self::assertFalse($client->flush());
        self::assertCount(4, $this->readRecordedRequests());
        self::assertCount(1, $errors);
        self::assertSame(413, $errors[0][0]);
        self::assertSame(DeliveryOutcomeKind::Terminal, $client->getLastDeliveryOutcome()?->kind);
        self::assertSame('payload-too-large', $client->getLastDeliveryOutcome()?->reason);
    }

    /**
     * @dataProvider consumerProvider
     */
    public function test429CooldownDefersWithoutHttpRequestsThenResumes(string $consumerType): void
    {
        $url = $this->startFakeServer([
            [
                'status' => 429,
                'reason' => 'Too Many Requests',
                'headers' => ['Retry-After' => '60'],
                'body' => 'cooldown',
            ],
            ['status' => 200, 'reason' => 'OK', 'headers' => [], 'body' => 'OK'],
            ['status' => 200, 'reason' => 'OK', 'headers' => [], 'body' => 'OK'],
        ]);

        $errors = [];
        $options = [
            'data_plane_url' => $url,
            'ssl' => false,
            'compress_request' => false,
            'flush_at' => 1,
            'flush_interval' => 1000,
            'max_blocking_retry_delay' => 5000,
            'max_elapsed_retry_time' => 120000,
            'retry_jitter_ratio' => 0,
            'error_handler' => static function (int $code, string $message) use (&$errors): void {
                $errors[] = [$code, $message];
            },
        ];

        $consumer = $this->createVirtualClockConsumer($consumerType, 'wk-cooldown-' . $consumerType, $options);

        self::assertFalse($consumer->track($this->sampleEvent('cool-1')));
        self::assertCount(1, $this->readRecordedRequests());
        self::assertSame([], $errors);
        self::assertSame(DeliveryOutcomeKind::RateLimited, $consumer->getLastDeliveryOutcome()?->kind);
        self::assertSame(60000, $consumer->getLastDeliveryOutcome()?->retryAfterMs);

        // Follow-up events during cooldown must not perform HTTP requests or consume attempts.
        $consumer->advanceClock(10000);
        self::assertFalse($consumer->track($this->sampleEvent('cool-2')));
        self::assertCount(1, $this->readRecordedRequests());
        self::assertSame([], $errors);
        self::assertSame(DeliveryOutcomeKind::RateLimited, $consumer->getLastDeliveryOutcome()?->kind);
        self::assertSame(0, $consumer->getLastDeliveryOutcome()?->attempts);

        // Advancing past the 60s cooldown flushes the deferred batch and the newly queued event.
        $consumer->advanceClock(51000);
        self::assertTrue($consumer->flush());

        $requests = $this->readRecordedRequests();
        self::assertCount(3, $requests);
        self::assertSame('1', $requests[1]['headers'][strtolower(RetryPolicy::HEADER_RETRY_ATTEMPT)] ?? null);
        self::assertSame('server-429', $requests[1]['headers'][strtolower(RetryPolicy::HEADER_RETRY_REASON)] ?? null);
        self::assertSame('61000', $requests[1]['headers'][strtolower(RetryPolicy::HEADER_SINCE_LAST_ATTEMPT)] ?? null);
        self::assertSame('61000', $requests[1]['headers'][strtolower(RetryPolicy::HEADER_SINCE_FIRST_ATTEMPT)] ?? null);

        $deferredBody = json_decode($requests[1]['body'], true, 512, JSON_THROW_ON_ERROR);
        $followUpBody = json_decode($requests[2]['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('cool-1', $deferredBody['batch'][0]['messageId']);
        self::assertSame('cool-2', $followUpBody['batch'][0]['messageId']);
    }

    /**
     * @dataProvider consumerProvider
     */
    public function testLargeRejectionExposesOnlyTheBodyPrefix(string $consumerType): void
    {
        $prefix = str_pad('key disabled: ', 65536, 'x');
        $url = $this->startFakeServer([
            ['status' => 401, 'reason' => 'Unauthorized', 'body' => $prefix . str_repeat('z', 8 * 1024 * 1024)],
            ['status' => 200, 'reason' => 'OK'],
        ]);
        $errors = [];
        $client = new Client('wk-large', [
            'compress_request' => false,
            'consumer' => $consumerType,
            'data_plane_url' => $url,
            'ssl' => false,
            'flush_at' => 1,
            'error_handler' => static function (int $code, string $message) use (&$errors): void {
                $errors[] = [$code, $message];
            },
        ]);

        memory_reset_peak_usage();
        $baseline = memory_get_usage();
        self::assertFalse($client->track(['userId' => 'u', 'event' => 'rejected']));
        $allocated = memory_get_peak_usage() - $baseline;
        self::assertLessThan(2 * 1024 * 1024, $allocated);
        self::assertCount(1, $errors);
        self::assertSame(401, $errors[0][0]);
        self::assertSame(65536, strlen($errors[0][1]));
        self::assertSame($prefix, $errors[0][1]);
        $outcome = $client->getLastDeliveryOutcome();
        self::assertSame(DeliveryOutcomeKind::Terminal, $outcome?->kind);
        self::assertSame('invalid-write-key', $outcome->reason);
        self::assertSame('Unauthorized', $outcome->statusText);
        self::assertSame($prefix, $outcome->serverMessage);

        self::assertTrue($client->track(['userId' => 'u', 'event' => 'next batch']));
        self::assertCount(2, $this->readRecordedRequests());
    }

    /**
     * @dataProvider consumerProvider
     */
    public function testChunked503PreservesHeadersWhenThePrefixEndsInsideUtf8(string $consumerType): void
    {
        $json = '{"padding":"' . str_repeat('x', 65535 - strlen('{"padding":"')) . '€","message":"suffix"}';
        $first = substr($json, 0, 100);
        $rest = substr($json, 100);
        $wire = dechex(strlen($first)) . " \t;test=1\r\n" . $first . "\r\n"
            . dechex(strlen($rest)) . "\r\n" . $rest . "\r\n0\r\n\r\n";
        $url = $this->startFakeServer([[
            'status' => 503,
            'reason' => 'Busy',
            'headers' => ['Transfer-Encoding' => 'chunked', 'Retry-After' => '2'],
            'body' => $wire,
        ]]);
        $errors = [];
        $client = new Client('wk-chunked', [
            'consumer' => $consumerType,
            'data_plane_url' => $url,
            'ssl' => false,
            'flush_at' => 1,
            'max_retries' => 0,
            'error_handler' => static function (int $code, string $message) use (&$errors): void {
                $errors[] = $message;
            },
        ]);
        self::assertFalse($client->track(['userId' => 'u', 'event' => 'unavailable']));
        self::assertCount(1, $errors);
        self::assertSame(substr($json, 0, 65536), $errors[0]);
        $outcome = $client->getLastDeliveryOutcome();
        self::assertSame('server-503', $outcome?->reason);
        self::assertSame(503, $outcome->statusCode);
        self::assertSame('Busy', $outcome->statusText);
        self::assertNull($outcome->serverMessage);
        self::assertSame(2000, $outcome->retryAfterMs);
    }

    /**
     * @dataProvider consumerProvider
     */
    public function testIncomplete503BodyPreservesServerMessageAndRetryAfter(string $consumerType): void
    {
        $url = $this->startFakeServer([[
            'status' => 503,
            'reason' => 'Service Unavailable',
            'headers' => ['Retry-After' => '2'],
            'body' => '{"message":"try again later"}',
            'truncatedContentLength' => 200,
            'closeAfterResponse' => true,
        ]]);
        $client = new Client('wk-503', [
            'consumer' => $consumerType,
            'data_plane_url' => $url,
            'ssl' => false,
            'flush_at' => 1,
            'max_retries' => 0,
        ]);
        self::assertFalse($client->track(['userId' => 'u', 'event' => 'unavailable']));
        $outcome = $client->getLastDeliveryOutcome();
        self::assertSame(DeliveryOutcomeKind::RetryExhausted, $outcome?->kind);
        self::assertSame('server-503', $outcome->reason);
        self::assertSame(503, $outcome->statusCode);
        self::assertSame(2000, $outcome->retryAfterMs);
        self::assertSame('Service Unavailable', $outcome->statusText);
        self::assertSame('try again later', $outcome->serverMessage);
    }

    /**
     * @dataProvider consumerProvider
     */
    public function testTruncatedBodyAfterHeadersPreservesStatusClassification(string $consumerType): void
    {
        $url = $this->startFakeServer([
            [
                'status' => 200,
                'reason' => 'OK',
                'headers' => [],
                'body' => 'truncated.',
                'truncatedContentLength' => 100,
                'closeAfterResponse' => true,
            ],
            [
                'status' => 401,
                'reason' => 'Unauthorized',
                'headers' => [],
                'body' => 'truncated.',
                'truncatedContentLength' => 100,
                'closeAfterResponse' => true,
            ],
        ]);

        Rudder::init('wk-trunc-' . $consumerType, [
            'consumer' => $consumerType,
            'data_plane_url' => $url,
            'ssl' => false,
            'compress_request' => false,
            'flush_at' => 1,
            'max_retries' => 3,
        ]);

        self::assertTrue(Rudder::track(['userId' => 'u-trunc', 'event' => 'Truncated 200']));
        self::assertSame(DeliveryOutcomeKind::Success, Rudder::getLastDeliveryOutcome()?->kind);

        self::assertFalse(Rudder::track(['userId' => 'u-trunc', 'event' => 'Truncated 401']));
        self::assertSame(DeliveryOutcomeKind::Terminal, Rudder::getLastDeliveryOutcome()?->kind);
        self::assertSame('invalid-write-key', Rudder::getLastDeliveryOutcome()?->reason);
        self::assertCount(2, $this->readRecordedRequests());
    }

    /**
     * @dataProvider consumerProvider
     */
    public function testStalledRequestBeforeHeadersStopsAtElapsedDeadline(string $consumerType): void
    {
        $url = $this->startFakeServer([
            [
                'status' => 200,
                'reason' => 'OK',
                'headers' => [],
                'body' => 'late',
                'delayMs' => 1500,
                'closeAfterResponse' => true,
            ],
            ['status' => 200, 'reason' => 'OK', 'headers' => [], 'body' => 'OK'],
        ]);

        $client = new Client('wk-stall-' . $consumerType, [
            'consumer' => $consumerType,
            'data_plane_url' => $url,
            'ssl' => false,
            'compress_request' => false,
            'flush_at' => 1,
            'max_retries' => 3,
            'max_elapsed_retry_time' => 200,
        ]);

        $start = microtime(true);
        self::assertFalse($client->track(['userId' => 'u-stall', 'event' => 'Stalled Event']));
        $elapsed = microtime(true) - $start;

        self::assertLessThan(1.2, $elapsed);
        $outcome = $client->getLastDeliveryOutcome();
        self::assertNotNull($outcome);
        self::assertSame(DeliveryOutcomeKind::RetryExhausted, $outcome->kind);
        self::assertSame('client-timeout', $outcome->reason);
        self::assertSame(1, $outcome->attempts);
        self::assertCount(1, $this->readRecordedRequests());
    }

    public function testLibCurlExcludesProxyConnect200WhenTunnelClosesDuringTls(): void
    {
        $proxyUrl = $this->startFakeServer([
            ['proxyConnectClose' => true],
            ['proxyConnectClose' => true],
        ]);

        $savedEnv = [
            'HTTPS_PROXY' => getenv('HTTPS_PROXY'),
            'https_proxy' => getenv('https_proxy'),
            'NO_PROXY' => getenv('NO_PROXY'),
            'no_proxy' => getenv('no_proxy'),
        ];

        putenv('HTTPS_PROXY=' . $proxyUrl);
        putenv('https_proxy=' . $proxyUrl);
        putenv('NO_PROXY=');
        putenv('no_proxy=');

        try {
            $errors = [];
            $client = new Client('wk-proxy-connect', [
                'consumer' => 'lib_curl',
                'data_plane_url' => 'https://dataplane.rudderstack.invalid',
                'ssl' => true,
                'compress_request' => false,
                'flush_at' => 1,
                'max_retries' => 1,
                'retry_base_delay' => 10,
                'retry_jitter_ratio' => 0,
                'error_handler' => static function (int $code, string $message) use (&$errors): void {
                    $errors[] = [$code, $message];
                },
            ]);

            self::assertFalse($client->track([
                'userId' => 'u-proxy',
                'event' => 'Proxied TLS Failure Event',
                'messageId' => 'msg-proxy-connect',
            ]));

            $outcome = $client->getLastDeliveryOutcome();
            self::assertNotNull($outcome);
            self::assertSame(DeliveryOutcomeKind::RetryExhausted, $outcome->kind);
            self::assertSame('client-network', $outcome->reason);
            self::assertNull($outcome->statusCode);
            self::assertSame(2, $outcome->attempts);

            $requests = $this->readRecordedRequests();
            self::assertCount(2, $requests);
            self::assertSame('CONNECT', $requests[0]['method']);
            self::assertSame('CONNECT', $requests[1]['method']);

            self::assertCount(2, $errors);
            self::assertSame(CURLE_SSL_CONNECT_ERROR, $errors[0][0]);
            self::assertSame(CURLE_SSL_CONNECT_ERROR, $errors[1][0]);
        } finally {
            foreach ($savedEnv as $name => $value) {
                if ($value === false) {
                    putenv($name);
                } else {
                    putenv($name . '=' . $value);
                }
            }
        }
    }

    /**
     * @dataProvider consumerProvider
     */
    public function testDribbledHeadersExceedingBudgetFailAndStalledBodyAfterHeadersPreservesStatus(
        string $consumerType
    ): void {
        $dribbleUrl = $this->startFakeServer([
            [
                'status' => 200,
                'reason' => 'OK',
                'headers' => [
                    'X-Step-One' => '1',
                    'X-Step-Two' => '2',
                    'X-Step-Three' => '3',
                ],
                'headerLineDelayMs' => 40,
                'body' => 'OK',
                'closeAfterResponse' => true,
            ],
        ]);

        // 5 delayed header lines * 40ms = ~200ms before headers finish, exceeding the 100ms budget.
        $clientSlowHeaders = new Client('wk-dribble-' . $consumerType, [
            'consumer' => $consumerType,
            'data_plane_url' => $dribbleUrl,
            'ssl' => false,
            'compress_request' => false,
            'flush_at' => 1,
            'max_retries' => 0,
            'max_elapsed_retry_time' => 100,
        ]);

        self::assertFalse($clientSlowHeaders->track([
            'userId' => 'u-dribble',
            'event' => 'Dribbled Headers Event',
            'messageId' => 'msg-dribble-' . $consumerType,
        ]));
        $slowOutcome = $clientSlowHeaders->getLastDeliveryOutcome();
        self::assertNotNull($slowOutcome);
        self::assertSame(DeliveryOutcomeKind::RetryExhausted, $slowOutcome->kind);
        self::assertSame('client-timeout', $slowOutcome->reason);
        self::assertSame(1, $slowOutcome->attempts);

        // Fresh server instance so single-threaded server.php is not still sleeping from step 1.
        $stalledBodyUrl = $this->startFakeServer([
            [
                'status' => 200,
                'reason' => 'OK',
                'headers' => ['X-Complete' => 'yes'],
                'body' => 'partial',
                'truncatedContentLength' => 200,
                'bodyStallMs' => 250,
                'closeAfterResponse' => true,
            ],
        ]);

        // Once 200 status + headers complete promptly, a body stall past the 100ms deadline keeps 200 Success.
        $clientStalledBody = new Client('wk-body-stall-' . $consumerType, [
            'consumer' => $consumerType,
            'data_plane_url' => $stalledBodyUrl,
            'ssl' => false,
            'compress_request' => false,
            'flush_at' => 1,
            'max_retries' => 0,
            'max_elapsed_retry_time' => 100,
        ]);

        $startBody = microtime(true);
        self::assertTrue($clientStalledBody->track([
            'userId' => 'u-body-stall',
            'event' => 'Stalled Body After Headers Event',
            'messageId' => 'msg-body-stall-' . $consumerType,
        ]));
        $elapsedBody = microtime(true) - $startBody;
        self::assertLessThan(0.22, $elapsedBody);
        self::assertSame(DeliveryOutcomeKind::Success, $clientStalledBody->getLastDeliveryOutcome()?->kind);
        self::assertSame(200, $clientStalledBody->getLastDeliveryOutcome()?->statusCode);
    }

    public function testSocketPeerClosingBeforeHeadersReportsFinalTransportErrorOnceWhenBudgetExhausted(): void
    {
        $url = $this->startFakeServer([
            ['closeBeforeHeaders' => true],
            ['closeBeforeHeaders' => true],
            ['closeBeforeHeaders' => true],
            ['closeBeforeHeaders' => true],
        ]);

        // Case 1: max_retries = 0 -> single attempt fails on read, error_handler receives exactly one call.
        $zeroRetryErrors = [];
        $clientZeroRetries = new Client('wk-sock-eof-0', [
            'consumer' => 'socket',
            'data_plane_url' => $url,
            'ssl' => false,
            'compress_request' => false,
            'flush_at' => 1,
            'max_retries' => 0,
            'error_handler' => static function (int $code, string $message) use (&$zeroRetryErrors): void {
                $zeroRetryErrors[] = [$code, $message];
            },
        ]);

        self::assertFalse($clientZeroRetries->track([
            'userId' => 'u-eof-0',
            'event' => 'Socket EOF Zero Retries',
            'messageId' => 'msg-eof-0',
        ]));
        $zeroOutcome = $clientZeroRetries->getLastDeliveryOutcome();
        self::assertNotNull($zeroOutcome);
        self::assertSame(DeliveryOutcomeKind::RetryExhausted, $zeroOutcome->kind);
        self::assertSame('client-network', $zeroOutcome->reason);
        self::assertSame(1, $zeroOutcome->attempts);
        self::assertSame([[13, 'Failed to read response headers from socket.']], $zeroRetryErrors);

        // Case 2: max_retries = 2 -> 3 attempts fail on read, error_handler still receives final transport error once.
        $multiRetryErrors = [];
        $clientMultiRetries = new Client('wk-sock-eof-2', [
            'consumer' => 'socket',
            'data_plane_url' => $url,
            'ssl' => false,
            'compress_request' => false,
            'flush_at' => 1,
            'max_retries' => 2,
            'retry_base_delay' => 10,
            'retry_jitter_ratio' => 0,
            'error_handler' => static function (int $code, string $message) use (&$multiRetryErrors): void {
                $multiRetryErrors[] = [$code, $message];
            },
        ]);

        self::assertFalse($clientMultiRetries->track([
            'userId' => 'u-eof-2',
            'event' => 'Socket EOF Multi Retries',
            'messageId' => 'msg-eof-2',
        ]));
        $multiOutcome = $clientMultiRetries->getLastDeliveryOutcome();
        self::assertNotNull($multiOutcome);
        self::assertSame(DeliveryOutcomeKind::RetryExhausted, $multiOutcome->kind);
        self::assertSame('client-network', $multiOutcome->reason);
        self::assertSame(3, $multiOutcome->attempts);
        self::assertSame([[13, 'Failed to read response headers from socket.']], $multiRetryErrors);
        self::assertCount(4, $this->readRecordedRequests());
    }

    public function testSendBatchFromFilePreservesUndeliveredRecordsOnDeferral(): void
    {
        $workDir = sys_get_temp_dir() . '/rudder-php-filesender-' . bin2hex(random_bytes(6));
        mkdir($workDir, 0777, true);
        $logPath = $workDir . '/analytics.log';

        try {
            // Case 1: 503 with Retry-After: 6 defers as RetryableLater; input file & permissions stay preserved.
            $url = $this->startFakeServer([
                [
                    'status' => 503,
                    'reason' => 'Service Unavailable',
                    'headers' => ['Retry-After' => '6'],
                    'body' => 'unavailable',
                ],
                ['status' => 200, 'reason' => 'OK', 'headers' => [], 'body' => 'OK'],
            ]);

            $fileWriter = new Client('wk-file-503', [
                'consumer' => 'file',
                'filename' => $logPath,
                'filepermissions' => 0600,
            ]);
            self::assertTrue($fileWriter->track([
                'userId' => 'u-file-1',
                'event' => 'Deferred File Event',
                'messageId' => 'msg-file-503',
            ]));
            $fileWriter->__destruct();

            $script = __DIR__ . '/../examples/SendBatchFromFile.php';
            $cmd = sprintf(
                '%s --define date.timezone=UTC %s --secret %s --compress_request false --ssl false'
                . ' --data_plane_url %s --file %s',
                escapeshellarg(PHP_BINARY),
                escapeshellarg($script),
                escapeshellarg('wk-file-503'),
                escapeshellarg($url),
                escapeshellarg($logPath)
            );

            $out1 = [];
            $exit1 = 0;
            exec($cmd . ' 2>/dev/null', $out1, $exit1);

            self::assertSame(1, $exit1);
            self::assertSame('sent 0 from 1 requests successfully', trim($out1[0] ?? ''));
            self::assertFileExists($logPath);
            self::assertSame(0600, fileperms($logPath) & 0777);
            self::assertSame([$logPath], glob($workDir . '/*.log') ?: []);
            self::assertCount(1, $this->readRecordedRequests());

            // Second run succeeds against 200 OK with the preserved messageId and removes the log file.
            $out2 = [];
            $exit2 = 0;
            exec($cmd . ' 2>/dev/null', $out2, $exit2);

            self::assertSame(0, $exit2);
            self::assertSame('sent 1 from 1 requests successfully', trim($out2[0] ?? ''));
            self::assertFileDoesNotExist($logPath);
            self::assertSame([], glob($workDir . '/*.log') ?: []);

            $requests = $this->readRecordedRequests();
            self::assertCount(2, $requests);
            $sentFirst = json_decode($requests[0]['body'], true, 512, JSON_THROW_ON_ERROR);
            $sentSecond = json_decode($requests[1]['body'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('msg-file-503', $sentFirst['batch'][0]['messageId']);
            self::assertSame('msg-file-503', $sentSecond['batch'][0]['messageId']);

            // Case 2: Partial delivery + RateLimited deferral + concurrent writer append to $logPath.
            $concurrentEventJson = json_encode([
                'userId' => 'u-concurrent',
                'event' => 'Concurrent Event',
                'messageId' => 'msg-concurrent-4',
                'timestamp' => date('c'),
                'type' => 'track',
            ], JSON_THROW_ON_ERROR);

            $partialUrl = $this->startFakeServer([
                ['status' => 200, 'reason' => 'OK', 'headers' => [], 'body' => 'OK'],
                [
                    'status' => 429,
                    'reason' => 'Too Many Requests',
                    'headers' => ['Retry-After' => '6'],
                    'body' => 'rate limited',
                    'appendLineToFile' => [
                        'path' => $logPath,
                        'line' => $concurrentEventJson,
                    ],
                ],
                ['status' => 200, 'reason' => 'OK', 'headers' => [], 'body' => 'OK'],
                ['status' => 200, 'reason' => 'OK', 'headers' => [], 'body' => 'OK'],
                ['status' => 200, 'reason' => 'OK', 'headers' => [], 'body' => 'OK'],
            ]);

            $partialWriter = new Client('wk-file-partial', [
                'consumer' => 'file',
                'filename' => $logPath,
            ]);
            foreach (['msg-part-1', 'msg-part-2', 'msg-part-3'] as $mid) {
                self::assertTrue($partialWriter->track([
                    'userId' => 'u-part',
                    'event' => 'Partial ' . $mid,
                    'messageId' => $mid,
                ]));
            }
            $partialWriter->__destruct();

            $partialCmd = sprintf(
                '%s --define date.timezone=UTC %s --secret %s --compress_request false --ssl false'
                . ' --flush_at 1 --data_plane_url %s --file %s',
                escapeshellarg(PHP_BINARY),
                escapeshellarg($script),
                escapeshellarg('wk-file-partial'),
                escapeshellarg($partialUrl),
                escapeshellarg($logPath)
            );

            $outPartial1 = [];
            $exitPartial1 = 0;
            exec($partialCmd . ' 2>/dev/null', $outPartial1, $exitPartial1);

            self::assertSame(1, $exitPartial1);
            self::assertSame('sent 1 from 3 requests successfully', trim($outPartial1[0] ?? ''));
            self::assertFileExists($logPath);

            $remainingLines = file($logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            self::assertIsArray($remainingLines);
            $remainingIds = array_map(
                static fn (string $line): string => (string)(json_decode($line, true)['messageId'] ?? ''),
                $remainingLines
            );
            self::assertSame(['msg-concurrent-4', 'msg-part-2', 'msg-part-3'], $remainingIds);

            $outPartial2 = [];
            $exitPartial2 = 0;
            exec($partialCmd . ' 2>/dev/null', $outPartial2, $exitPartial2);

            self::assertSame(0, $exitPartial2);
            self::assertSame('sent 3 from 3 requests successfully', trim($outPartial2[0] ?? ''));
            self::assertFileDoesNotExist($logPath);
        } finally {
            foreach (glob($workDir . '/*') ?: [] as $leftover) {
                @unlink($leftover);
            }
            @rmdir($workDir);
        }
    }

    /**
     * @return array<string,array{0:array<int,array<string,mixed>>,1:array<int,string>}>
     */
    public static function fileSenderFailureProvider(): array
    {
        return [
            'terminal 401' => [
                [['status' => 401, 'reason' => 'Unauthorized', 'headers' => [], 'body' => 'invalid write key']],
                [],
            ],
            'retries exhausted on 503' => [
                [
                    ['status' => 503, 'reason' => 'Service Unavailable', 'headers' => [], 'body' => 'unavailable'],
                    ['status' => 503, 'reason' => 'Service Unavailable', 'headers' => [], 'body' => 'unavailable'],
                ],
                ['--max_retries', '1'],
            ],
        ];
    }

    /**
     * @dataProvider fileSenderFailureProvider
     * @param array<int,array<string,mixed>> $steps
     * @param array<int,string> $extraArgs
     */
    public function testSendBatchFromFileKeepsRecordsThatWereNotAcknowledged(array $steps, array $extraArgs): void
    {
        $workDir = $this->createFileSenderWorkDir();
        $logPath = $workDir . '/analytics.log';

        try {
            $url = $this->startFakeServer($steps);
            $line = $this->fileSenderLine('msg-unacked-1');
            file_put_contents($logPath, $line . "\n");

            [$exit, $out] = $this->runFileSender($url, $logPath, $extraArgs);

            self::assertSame(1, $exit);
            self::assertSame('sent 0 from 1 requests successfully', trim($out[0] ?? ''));
            self::assertSame([$line], file($logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
            self::assertSame([$logPath], glob($workDir . '/*.log') ?: []);
            self::assertCount(count($steps), $this->readRecordedRequests());
        } finally {
            $this->removeFileSenderWorkDir($workDir);
        }
    }

    public function testSendBatchFromFileCountsRecoveredRetryAsSuccess(): void
    {
        $workDir = $this->createFileSenderWorkDir();
        $logPath = $workDir . '/analytics.log';

        try {
            $url = $this->startFakeServer([
                ['closeBeforeHeaders' => true],
                ['status' => 200, 'reason' => 'OK', 'headers' => [], 'body' => 'OK'],
            ]);
            file_put_contents($logPath, $this->fileSenderLine('msg-recovered-1') . "\n");

            [$exit, $out] = $this->runFileSender($url, $logPath);

            self::assertSame(0, $exit);
            self::assertSame('sent 1 from 1 requests successfully', trim($out[0] ?? ''));
            self::assertFileDoesNotExist($logPath);
            self::assertSame([], glob($workDir . '/*') ?: []);
            self::assertCount(2, $this->readRecordedRequests());
        } finally {
            $this->removeFileSenderWorkDir($workDir);
        }
    }

    public function testSendBatchFromFileKeepsUnparsableRecordsAndFails(): void
    {
        $workDir = $this->createFileSenderWorkDir();
        $logPath = $workDir . '/analytics.log';

        try {
            $url = $this->startFakeServer([
                ['status' => 200, 'reason' => 'OK', 'headers' => [], 'body' => 'OK'],
            ]);
            $validLine = $this->fileSenderLine('msg-valid-1');
            $truncatedLine = substr($this->fileSenderLine('msg-truncated-2'), 0, 40);
            file_put_contents($logPath, $validLine . "\n" . $truncatedLine . "\n");

            [$exit, $out] = $this->runFileSender($url, $logPath);

            self::assertSame(1, $exit);
            self::assertSame('sent 1 from 1 requests successfully', trim($out[0] ?? ''));
            self::assertFileDoesNotExist($logPath);
            self::assertSame(
                [$truncatedLine],
                file($logPath . '.rejected', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
            );
            self::assertSame([], glob($workDir . '/*.log') ?: []);
            $requests = $this->readRecordedRequests();
            self::assertCount(1, $requests);
            $sent = json_decode($requests[0]['body'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(['msg-valid-1'], array_column($sent['batch'], 'messageId'));
        } finally {
            $this->removeFileSenderWorkDir($workDir);
        }
    }

    public function testSendBatchFromFileKeepsUnreadableInputAndFails(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('File permissions do not block reads for the root user.');
        }

        $workDir = $this->createFileSenderWorkDir();
        $logPath = $workDir . '/analytics.log';

        try {
            $url = $this->startFakeServer([]);
            file_put_contents($logPath, $this->fileSenderLine('msg-unreadable-1') . "\n");
            chmod($logPath, 0000);

            [$exit, $out] = $this->runFileSender($url, $logPath);

            self::assertSame(1, $exit);
            self::assertSame([], $out);
            $kept = glob($workDir . '/analytics-*.log') ?: [];
            self::assertCount(1, $kept);
            chmod($kept[0], 0600);
            self::assertSame(
                [$this->fileSenderLine('msg-unreadable-1')],
                file($kept[0], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
            );
            self::assertCount(0, $this->readRecordedRequests());
        } finally {
            foreach (glob($workDir . '/*') ?: [] as $leftover) {
                @chmod($leftover, 0600);
            }
            $this->removeFileSenderWorkDir($workDir);
        }
    }

    /**
     * @return array<string,array{0:bool,1:array<string,mixed>,2:int,3:bool}>
     */
    public static function forkCurlDeliveryCountProvider(): array
    {
        $ok = ['status' => 200, 'reason' => 'OK', 'headers' => [], 'body' => 'OK'];

        return [
            'foreground 200' => [true, $ok, 1, true],
            'foreground 401' => [
                true,
                ['status' => 401, 'reason' => 'Unauthorized', 'headers' => [], 'body' => 'no'],
                0,
                false,
            ],
            'foreground 302' => [
                true,
                ['status' => 302, 'reason' => 'Found', 'headers' => ['Location' => '/elsewhere'], 'body' => ''],
                0,
                false,
            ],
            'background 200' => [false, $ok, 0, true],
        ];
    }

    /**
     * @dataProvider forkCurlDeliveryCountProvider
     * @param array<string,mixed> $step
     */
    public function testForkCurlCountsOnlyConfirmedDeliveries(
        bool $debug,
        array $step,
        int $expectedCount,
        bool $expectedFlushResult
    ): void {
        $url = $this->startFakeServer([$step]);
        $errors = [];
        $consumer = new \Rudder\Consumer\ForkCurl('wk-fork-count', [
            'compress_request' => false,
            'ssl' => false,
            'debug' => $debug,
            'data_plane_url' => $url,
            'error_handler' => static function (int $code, string $message) use (&$errors): void {
                $errors[] = $code;
            },
        ]);

        $sent = $consumer->flushBatch([$this->sampleEvent('msg-fork-count')]);

        self::assertSame($expectedFlushResult, $sent);
        self::assertSame($expectedCount, $consumer->getDeliveredItemCount());
        if (!$expectedFlushResult) {
            self::assertNotSame([], $errors);
        }
    }

    private function createFileSenderWorkDir(): string
    {
        $workDir = sys_get_temp_dir() . '/rudder-php-filesender-' . bin2hex(random_bytes(6));
        mkdir($workDir, 0777, true);

        return $workDir;
    }

    private function removeFileSenderWorkDir(string $workDir): void
    {
        foreach (glob($workDir . '/*') ?: [] as $leftover) {
            @unlink($leftover);
        }
        @rmdir($workDir);
    }

    private function fileSenderLine(string $messageId): string
    {
        return json_encode([
            'userId' => 'u-file',
            'event' => 'File Event ' . $messageId,
            'messageId' => $messageId,
            'timestamp' => '2026-01-01T00:00:00+00:00',
            'type' => 'track',
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<int,string> $extraArgs
     * @return array{0:int,1:array<int,string>}
     */
    private function runFileSender(string $url, string $logPath, array $extraArgs = []): array
    {
        $cmd = sprintf(
            '%s --define date.timezone=UTC %s --secret %s --compress_request false --ssl false'
            . ' --data_plane_url %s --file %s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(__DIR__ . '/../examples/SendBatchFromFile.php'),
            escapeshellarg('wk-file-sender'),
            escapeshellarg($url),
            escapeshellarg($logPath)
        );
        foreach ($extraArgs as $arg) {
            $cmd .= ' ' . escapeshellarg($arg);
        }

        $out = [];
        $exit = 0;
        exec($cmd . ' 2>/dev/null', $out, $exit);

        return [$exit, $out];
    }

    /**
     * @param array<string,mixed> $options
     * @return LibCurl|Socket
     */
    private function createVirtualClockConsumer(string $consumerType, string $secret, array $options): QueueConsumer
    {
        if ($consumerType === 'socket') {
            return new class ($secret, $options) extends Socket {
                private int $clockMs = 1_000_000;

                public function advanceClock(int $deltaMs): void
                {
                    $this->clockMs += $deltaMs;
                }

                protected function monotonicTimeMs(): int
                {
                    return $this->clockMs;
                }

                protected function sleepMicroseconds(int $microseconds): void
                {
                    if ($microseconds > 0) {
                        $this->clockMs += (int)round($microseconds / 1000);
                    }
                }
            };
        }

        return new class ($secret, $options) extends LibCurl {
            private int $clockMs = 1_000_000;

            public function advanceClock(int $deltaMs): void
            {
                $this->clockMs += $deltaMs;
            }

            protected function monotonicTimeMs(): int
            {
                return $this->clockMs;
            }

            protected function sleepMicroseconds(int $microseconds): void
            {
                if ($microseconds > 0) {
                    $this->clockMs += (int)round($microseconds / 1000);
                }
            }
        };
    }

    /**
     * @return array<string,mixed>
     */
    private function sampleEvent(string $messageId): array
    {
        return [
            'type' => 'track',
            'userId' => 'cooldown-user',
            'event' => 'Cooldown Event',
            'properties' => (object)[],
            'timestamp' => date('c'),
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

    /**
     * @param array<int,array<string,mixed>> $steps
     */
    private function startFakeServer(array $steps): string
    {
        $this->stopFakeServer();
        $dir = sys_get_temp_dir() . '/rudder-php-fake-' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        $this->tempDir = $dir;

        file_put_contents($dir . '/steps.json', json_encode($steps, JSON_THROW_ON_ERROR));
        file_put_contents($dir . '/requests.jsonl', '');

        $serverScript = <<<'PHP'
<?php
$dir = $argv[1];
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, $errstr . "\n");
    exit(1);
}
$name = stream_socket_get_name($server, false);
file_put_contents($dir . '/addr.tmp', $name);
rename($dir . '/addr.tmp', $dir . '/addr.txt');
$steps = json_decode(file_get_contents($dir . '/steps.json'), true);

while (!file_exists($dir . '/stop')) {
    $read = [$server];
    $write = null;
    $except = null;
    $changed = @stream_select($read, $write, $except, 0, 50000);
    if ($changed === false || $changed === 0) {
        continue;
    }
    $conn = @stream_socket_accept($server, 0);
    if (!is_resource($conn)) {
        continue;
    }
    stream_set_timeout($conn, 5);
    while (!feof($conn) && !file_exists($dir . '/stop')) {
        $requestLine = @fgets($conn, 8192);
        if ($requestLine === false || trim($requestLine) === '') {
            break;
        }
        $parts = explode(' ', trim($requestLine), 3);
        $method = $parts[0] ?? '';
        $uri = $parts[1] ?? '';
        $headers = [];
        while (($line = @fgets($conn, 8192)) !== false) {
            if (rtrim($line, "\r\n") === '') {
                break;
            }
            $hp = explode(':', $line, 2);
            if (count($hp) === 2) {
                $headers[strtolower(trim($hp[0]))] = trim($hp[1]);
            }
        }
        $contentLength = (int)($headers['content-length'] ?? 0);
        $body = '';
        while (strlen($body) < $contentLength && !feof($conn)) {
            $chunk = @fread($conn, $contentLength - strlen($body));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $body .= $chunk;
        }
        file_put_contents(
            $dir . '/requests.jsonl',
            json_encode(['method' => $method, 'uri' => $uri, 'headers' => $headers, 'body' => $body]) . "\n",
            FILE_APPEND
        );
        $step = array_shift($steps) ?? ['status' => 200, 'reason' => 'OK', 'headers' => [], 'body' => 'OK'];
        if (!empty($step['appendLineToFile']) && is_array($step['appendLineToFile'])) {
            file_put_contents(
                (string)$step['appendLineToFile']['path'],
                (string)$step['appendLineToFile']['line'] . "\n",
                FILE_APPEND | LOCK_EX
            );
        }
        if (!empty($step['proxyConnectClose'])) {
            @fwrite($conn, "HTTP/1.1 200 Connection established\r\nProxy-Agent: rudder-fake-proxy\r\n\r\n");
            @fflush($conn);
            usleep(20000);
            break;
        }
        if (!empty($step['closeBeforeHeaders'])) {
            break;
        }
        $delayMs = (int)($step['delayMs'] ?? 0);
        if ($delayMs > 0) {
            usleep($delayMs * 1000);
        }
        $status = (int)($step['status'] ?? 200);
        $reason = (string)($step['reason'] ?? 'OK');
        $respBody = (string)($step['body'] ?? '');
        $announcedLen = $step['truncatedContentLength'] ?? strlen($respBody);
        $closeAfter = (bool)($step['closeAfterResponse'] ?? false)
            || strtolower($headers['connection'] ?? '') === 'close';
        $headerLineDelayMs = (int)($step['headerLineDelayMs'] ?? 0);
        $bodyStallMs = (int)($step['bodyStallMs'] ?? 0);
        $headerLines = ["HTTP/1.1 {$status} {$reason}\r\n"];
        foreach (($step['headers'] ?? []) as $hn => $hv) {
            $headerLines[] = "{$hn}: {$hv}\r\n";
        }
        if (!isset($step['headers']['Transfer-Encoding'])) {
            $headerLines[] = "Content-Length: {$announcedLen}\r\n";
        }
        if ($closeAfter) {
            $headerLines[] = "Connection: close\r\n";
        }
        $headerLines[] = "\r\n";
        if ($headerLineDelayMs > 0) {
            foreach ($headerLines as $idx => $hLine) {
                if ($idx > 0) {
                    usleep($headerLineDelayMs * 1000);
                }
                @fwrite($conn, $hLine);
                @fflush($conn);
            }
            @fwrite($conn, $respBody);
            @fflush($conn);
        } else {
            $raw = implode('', $headerLines) . $respBody;
            @fwrite($conn, $raw);
            @fflush($conn);
        }
        if ($bodyStallMs > 0) {
            usleep($bodyStallMs * 1000);
        }
        if ($closeAfter) {
            break;
        }
    }
    @fclose($conn);
}
@fclose($server);
PHP;
        file_put_contents($dir . '/server.php', $serverScript);

        $pipes = [];
        $this->serverProcess = proc_open(
            [PHP_BINARY, $dir . '/server.php', $dir],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($this->serverProcess);
        $this->serverPipes = $pipes;

        $deadline = microtime(true) + 3.0;
        while (!file_exists($dir . '/addr.txt') && microtime(true) < $deadline) {
            usleep(10000);
        }

        if (!file_exists($dir . '/addr.txt')) {
            throw new RuntimeException('Fake HTTP server failed to bind.');
        }

        return 'http://' . trim((string)file_get_contents($dir . '/addr.txt'));
    }

    private function stopFakeServer(): void
    {
        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            @file_put_contents($this->tempDir . '/stop', '1');
        }

        if (is_resource($this->serverProcess)) {
            @proc_terminate($this->serverProcess);
            @proc_close($this->serverProcess);
            $this->serverProcess = null;
        }

        foreach ($this->serverPipes as $pipe) {
            if (is_resource($pipe)) {
                @fclose($pipe);
            }
        }
        $this->serverPipes = [];

        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            $files = glob($this->tempDir . '/*') ?: [];
            foreach ($files as $file) {
                @unlink($file);
            }
            @rmdir($this->tempDir);
            $this->tempDir = '';
        }
    }

    /**
     * @return array<int,array{method:string,uri:string,headers:array<string,string>,body:string}>
     */
    private function readRecordedRequests(): array
    {
        $lines = file($this->tempDir . '/requests.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return [];
        }

        return array_map(
            static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            $lines
        );
    }
}
