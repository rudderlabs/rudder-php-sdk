<?php

declare(strict_types=1);

namespace Rudder\Test;

use donatj\MockWebServer\MockWebServer;
use donatj\MockWebServer\Response;
use Dotenv\Dotenv;
use Exception;
use PHPUnit\Framework\TestCase;
use Rudder\Client;
use RuntimeException;

class ConsumerSocketTest extends TestCase
{
    protected static MockWebServer $server;
    private Client $client;

    public static function setUpBeforeClass(): void
    {
        // Looking for .env at the root directory
        $dotenv = Dotenv::createImmutable(__DIR__ . '/../');
        $dotenv->load();
        date_default_timezone_set('UTC');

        self::$server = new MockWebServer();
        self::$server->start();
        self::$server->setResponseOfPath('/v1/batch', new Response(
            'OK',
            ['Cache-Control' => 'no-cache'],
            200
        ));
    }

    public function setUp(): void
    {
        $__WRITE_KEY__ = $_ENV['WRITE_KEY'];
        $__DATAPLANE_URL__ = self::$server->getServerRoot();

        $this->client = new Client(
            $__WRITE_KEY__,
            [
                'consumer'       => 'socket',
                'ssl'            => false,
                'data_plane_url' => $__DATAPLANE_URL__,
            ]
        );
    }

    public function testTrack(): void
    {
        self::assertTrue(
            $this->client->track(
                [
                    'userId' => 'some-user',
                    'event'  => 'Socket PHP Event',
                ]
            )
        );
    }

    public function testIdentify(): void
    {
        self::assertTrue(
            $this->client->identify(
                [
                    'userId' => 'Calvin',
                    'traits' => [
                        'loves_php' => false,
                        'birthday'  => time(),
                    ],
                ]
            )
        );
    }

    public function testGroup(): void
    {
        self::assertTrue(
            $this->client->group(
                [
                    'userId'  => 'user-id',
                    'groupId' => 'group-id',
                    'traits'  => [
                        'type' => 'consumer socket test',
                    ],
                ]
            )
        );
    }

    public function testPage(): void
    {
        self::assertTrue(
            $this->client->page(
                [
                    'userId'     => 'user-id',
                    'name'       => 'analytics-php',
                    'category'   => 'socket',
                    'properties' => ['url' => 'https://a.url/'],
                ]
            )
        );
    }

    public function testScreen(): void
    {
        self::assertTrue(
            $this->client->screen(
                [
                    'anonymousId' => 'anonymousId',
                    'name'        => 'grand theft auto',
                    'category'    => 'socket',
                    'properties'  => [],
                ]
            )
        );
    }

    public function testAlias(): void
    {
        self::assertTrue(
            $this->client->alias(
                [
                    'previousId' => 'some-socket',
                    'userId'     => 'new-socket',
                ]
            )
        );
    }

    public function testShortTimeout(): void
    {
        $__WRITE_KEY__ = $_ENV['WRITE_KEY'];
        $__DATAPLANE_URL__ = self::$server->getServerRoot();

        $client = new Client(
            $__WRITE_KEY__,
            [
                'timeout'        => 0.01,
                'consumer'       => 'socket',
                'ssl'            => false,
                'data_plane_url' => $__DATAPLANE_URL__,
            ]
        );

        self::assertTrue(
            $client->track(
                [
                    'userId' => 'some-user',
                    'event'  => 'Socket PHP Event',
                ]
            )
        );

        self::assertTrue(
            $client->identify(
                [
                    'userId' => 'some-user',
                    'traits' => [],
                ]
            )
        );

        $client->__destruct();
    }

    public function testDebugProblems(): void
    {
        $__WRITE_KEY__ = $_ENV['WRITE_KEY'];
        $__DATAPLANE_URL__ = self::$server->getServerRoot();

        self::$server->setResponseOfPath('/v1/batch', new Response(
            'Bad Request',
            ['Cache-Control' => 'no-cache'],
            400
        ));

        $called = false;
        $options = [
            'debug'          => true,
            'consumer'       => 'socket',
            'ssl'            => false,
            'data_plane_url' => $__DATAPLANE_URL__,
            'error_handler'  => function ($errno, $errmsg) use (&$called) {
                $called = true;
                if ($errno < 400 || $errno >= 500) {
                    throw new Exception('Expected a 4xx error, got ' . $errno);
                }
            },
        ];

        try {
            $client = new Client($__WRITE_KEY__, $options);

            // Should error out with debug on.
            self::assertTrue($client->track(['user_id' => 'some-user', 'event' => 'Socket PHP Event']));
            $client->__destruct();
            self::assertTrue($called);
        } finally {
            self::$server->setResponseOfPath('/v1/batch', new Response(
                'OK',
                ['Cache-Control' => 'no-cache'],
                200
            ));
        }
    }

    public function testLargeMessage(): void
    {
        $__WRITE_KEY__ = $_ENV['WRITE_KEY'];
        $__DATAPLANE_URL__ = self::$server->getServerRoot();

        $options = [
            'debug'          => true,
            'consumer'       => 'socket',
            'ssl'            => false,
            'data_plane_url' => $__DATAPLANE_URL__,
        ];

        $client = new Client($__WRITE_KEY__, $options);

        $big_property = str_repeat('a', 10000);

        self::assertTrue(
            $client->track(
                [
                    'userId'     => 'some-user',
                    'event'      => 'Super Large PHP Event',
                    'properties' => ['big_property' => $big_property],
                ]
            )
        );

        $client->__destruct();
    }

    public function testLargeMessageSizeError(): void
    {
        $__WRITE_KEY__ = $_ENV['WRITE_KEY'];
        $__DATAPLANE_URL__ = self::$server->getServerRoot();

        $options = [
            'debug'          => true,
            'consumer'       => 'socket',
            'ssl'            => false,
            'data_plane_url' => $__DATAPLANE_URL__,
        ];

        $client = new Client($__WRITE_KEY__, $options);

        $big_property = str_repeat('a', 32 * 1024);

        self::assertFalse(
            $client->track(
                [
                    'userId'     => 'some-user',
                    'event'      => 'Super Large PHP Event',
                    'properties' => ['big_property' => $big_property],
                ]
            ) && $client->flush()
        );

        $client->__destruct();
    }

    public function testConnectionError(): void
    {
        $__WRITE_KEY__ = $_ENV['WRITE_KEY'];

        $this->expectException(RuntimeException::class);
        $client = new Client(
            $__WRITE_KEY__,
            [
                'consumer'          => 'socket',
                'data_plane_url'    => 'hosted.rudderlabs.com.dummy',
                'error_handler'     => function ($errno, $errmsg) {
                    throw new RuntimeException($errmsg, $errno);
                },
            ]
        );

        $client->track(['user_id' => 'some-user', 'event' => 'Event']);
        $client->__destruct();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }
}
