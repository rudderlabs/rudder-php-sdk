<?php

declare(strict_types=1);

namespace Rudder\Test;

use donatj\MockWebServer\MockWebServer;
use donatj\MockWebServer\Response;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionProperty;
use Rudder\Client;
use Rudder\Consumer\ForkCurl;
use Rudder\Consumer\QueueConsumer;
use Rudder\DeliveryOutcomeKind;
use SplFileInfo;

class QueueConsumerSizeOptionsTest extends TestCase
{
    public function testDefaultsMatchDocumentedValues(): void
    {
        $consumer = $this->createConsumer(['flush_at' => 10]);

        self::assertSame(32000, $this->readProtectedInt($consumer, 'max_item_size_bytes'));
        self::assertSame(33554432, $this->readProtectedInt($consumer, 'max_queue_size_bytes'));

        self::assertTrue($consumer->track([
            'userId' => 'user-1',
            'event' => 'Small Event',
            'properties' => ['payload' => str_repeat('a', 100)],
        ]));

        [$accepted, $log] = $this->captureErrorLog(
            static fn (): bool => $consumer->track([
                'userId' => 'user-1',
                'event' => 'Oversized Default Event',
                'properties' => ['payload' => str_repeat('a', 32000)],
            ])
        );

        self::assertFalse($accepted);
        self::assertStringContainsString('Item size is larger than 32000 bytes', $log);
    }

    public function testCustomMaxItemSizeBytesAllowsItemsLargerThanDefault(): void
    {
        $consumer = $this->createConsumer([
            'flush_at' => 1,
            'max_item_size_bytes' => 64000,
        ]);

        $accepted = $consumer->track([
            'userId' => 'user-1',
            'event' => 'Large Allowed Event',
            'properties' => ['payload' => str_repeat('a', 40000)],
        ]);

        self::assertTrue($accepted);
        self::assertCount(1, $consumer->flushedBatches);
        self::assertCount(1, $consumer->flushedBatches[0]);
    }

    public function testCustomMaxItemSizeBytesRejectsItemsAtOrAboveLimit(): void
    {
        $consumer = $this->createConsumer([
            'flush_at' => 10,
            'max_item_size_bytes' => 200,
        ]);

        $smallItem = [
            'userId' => 'user-1',
            'event' => 'Small',
        ];
        $largeItem = [
            'userId' => 'user-1',
            'event' => 'Too Large',
            'properties' => ['payload' => str_repeat('x', 200)],
        ];

        self::assertTrue($consumer->track($smallItem));

        [$accepted, $log] = $this->captureErrorLog(
            static fn (): bool => $consumer->track($largeItem)
        );

        self::assertFalse($accepted);
        self::assertStringContainsString('Item size is larger than 200 bytes', $log);

        self::assertTrue($consumer->flush());
        self::assertCount(1, $consumer->flushedBatches);
        self::assertSame([$smallItem], $consumer->flushedBatches[0]);
    }

    public function testItemExceedingMaxBatchSizeBytesIsRejectedBeforeEnqueue(): void
    {
        $consumer = $this->createConsumer([
            'flush_at' => 10,
            'max_item_size_bytes' => 640000,
        ]);

        $validItem = [
            'userId' => 'user-1',
            'event' => 'Valid Queued Event',
        ];
        $oversizedForBatchItem = [
            'userId' => 'user-1',
            'event' => 'Oversized For Batch',
            'properties' => ['payload' => str_repeat('a', 600000)],
        ];

        self::assertTrue($consumer->track($validItem));

        [$accepted, $log] = $this->captureErrorLog(
            static fn (): bool => $consumer->track($oversizedForBatchItem)
        );

        self::assertFalse($accepted);
        self::assertStringContainsString('Item size exceeds max batch size of 512000 bytes', $log);

        self::assertTrue($consumer->flush());
        self::assertCount(1, $consumer->flushedBatches);
        self::assertSame([$validItem], $consumer->flushedBatches[0]);
    }

    public function testFlushSplitsAcceptedLargerItemsIntoDeliverableBatches(): void
    {
        $consumer = $this->createConsumer([
            'flush_at' => 10,
            'max_item_size_bytes' => 300000,
        ]);

        $firstItem = [
            'userId' => 'user-1',
            'event' => 'Large Event 1',
            'properties' => ['payload' => str_repeat('a', 260000)],
        ];
        $secondItem = [
            'userId' => 'user-1',
            'event' => 'Large Event 2',
            'properties' => ['payload' => str_repeat('b', 260000)],
        ];

        self::assertTrue($consumer->track($firstItem));
        self::assertTrue($consumer->track($secondItem));
        self::assertTrue($consumer->flush());
        self::assertCount(2, $consumer->flushedBatches);
        self::assertSame([$firstItem], $consumer->flushedBatches[0]);
        self::assertSame([$secondItem], $consumer->flushedBatches[1]);
    }

    public function testCustomMaxQueueSizeBytesEnforcesQueueCap(): void
    {
        $item = [
            'userId' => 'user-1',
            'event' => 'Queued Event',
            'properties' => ['payload' => str_repeat('q', 150)],
        ];
        $singleItemQueueSize = strlen(serialize([$item]));
        $twoItemQueueSize = strlen(serialize([$item, $item]));

        $consumer = $this->createConsumer([
            'flush_at' => 10,
            'max_queue_size_bytes' => $twoItemQueueSize,
        ]);

        self::assertGreaterThan($singleItemQueueSize, $twoItemQueueSize);
        self::assertTrue($consumer->track($item));

        [$accepted, $log] = $this->captureErrorLog(
            static fn (): bool => $consumer->track($item)
        );

        self::assertFalse($accepted);
        self::assertStringContainsString(
            'Queue size is larger than ' . $twoItemQueueSize . ' bytes',
            $log
        );

        self::assertTrue($consumer->flush());
        self::assertCount(1, $consumer->flushedBatches);
        self::assertCount(1, $consumer->flushedBatches[0]);

        self::assertTrue($consumer->track($item));
    }

    public function testFirstItemExceedingMaxQueueSizeBytesIsRejectedWithFlushAtOne(): void
    {
        $item = [
            'userId' => 'user-1',
            'event' => 'Oversized First Event',
            'properties' => ['payload' => str_repeat('q', 200)],
        ];
        $singleItemQueueSize = strlen(serialize([$item]));

        $consumer = $this->createConsumer([
            'flush_at' => 1,
            'max_queue_size_bytes' => $singleItemQueueSize,
        ]);

        [$accepted, $log] = $this->captureErrorLog(
            static fn (): bool => $consumer->track($item)
        );

        self::assertFalse($accepted);
        self::assertStringContainsString(
            'Queue size is larger than ' . $singleItemQueueSize . ' bytes',
            $log
        );
        self::assertCount(0, $consumer->flushedBatches);
    }

    public function testHigherMaxQueueSizeBytesPermitsAdditionalItems(): void
    {
        $item = [
            'userId' => 'user-1',
            'event' => 'Queued Event',
            'properties' => ['payload' => str_repeat('q', 150)],
        ];
        $singleItemQueueSize = strlen(serialize([$item]));

        $consumer = $this->createConsumer([
            'flush_at' => 10,
            'max_queue_size_bytes' => $singleItemQueueSize * 3,
        ]);

        self::assertTrue($consumer->track($item));
        self::assertTrue($consumer->track($item));
        self::assertTrue($consumer->flush());
        self::assertCount(1, $consumer->flushedBatches);
        self::assertCount(2, $consumer->flushedBatches[0]);
    }

    public function testNumericStringSizeOptionsAreParsed(): void
    {
        $consumer = $this->createConsumer([
            'max_item_size_bytes' => '64000',
            'max_queue_size_bytes' => '1048576',
        ]);

        self::assertSame(64000, $this->readProtectedInt($consumer, 'max_item_size_bytes'));
        self::assertSame(1048576, $this->readProtectedInt($consumer, 'max_queue_size_bytes'));
    }

    /**
     * @dataProvider invalidSizeOptionProvider
     * @param mixed $invalidValue
     */
    public function testInvalidSizeOptionsFallBackToDefaults($invalidValue): void
    {
        [$consumer, $log] = $this->captureErrorLog(
            fn (): QueueConsumer => $this->createConsumer([
                'max_item_size_bytes' => $invalidValue,
                'max_queue_size_bytes' => $invalidValue,
            ])
        );

        self::assertSame(32000, $this->readProtectedInt($consumer, 'max_item_size_bytes'));
        self::assertSame(33554432, $this->readProtectedInt($consumer, 'max_queue_size_bytes'));
        self::assertStringContainsString('Max queue size in bytes must be a positive integer', $log);
        self::assertStringContainsString('Max item size in bytes must be a positive integer', $log);
    }

    /**
     * @return array<string,array{0:mixed}>
     */
    public static function invalidSizeOptionProvider(): array
    {
        return [
            'zero' => [0],
            'negative int' => [-10],
            'zero string' => ['0'],
            'negative string' => ['-5'],
            'non-numeric string' => ['invalid'],
            'float' => [12.5],
            'true bool' => [true],
            'false bool' => [false],
            'array' => [[]],
        ];
    }

    public function testClientForwardsSizeOptionsToConsumer(): void
    {
        $client = new Client('secret', [
            'data_plane_url' => 'https://dataplane.test',
            'max_item_size_bytes' => 64000,
            'max_queue_size_bytes' => 1048576,
        ]);

        $consumer = $client->getConsumer();
        self::assertInstanceOf(QueueConsumer::class, $consumer);
        self::assertSame(64000, $this->readProtectedInt($consumer, 'max_item_size_bytes'));
        self::assertSame(1048576, $this->readProtectedInt($consumer, 'max_queue_size_bytes'));
    }

    public function testMultibyteUtf8QueueByteCountsUseRawBytesAndHandleInvalidUtf8(): void
    {
        // 50 four-byte UTF-8 rocket emojis = 200 raw UTF-8 bytes in serialize(), not 50 characters.
        $emojiPayload = str_repeat("\xF0\x9F\x9A\x80", 50);
        $item = [
            'userId' => 'user-utf8',
            'event' => 'UTF-8 Rocket Event',
            'properties' => ['emoji' => $emojiPayload],
        ];
        $exactSerializedBytes = strlen(serialize([$item]));

        $rejectingConsumer = $this->createConsumer([
            'flush_at' => 10,
            'max_queue_size_bytes' => $exactSerializedBytes,
        ]);
        [$acceptedAtExactCap, $rejectLog] = $this->captureErrorLog(
            static fn (): bool => $rejectingConsumer->track($item)
        );
        self::assertFalse($acceptedAtExactCap);
        self::assertStringContainsString(
            'Queue size is larger than ' . $exactSerializedBytes . ' bytes',
            $rejectLog
        );

        $acceptingConsumer = $this->createConsumer([
            'flush_at' => 10,
            'max_queue_size_bytes' => $exactSerializedBytes + 1,
        ]);
        self::assertTrue($acceptingConsumer->track($item));
        self::assertTrue($acceptingConsumer->flush());
        self::assertCount(1, $acceptingConsumer->flushedBatches);

        // Invalid UTF-8 bytes cause json_encode() to return false; enqueue must reject without TypeError.
        [$invalidAccepted, $invalidLog] = $this->captureErrorLog(
            static fn (): bool => $acceptingConsumer->track([
                'userId' => 'user-bad-utf8',
                'event' => "Broken \xB1\x31 UTF-8",
            ])
        );
        self::assertFalse($invalidAccepted);
        self::assertStringContainsString('Failed to encode item payload', $invalidLog);
    }

    public function testProductionSourcesDoNotCallMbstringFunctions(): void
    {
        $paths = [
            __DIR__ . '/../lib',
            __DIR__ . '/../bin',
        ];
        $violations = [];

        foreach ($paths as $targetPath) {
            if (is_file($targetPath)) {
                $files = [new SplFileInfo($targetPath)];
            } else {
                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($targetPath)
                );
                $files = [];
                foreach ($iterator as $entry) {
                    if (
                        $entry instanceof SplFileInfo
                        && $entry->isFile()
                        && ($entry->getExtension() === 'php' || basename($targetPath) === 'bin')
                    ) {
                        $files[] = $entry;
                    }
                }
            }

            foreach ($files as $file) {
                $source = file_get_contents($file->getPathname());
                self::assertNotFalse($source);
                $tokens = token_get_all($source);
                foreach ($tokens as $token) {
                    if (is_array($token) && $token[0] === T_STRING && preg_match('/^mb_/i', $token[1]) === 1) {
                        $violations[] = sprintf('%s:%d (%s)', $file->getFilename(), $token[2], $token[1]);
                    }
                }
            }
        }

        self::assertSame([], $violations, 'Runtime PHP files must not depend on ext-mbstring functions.');
    }

    public function testMaxQueueSizeEnforcesExactBoundaryAndReportsQueueFullDrops(): void
    {
        $errors = [];
        $consumer = $this->createConsumer([
            'flush_at' => 10,
            'max_queue_size' => 2,
            'error_handler' => static function (int $code, string $message) use (&$errors): void {
                $errors[] = ['code' => $code, 'message' => $message];
            },
        ]);

        $first = ['userId' => 'user-1', 'event' => 'First'];
        $second = ['userId' => 'user-1', 'event' => 'Second'];
        $third = ['userId' => 'user-1', 'event' => 'Third'];

        self::assertTrue($consumer->track($first));
        self::assertTrue($consumer->track($second));

        [$acceptedThird, $log] = $this->captureErrorLog(
            static fn (): bool => $consumer->track($third)
        );

        self::assertFalse($acceptedThird);
        self::assertStringContainsString('Queue size limit of 2 items reached', $log);
        self::assertCount(1, $errors);
        self::assertSame(0, $errors[0]['code']);
        self::assertSame('Queue size limit of 2 items reached', $errors[0]['message']);

        $outcome = $consumer->getLastDeliveryOutcome();
        self::assertNotNull($outcome);
        self::assertSame(DeliveryOutcomeKind::QueueFull, $outcome->kind);
        self::assertSame('queue-full', $outcome->reason);
        self::assertNull($outcome->statusCode);
        self::assertSame(0, $outcome->attempts);
        self::assertSame(0, $outcome->elapsedMs);

        self::assertTrue($consumer->flush());
        self::assertCount(1, $consumer->flushedBatches);
        self::assertSame([$first, $second], $consumer->flushedBatches[0]);
    }

    public function testMaxQueueSizeBytesOverflowReportsQueueFullOutcomeAndErrorHandler(): void
    {
        $item = [
            'userId' => 'user-1',
            'event' => 'Queued Byte Cap Event',
            'properties' => ['payload' => str_repeat('q', 150)],
        ];
        $twoItemQueueSize = strlen(serialize([$item, $item]));
        $errors = [];

        $consumer = $this->createConsumer([
            'flush_at' => 10,
            'max_queue_size_bytes' => $twoItemQueueSize,
            'error_handler' => static function (int $code, string $message) use (&$errors): void {
                $errors[] = ['code' => $code, 'message' => $message];
            },
        ]);

        self::assertTrue($consumer->track($item));

        [$accepted, $log] = $this->captureErrorLog(
            static fn (): bool => $consumer->track($item)
        );

        self::assertFalse($accepted);
        self::assertStringContainsString('Queue size is larger than ' . $twoItemQueueSize . ' bytes', $log);
        self::assertCount(1, $errors);
        self::assertSame(0, $errors[0]['code']);
        self::assertSame('Queue size is larger than ' . $twoItemQueueSize . ' bytes', $errors[0]['message']);

        $outcome = $consumer->getLastDeliveryOutcome();
        self::assertNotNull($outcome);
        self::assertSame(DeliveryOutcomeKind::QueueFull, $outcome->kind);
        self::assertSame('queue-full', $outcome->reason);
        self::assertSame(0, $outcome->attempts);
    }

    /**
     * @dataProvider invalidSizeOptionProvider
     * @param mixed $invalidValue
     */
    public function testInvalidMaxQueueSizeFallsBackToDefault($invalidValue): void
    {
        [$consumer, $log] = $this->captureErrorLog(
            fn (): QueueConsumer => $this->createConsumer([
                'max_queue_size' => $invalidValue,
            ])
        );

        self::assertSame(10000, $this->readProtectedInt($consumer, 'max_queue_size'));
        self::assertStringContainsString('Max queue size must be a positive integer', $log);
    }

    public function testLocalEncodingAndSizeRejectionsClearPreviousDeliveryOutcome(): void
    {
        $consumer = $this->createConsumer([
            'max_queue_size' => 1,
            'max_item_size_bytes' => 100,
        ]);

        // Seed a previous QueueFull outcome.
        self::assertTrue($consumer->track(['userId' => 'u', 'event' => 'first']));
        [$rejectedFull] = $this->captureErrorLog(
            static fn (): bool => $consumer->track(['userId' => 'u', 'event' => 'second'])
        );
        self::assertFalse($rejectedFull);
        self::assertSame(DeliveryOutcomeKind::QueueFull, $consumer->getLastDeliveryOutcome()?->kind);
        self::assertTrue($consumer->flush());

        // Local JSON encoding failure must clear the previous outcome rather than leaving a stale one.
        [$rejectedEncode, $encodeLog] = $this->captureErrorLog(
            static fn (): bool => $consumer->track(['userId' => 'u', 'event' => 'bad', 'properties' => ['x' => NAN]])
        );
        self::assertFalse($rejectedEncode);
        self::assertStringContainsString('Failed to encode item payload', $encodeLog);
        self::assertNull($consumer->getLastDeliveryOutcome());

        // Re-seed QueueFull, flush, then trigger local item-size rejection.
        self::assertTrue($consumer->track(['userId' => 'u', 'event' => 'third']));
        $this->captureErrorLog(static fn (): bool => $consumer->track(['userId' => 'u', 'event' => 'fourth']));
        self::assertSame(DeliveryOutcomeKind::QueueFull, $consumer->getLastDeliveryOutcome()?->kind);
        self::assertTrue($consumer->flush());

        [$rejectedSize, $sizeLog] = $this->captureErrorLog(
            static fn (): bool => $consumer->track(['userId' => 'u', 'event' => str_repeat('a', 120)])
        );
        self::assertFalse($rejectedSize);
        self::assertStringContainsString('Item size is larger than 100 bytes', $sizeLog);
        self::assertNull($consumer->getLastDeliveryOutcome());
    }

    public function testLocalBatchSizeRejectionsClearPreviousDeliveryOutcome(): void
    {
        // Enqueue rejection when single serialized item >= max_batch_size_bytes (QueueConsumer::enqueue).
        $singleBatchConsumer = $this->createConsumer([
            'max_queue_size' => 1,
            'max_item_size_bytes' => 700000,
        ]);
        self::assertTrue($singleBatchConsumer->track(['userId' => 'u', 'event' => 'a']));
        $this->captureErrorLog(static fn (): bool => $singleBatchConsumer->track(['userId' => 'u', 'event' => 'b']));
        self::assertSame(DeliveryOutcomeKind::QueueFull, $singleBatchConsumer->getLastDeliveryOutcome()?->kind);
        self::assertTrue($singleBatchConsumer->flush());

        [$rejectedSingle, $singleLog] = $this->captureErrorLog(
            static fn (): bool => $singleBatchConsumer->track([
                'userId' => 'u',
                'event' => 'oversized',
                'properties' => ['payload' => str_repeat('a', 600000)],
            ])
        );
        self::assertFalse($rejectedSingle);
        self::assertStringContainsString('Item size exceeds max batch size of 512000 bytes', $singleLog);
        self::assertNull($singleBatchConsumer->getLastDeliveryOutcome());

        // Flush rejection when serialized batch >= max_batch_size_bytes (QueueConsumer::flush).
        $flushBatchConsumer = $this->createConsumer([
            'flush_at' => 2,
            'max_queue_size' => 1,
        ]);
        self::assertTrue($flushBatchConsumer->track(['userId' => 'u', 'event' => str_repeat('y', 80)]));
        $this->captureErrorLog(
            static fn (): bool => $flushBatchConsumer->track(['userId' => 'u', 'event' => 'overflow'])
        );
        self::assertSame(DeliveryOutcomeKind::QueueFull, $flushBatchConsumer->getLastDeliveryOutcome()?->kind);

        $maxBatchProperty = new ReflectionProperty(QueueConsumer::class, 'max_batch_size_bytes');
        $maxBatchProperty->setValue($flushBatchConsumer, 100);

        [$flushed, $flushLog] = $this->captureErrorLog(
            static fn (): bool => $flushBatchConsumer->flush()
        );
        self::assertFalse($flushed);
        self::assertStringContainsString('Batch size is larger than 512KB', $flushLog);
        self::assertNull($flushBatchConsumer->getLastDeliveryOutcome());
    }

    public function testForkCurlFailurePathsClearPreviousDeliveryOutcomeBeforeErrorHandler(): void
    {
        $libraryContext = ['library' => ['name' => 'analytics-php', 'version' => '3.0.0']];

        // 1. ForkCurl gzip exec failure clears lastDeliveryOutcome before invoking error_handler.
        $tmpBin = sys_get_temp_dir() . '/php-sdk-fail-gzip-' . bin2hex(random_bytes(6));
        mkdir($tmpBin);
        file_put_contents($tmpBin . '/gzip', "#!/bin/sh\necho gzip-failed >&2\nexit 1\n");
        chmod($tmpBin . '/gzip', 0755);
        $originalPath = getenv('PATH');
        $seenInGzipHandler = 'unset';
        try {
            $gzipConsumer = null;
            $gzipConsumer = new ForkCurl('secret', [
                'data_plane_url' => 'http://127.0.0.1:9',
                'ssl' => false,
                'compress_request' => true,
                'max_queue_size' => 1,
                'flush_at' => 10,
                'error_handler' => static function () use (&$gzipConsumer, &$seenInGzipHandler): void {
                    $seenInGzipHandler = $gzipConsumer->getLastDeliveryOutcome();
                },
            ]);
            self::assertTrue($gzipConsumer->track(['userId' => 'u', 'event' => 'a', 'context' => $libraryContext]));
            $this->captureErrorLog(
                static fn (): bool => $gzipConsumer->track([
                    'userId' => 'u',
                    'event' => 'b',
                    'context' => $libraryContext,
                ])
            );
            self::assertSame(DeliveryOutcomeKind::QueueFull, $gzipConsumer->getLastDeliveryOutcome()?->kind);

            putenv('PATH=' . $tmpBin . PATH_SEPARATOR . ($originalPath === false ? '' : $originalPath));
            self::assertFalse($gzipConsumer->flush());
            self::assertNull($seenInGzipHandler);
            self::assertNull($gzipConsumer->getLastDeliveryOutcome());
        } finally {
            putenv($originalPath === false ? 'PATH' : 'PATH=' . $originalPath);
            @unlink($tmpBin . '/gzip');
            @rmdir($tmpBin);
        }

        // 2. ForkCurl 500KB payload-size rejection clears lastDeliveryOutcome.
        // Single quotes expand 4x under escapeshellarg(), crossing ForkCurl's 500KB limit
        // while staying below QueueConsumer's 512KB serialized batch cap.
        $oversizedConsumer = new ForkCurl('secret', [
            'data_plane_url' => 'http://127.0.0.1:9',
            'ssl' => false,
            'compress_request' => false,
            'max_queue_size' => 1,
            'max_item_size_bytes' => 200000,
            'flush_at' => 10,
        ]);
        $largeItem = [
            'userId' => 'u',
            'event' => 'oversized',
            'properties' => ['blob' => str_repeat("'", 140000)],
            'context' => $libraryContext,
        ];
        self::assertTrue($oversizedConsumer->track($largeItem));
        $this->captureErrorLog(
            static fn (): bool => $oversizedConsumer->track(['userId' => 'u', 'event' => 'overflow'])
        );
        self::assertSame(DeliveryOutcomeKind::QueueFull, $oversizedConsumer->getLastDeliveryOutcome()?->kind);

        [$oversizedFlushed, $oversizedLog] = $this->captureErrorLog(
            static fn (): bool => $oversizedConsumer->flush()
        );
        self::assertFalse($oversizedFlushed);
        self::assertStringContainsString('Payload size is larger than 512KB', $oversizedLog);
        self::assertNull($oversizedConsumer->getLastDeliveryOutcome());

        // 3. ForkCurl curl failure clears lastDeliveryOutcome before invoking error_handler.
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $closedAddress = (string)stream_socket_get_name($socket, false);
        fclose($socket);
        $seenInCurlHandler = 'unset';
        $curlFailConsumer = null;
        $curlFailConsumer = new ForkCurl('secret', [
            'data_plane_url' => 'http://' . $closedAddress,
            'ssl' => false,
            'compress_request' => false,
            'debug' => true,
            'max_retries' => 0,
            'max_queue_size' => 1,
            'flush_at' => 10,
            'error_handler' => static function () use (&$curlFailConsumer, &$seenInCurlHandler): void {
                $seenInCurlHandler = $curlFailConsumer->getLastDeliveryOutcome();
            },
        ]);
        self::assertTrue($curlFailConsumer->track(['userId' => 'u', 'event' => 'a', 'context' => $libraryContext]));
        $this->captureErrorLog(
            static fn (): bool => $curlFailConsumer->track([
                'userId' => 'u',
                'event' => 'b',
                'context' => $libraryContext,
            ])
        );
        self::assertSame(DeliveryOutcomeKind::QueueFull, $curlFailConsumer->getLastDeliveryOutcome()?->kind);
        self::assertFalse($curlFailConsumer->flush());
        self::assertNull($seenInCurlHandler);
        self::assertNull($curlFailConsumer->getLastDeliveryOutcome());

        // 4. ForkCurl debug-mode non-2xx HTTP status clears lastDeliveryOutcome before invoking error_handler.
        $server = new MockWebServer();
        $server->start();
        try {
            $server->setResponseOfPath('/v1/batch', new Response('', [], 302));
            $seenInStatusHandler = 'unset';
            $statusFailConsumer = null;
            $statusFailConsumer = new ForkCurl('secret', [
                'data_plane_url' => $server->getServerRoot(),
                'ssl' => false,
                'compress_request' => false,
                'debug' => true,
                'max_retries' => 0,
                'max_queue_size' => 1,
                'flush_at' => 10,
                'error_handler' => static function () use (&$statusFailConsumer, &$seenInStatusHandler): void {
                    $seenInStatusHandler = $statusFailConsumer->getLastDeliveryOutcome();
                },
            ]);
            self::assertTrue($statusFailConsumer->track([
                'userId' => 'u',
                'event' => 'a',
                'context' => $libraryContext,
            ]));
            $this->captureErrorLog(
                static fn (): bool => $statusFailConsumer->track([
                    'userId' => 'u',
                    'event' => 'b',
                    'context' => $libraryContext,
                ])
            );
            self::assertSame(DeliveryOutcomeKind::QueueFull, $statusFailConsumer->getLastDeliveryOutcome()?->kind);
            self::assertFalse($statusFailConsumer->flush());
            self::assertNull($seenInStatusHandler);
            self::assertNull($statusFailConsumer->getLastDeliveryOutcome());
        } finally {
            $server->stop();
        }
    }

    /**
     * @param array<string,mixed> $options
     */
    private function createConsumer(array $options = []): QueueConsumer
    {
        if (!array_key_exists('data_plane_url', $options) && !array_key_exists('host', $options)) {
            $options['data_plane_url'] = 'https://dataplane.test';
        }

        return new class ('secret', $options) extends QueueConsumer {
            protected string $type = 'TestQueue';

            /**
             * @var array<int,array<int,mixed>>
             */
            public array $flushedBatches = [];

            /**
             * @param array<string,mixed> $options
             */
            public function __construct(string $secret, array $options = [])
            {
                parent::__construct($secret, $options);
                $this->flush_interval_in_mills = 0;
            }

            /**
             * @param array<int,mixed> $batch
             */
            public function flushBatch(array $batch): bool
            {
                $this->flushedBatches[] = $batch;

                return true;
            }
        };
    }

    private function readProtectedInt(QueueConsumer $consumer, string $property): int
    {
        $reflection = new ReflectionProperty(QueueConsumer::class, $property);

        return (int)$reflection->getValue($consumer);
    }

    /**
     * @template T
     * @param callable():T $callback
     * @return array{0:T,1:string}
     */
    private function captureErrorLog(callable $callback): array
    {
        $logFile = tempnam(sys_get_temp_dir(), 'rudder-php-sdk-log-');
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
