<?php

declare(strict_types=1);

namespace Rudder\Test;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Rudder\Consumer\File;
use Rudder\Rudder;
use Rudder\RudderException;

class RudderInitializationTest extends TestCase
{
    protected function setUp(): void
    {
        $client = new ReflectionProperty(Rudder::class, 'client');
        $client->setValue(null, null);
    }

    public function testStaticCallsRequireInitialization(): void
    {
        $calls = [
            static fn () => Rudder::track([]),
            static fn () => Rudder::identify([]),
            static fn () => Rudder::group([]),
            static fn () => Rudder::page([]),
            static fn () => Rudder::screen([]),
            static fn () => Rudder::alias([]),
            static fn () => Rudder::flush(),
        ];

        foreach ($calls as $call) {
            try {
                $call();
                self::fail('Expected a RudderException before initialization.');
            } catch (RudderException $exception) {
                self::assertSame(
                    'Rudder::init() must be called before any other tracking method.',
                    $exception->getMessage()
                );
            }
        }
    }

    public function testInitRequiresDataPlaneUrlForHttpConsumers(): void
    {
        $cases = [
            'missing options' => [],
            'empty data_plane_url' => ['data_plane_url' => ''],
            'whitespace data_plane_url' => ['data_plane_url' => '   '],
            'null data_plane_url' => ['data_plane_url' => null],
            'empty host' => ['host' => ''],
            'socket consumer without url' => ['consumer' => 'socket'],
            'empty data_plane_url overrides host' => [
                'host' => 'https://dataplane.test',
                'data_plane_url' => '',
            ],
        ];

        foreach ($cases as $label => $options) {
            try {
                Rudder::init('test-write-key', $options);
                self::fail("Expected RudderException for case: $label");
            } catch (RudderException $exception) {
                self::assertStringContainsString('data_plane_url', $exception->getMessage(), $label);
            }
        }
    }

    public function testInitRejectsSchemeOnlyDataPlaneUrl(): void
    {
        $this->expectException(RudderException::class);
        $this->expectExceptionMessage('data_plane_url');

        Rudder::init('test-write-key', [
            'data_plane_url' => 'https://',
        ]);
    }

    public function testInitAllowsFileConsumerWithoutDataPlaneUrl(): void
    {
        $filename = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rudder-init-file-test-' . uniqid('', true) . '.log';
        try {
            Rudder::init('test-write-key', [
                'consumer' => 'file',
                'filename' => $filename,
            ]);
            self::assertInstanceOf(File::class, Rudder::getConsumer());
        } finally {
            $client = new ReflectionProperty(Rudder::class, 'client');
            $client->setValue(null, null);
            @unlink($filename);
        }
    }
}
