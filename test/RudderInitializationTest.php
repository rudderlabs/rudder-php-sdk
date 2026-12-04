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
        $cases = [
            'https with ssl true' => ['data_plane_url' => 'https://', 'ssl' => true],
            'http with ssl false' => ['data_plane_url' => 'http://', 'ssl' => false],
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

    public function testInitAllowsFileConsumerWithoutDataPlaneUrlOrWithNullUrl(): void
    {
        $filename = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rudder-init-file-test-' . uniqid('', true) . '.log';
        $cases = [
            'omitted' => [
                'consumer' => 'file',
                'filename' => $filename,
            ],
            'null data_plane_url' => [
                'consumer' => 'file',
                'filename' => $filename,
                'data_plane_url' => null,
            ],
            'null host' => [
                'consumer' => 'file',
                'filename' => $filename,
                'host' => null,
            ],
        ];

        try {
            foreach ($cases as $label => $options) {
                $client = new ReflectionProperty(Rudder::class, 'client');
                $client->setValue(null, null);

                Rudder::init('test-write-key', $options);
                self::assertInstanceOf(File::class, Rudder::getConsumer(), $label);
            }
        } finally {
            $client = new ReflectionProperty(Rudder::class, 'client');
            $client->setValue(null, null);
            @unlink($filename);
        }
    }

    public function testSendBatchFromFileExitsNonZeroAndPreservesInputOnInvalidOrMissingUrl(): void
    {
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rudder-sendbatch-test-' . uniqid('', true);
        self::assertTrue(mkdir($tmpDir, 0755, true));
        $inputFile = $tmpDir . DIRECTORY_SEPARATOR . 'events.log';
        $eventLine = json_encode([
            'type' => 'track',
            'userId' => 'user-1',
            'event' => 'Keep Me',
            'timestamp' => '2026-12-03T00:00:00Z',
        ]) . "\n";
        file_put_contents($inputFile, $eventLine);

        $script = __DIR__ . '/../examples/SendBatchFromFile.php';

        try {
            $cases = [
                'missing url' => [
                    PHP_BINARY,
                    $script,
                    '--secret',
                    'test-secret',
                    '--file',
                    $inputFile,
                ],
                'scheme-only url' => [
                    PHP_BINARY,
                    $script,
                    '--secret',
                    'test-secret',
                    '--data_plane_url',
                    'https://',
                    '--file',
                    $inputFile,
                ],
            ];

            foreach ($cases as $label => $cmd) {
                $descriptors = [
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ];
                $proc = proc_open($cmd, $descriptors, $pipes);
                self::assertIsResource($proc, $label);
                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exitCode = proc_close($proc);

                self::assertSame(1, $exitCode, "Expected exit code 1 for $label (stdout=$stdout stderr=$stderr)");
                self::assertStringContainsString('data_plane_url', (string)$stderr, $label);
                self::assertFileExists($inputFile, "Input file must remain untouched for $label");
                self::assertSame($eventLine, file_get_contents($inputFile), $label);
                self::assertSame(
                    ['events.log'],
                    array_values(array_diff(scandir($tmpDir) ?: [], ['.', '..'])),
                    "No rotated file should be left behind for $label"
                );
            }
        } finally {
            foreach (glob($tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
                @unlink($path);
            }
            @rmdir($tmpDir);
        }
    }

    public function testSendBatchFromFilePreservesOutputWhenFileConsumerTargetsDefaultLog(): void
    {
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rudder-sendbatch-file-' . uniqid('', true);
        self::assertTrue(mkdir($tmpDir, 0755, true));
        $defaultLog = $tmpDir . DIRECTORY_SEPARATOR . 'analytics.log';
        $eventLine = json_encode([
            'type' => 'track',
            'userId' => 'user-file-1',
            'event' => 'Preserve Default Log',
            'timestamp' => '2026-12-03T00:00:00Z',
        ]) . "\n";
        file_put_contents($defaultLog, $eventLine);

        $script = __DIR__ . '/../examples/SendBatchFromFile.php';
        $cmd = [
            PHP_BINARY,
            '-d',
            'sys_temp_dir=' . $tmpDir,
            $script,
            '--secret',
            'test-secret',
            '--data_plane_url',
            'https://dataplane.test',
            '--consumer',
            'file',
            '--file',
            $defaultLog,
        ];

        try {
            $descriptors = [
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $proc = proc_open($cmd, $descriptors, $pipes);
            self::assertIsResource($proc);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($proc);

            self::assertSame(0, $exitCode, "Expected exit code 0 (stdout=$stdout stderr=$stderr)");
            self::assertFileExists($defaultLog, 'Default analytics.log output must survive rotation');
            self::assertStringContainsString('Preserve Default Log', (string)file_get_contents($defaultLog));
        } finally {
            foreach (glob($tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
                @unlink($path);
            }
            @rmdir($tmpDir);
        }
    }

    public function testSendBatchFromFileAllowsFileConsumerWithoutUrlAndPreservesInputOnEmptySecret(): void
    {
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rudder-sendbatch-file2-' . uniqid('', true);
        self::assertTrue(mkdir($tmpDir, 0755, true));
        $defaultLog = $tmpDir . DIRECTORY_SEPARATOR . 'analytics.log';
        $eventLine = json_encode([
            'type' => 'track',
            'userId' => 'user-file-2',
            'event' => 'File Consumer No Url',
            'timestamp' => '2026-12-03T00:00:00Z',
        ]) . "\n";
        file_put_contents($defaultLog, $eventLine);

        $script = __DIR__ . '/../examples/SendBatchFromFile.php';

        try {
            // Empty secret must fail before rotating the input file.
            $emptySecretCmd = [
                PHP_BINARY,
                '-d',
                'sys_temp_dir=' . $tmpDir,
                $script,
                '--secret',
                '',
                '--consumer',
                'file',
                '--file',
                $defaultLog,
            ];
            $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $proc = proc_open($emptySecretCmd, $descriptors, $pipes);
            self::assertIsResource($proc);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($proc);

            self::assertSame(1, $exitCode, "Expected exit code 1 (stdout=$stdout stderr=$stderr)");
            self::assertStringContainsString('--secret', (string)$stderr);
            self::assertSame($eventLine, file_get_contents($defaultLog));
            self::assertSame(
                ['analytics.log'],
                array_values(array_diff(scandir($tmpDir) ?: [], ['.', '..']))
            );

            // File consumer without --data_plane_url must succeed.
            $fileConsumerCmd = [
                PHP_BINARY,
                '-d',
                'sys_temp_dir=' . $tmpDir,
                $script,
                '--secret',
                'test-secret',
                '--consumer',
                'file',
                '--file',
                $defaultLog,
            ];
            $proc2 = proc_open($fileConsumerCmd, $descriptors, $pipes2);
            self::assertIsResource($proc2);
            $stdout2 = stream_get_contents($pipes2[1]);
            $stderr2 = stream_get_contents($pipes2[2]);
            fclose($pipes2[1]);
            fclose($pipes2[2]);
            $exitCode2 = proc_close($proc2);

            self::assertSame(0, $exitCode2, "Expected exit code 0 (stdout=$stdout2 stderr=$stderr2)");
            self::assertFileExists($defaultLog);
            self::assertStringContainsString('File Consumer No Url', (string)file_get_contents($defaultLog));
        } finally {
            foreach (glob($tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
                @unlink($path);
            }
            @rmdir($tmpDir);
        }
    }
}
