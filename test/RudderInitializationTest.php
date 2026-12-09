<?php

declare(strict_types=1);

namespace Rudder\Test;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Rudder\Client;
use Rudder\Consumer\File;
use Rudder\Consumer\LibCurl;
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

    public function testInitWarnsOnlyForNonNullHost(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'rudder-host-warning-');
        $previousLog = ini_set('error_log', $log);
        try {
            $options = ['data_plane_url' => 'https://dataplane.test', 'host' => null];
            Rudder::init('test-key', $options);
            self::assertSame('', file_get_contents($log));

            $options['host'] = 'legacy.test';
            Rudder::init('test-key', $options);
            self::assertStringContainsString('host option to be deprecated', file_get_contents($log));
        } finally {
            ini_set('error_log', $previousLog);
            unlink($log);
        }
    }

    public function testCustomNonQueueConsumerCanTrackWithoutUrl(): void
    {
        $filename = tempnam(sys_get_temp_dir(), 'rudder-custom-consumer-');
        $options = ['consumer' => FileConsumerSubclass::class, 'filename' => $filename];
        try {
            Rudder::init('test-key', $options);
            self::assertInstanceOf(FileConsumerSubclass::class, Rudder::getConsumer());
            self::assertTrue(Rudder::track(['userId' => 'user', 'event' => 'static']));

            $client = new Client('test-key', $options);
            self::assertTrue($client->track(['userId' => 'user', 'event' => 'direct']));
            $events = array_map(static fn ($line) => json_decode($line, true)['event'], file($filename));
            self::assertSame(['static', 'direct'], $events);
        } finally {
            unlink($filename);
        }
    }

    public function testBareHostRequiresSslInStaticInit(): void
    {
        Rudder::init('test-key', ['data_plane_url' => 'dataplane.test']);
        self::assertInstanceOf(LibCurl::class, Rudder::getConsumer());

        $this->expectException(RudderException::class);
        $this->expectExceptionMessage('protocol and SSL option values are incompatible');
        Rudder::init('test-key', ['data_plane_url' => 'dataplane.test', 'ssl' => false]);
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

    public function testSendBatchFromFileRejectsSecretWithoutValueAndPreservesInput(): void
    {
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rudder-sendbatch-bare-' . uniqid('', true);
        self::assertTrue(mkdir($tmpDir, 0755, true));
        $defaultLog = $tmpDir . DIRECTORY_SEPARATOR . 'analytics.log';
        $eventLine = json_encode([
            'type' => 'track',
            'userId' => 'user-bare-secret',
            'event' => 'Bare Secret',
            'timestamp' => '2026-12-04T00:00:00Z',
        ]) . "\n";
        file_put_contents($defaultLog, $eventLine);

        try {
            // `--secret` followed by another option has no value. It must not take `--consumer` as the secret.
            [$exitCode, $stdout, $stderr] = $this->runSendBatchFromFile($tmpDir, [
                '--secret',
                '--consumer',
                'file',
                '--file',
                $defaultLog,
            ]);
            self::assertSame(1, $exitCode, "Expected exit code 1 (stdout=$stdout stderr=$stderr)");
            self::assertStringContainsString('--secret', $stderr);
            self::assertSame($eventLine, file_get_contents($defaultLog));
            self::assertSame(['analytics.log'], array_values(array_diff(scandir($tmpDir) ?: [], ['.', '..'])));

            // A bare `--consumer` must not fall back to the default HTTP consumer.
            [$exitCode, $stdout, $stderr] = $this->runSendBatchFromFile($tmpDir, [
                '--secret',
                'test-secret',
                '--data_plane_url',
                'http://127.0.0.1:9',
                '--consumer',
                '--file',
                $defaultLog,
            ]);
            self::assertSame(1, $exitCode, "Expected exit code 1 (stdout=$stdout stderr=$stderr)");
            self::assertStringContainsString('--consumer', $stderr);
            self::assertSame($eventLine, file_get_contents($defaultLog));
            self::assertSame(['analytics.log'], array_values(array_diff(scandir($tmpDir) ?: [], ['.', '..'])));

            // `--secret` as the last token has no value either.
            [$exitCode, $stdout, $stderr] = $this->runSendBatchFromFile($tmpDir, [
                '--consumer',
                'file',
                '--file',
                $defaultLog,
                '--secret',
            ]);
            self::assertSame(1, $exitCode, "Expected exit code 1 (stdout=$stdout stderr=$stderr)");
            self::assertStringContainsString('--secret', $stderr);
            self::assertSame($eventLine, file_get_contents($defaultLog));
            self::assertSame(['analytics.log'], array_values(array_diff(scandir($tmpDir) ?: [], ['.', '..'])));
        } finally {
            foreach (glob($tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
                @unlink($path);
            }
            @rmdir($tmpDir);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function fileConsumerClassNames(): array
    {
        return [
            'class name' => [File::class],
            'class name with leading backslash' => ['\\' . File::class],
            'file consumer subclass' => [FileConsumerSubclass::class],
        ];
    }

    /**
     * @dataProvider fileConsumerClassNames
     */
    public function testSendBatchFromFileAllowsFileConsumerClassNamesWithoutUrl(string $consumer): void
    {
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rudder-sendbatch-class-' . uniqid('', true);
        self::assertTrue(mkdir($tmpDir, 0755, true));
        $defaultLog = $tmpDir . DIRECTORY_SEPARATOR . 'analytics.log';
        file_put_contents($defaultLog, json_encode([
            'type' => 'track',
            'userId' => 'user-file-class',
            'event' => 'File Consumer Class No Url',
            'timestamp' => '2026-12-04T00:00:00Z',
        ]) . "\n");

        try {
            [$exitCode, $stdout, $stderr] = $this->runSendBatchFromFile($tmpDir, [
                '--secret',
                'test-secret',
                '--consumer',
                $consumer,
                '--file',
                $defaultLog,
            ]);
            self::assertSame(0, $exitCode, "Expected exit code 0 (stdout=$stdout stderr=$stderr)");
            self::assertStringNotContainsString('--data_plane_url', $stderr);
            $output = (string)file_get_contents($defaultLog);
            self::assertStringContainsString('File Consumer Class No Url', $output);
            // The input has no messageId. The SDK adds one when it processes the event.
            self::assertStringContainsString('"messageId"', $output);
        } finally {
            foreach (glob($tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
                @unlink($path);
            }
            @rmdir($tmpDir);
        }
    }

    public function testSendBatchFromFileAcceptsValuesThatStartWithDashes(): void
    {
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rudder-sendbatch-dash-' . uniqid('', true);
        self::assertTrue(mkdir($tmpDir, 0755, true));
        $defaultLog = $tmpDir . DIRECTORY_SEPARATOR . 'analytics.log';
        $event = json_encode([
            'type' => 'track',
            'userId' => 'user-dash',
            'event' => 'Dash Value',
            'timestamp' => '2026-12-04T00:00:00Z',
        ]) . "\n";

        try {
            // A value that is not an option name of the script, in the separate-argument form.
            file_put_contents($defaultLog, $event);
            [$exitCode, $stdout, $stderr] = $this->runSendBatchFromFile($tmpDir, [
                '--secret',
                '--opaque-key',
                '--consumer',
                'file',
                '--file',
                $defaultLog,
            ]);
            self::assertSame(0, $exitCode, "Expected exit code 0 (stdout=$stdout stderr=$stderr)");
            self::assertStringContainsString('"messageId"', (string)file_get_contents($defaultLog));

            // A value that is an option name, in the `--name=value` form.
            file_put_contents($defaultLog, $event);
            [$exitCode, $stdout, $stderr] = $this->runSendBatchFromFile($tmpDir, [
                '--secret=--consumer',
                '--consumer=file',
                '--file=' . $defaultLog,
            ]);
            self::assertSame(0, $exitCode, "Expected exit code 0 (stdout=$stdout stderr=$stderr)");
            self::assertStringContainsString('"messageId"', (string)file_get_contents($defaultLog));
        } finally {
            foreach (glob($tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
                @unlink($path);
            }
            @rmdir($tmpDir);
        }
    }

    /**
     * Run examples/SendBatchFromFile.php with `sys_temp_dir` set to `$tmpDir`.
     *
     * @param array<int, string> $args
     * @return array{0: int, 1: string, 2: string}
     */
    private function runSendBatchFromFile(string $tmpDir, array $args): array
    {
        $cmd = array_merge(
            [PHP_BINARY, '-d', 'sys_temp_dir=' . $tmpDir, __DIR__ . '/../examples/SendBatchFromFile.php'],
            $args
        );
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        $stdout = (string)stream_get_contents($pipes[1]);
        $stderr = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($proc), $stdout, $stderr];
    }
}
