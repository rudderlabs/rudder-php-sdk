<?php

declare(strict_types=1);

namespace Rudder\Test;

use PHPUnit\Framework\TestCase;
use Rudder\Client;
use Rudder\Consumer\File;
use Rudder\Consumer\ForkCurl;
use Rudder\Consumer\LibCurl;
use Rudder\RudderException;

class ClientTest extends TestCase
{
    /** @test */
    public function it_uses_the_lib_curl_consumer_as_default(): void
    {
        $client = new Client('foobar', [
            'data_plane_url' => 'https://dataplane.test',
        ]);
        self::assertInstanceOf(LibCurl::class, $client->getConsumer());
    }

    /** @test */
    public function can_provide_the_consumer_configuration_as_string(): void
    {
        $client = new Client('foobar', [
            'data_plane_url' => 'https://dataplane.test',
            'consumer' => 'fork_curl',
        ]);
        self::assertInstanceOf(ForkCurl::class, $client->getConsumer());
    }

    /** @test */
    public function can_provide_a_class_namespace_as_consumer_configuration(): void
    {
        $client = new Client('foobar', [
            'data_plane_url' => 'https://dataplane.test',
            'consumer' => ForkCurl::class,
        ]);
        self::assertInstanceOf(ForkCurl::class, $client->getConsumer());
    }

    /** @test */
    public function it_requires_data_plane_url_for_queue_consumers(): void
    {
        $cases = [
            'missing' => [],
            'empty string' => ['data_plane_url' => ''],
            'whitespace' => ['data_plane_url' => '   '],
            'scheme only' => ['data_plane_url' => 'https://'],
            'null' => ['data_plane_url' => null],
            'empty data_plane_url does not fall back to host' => [
                'host' => 'https://dataplane.test',
                'data_plane_url' => '',
            ],
        ];

        foreach ($cases as $label => $options) {
            try {
                new Client('foobar', $options);
                self::fail("Expected RudderException for case: $label");
            } catch (RudderException $exception) {
                self::assertStringContainsString('data_plane_url', $exception->getMessage(), $label);
            }
        }
    }

    /** @test */
    public function it_accepts_legacy_host_option_when_data_plane_url_is_absent(): void
    {
        $client = new Client('foobar', [
            'host' => 'https://dataplane.test',
        ]);
        self::assertInstanceOf(LibCurl::class, $client->getConsumer());
    }

    /** @test */
    public function file_consumer_does_not_require_data_plane_url(): void
    {
        $filename = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rudder-client-file-test-' . uniqid('', true) . '.log';
        try {
            $client = new Client('foobar', [
                'consumer' => 'file',
                'filename' => $filename,
            ]);
            self::assertInstanceOf(File::class, $client->getConsumer());
            $client->__destruct();
        } finally {
            @unlink($filename);
        }
    }
}
