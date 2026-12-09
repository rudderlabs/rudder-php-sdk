<?php

declare(strict_types=1);

use Ramsey\Uuid\Uuid;
use Rudder\Consumer\QueueConsumer;
use Rudder\DeliveryOutcome;
use Rudder\DeliveryOutcomeKind;
use Rudder\Rudder;
use Rudder\RudderException;

/**
 * Require Composer autoloader.
 */
require __DIR__ . '/../vendor/autoload.php';

[$args, $optionsWithoutValue] = parse($argv);

// Stop before any default applies or the input file is renamed. A bare `--consumer` must not fall back to lib_curl.
if ($optionsWithoutValue !== []) {
    $name = $optionsWithoutValue[0];
    fwrite(STDERR, "--$name must be given a value (use --$name=VALUE for a literal option name)\n");
    exit(1);
}

if (!isset($args['secret']) || empty($args['secret'])) {
    fwrite(STDERR, "--secret must be given\n");
    exit(1);
}
$selectedConsumer = $args['consumer'] ?? 'lib_curl';
$requiresDataPlaneUrl = Rudder::consumerRequiresDataPlaneUrl($selectedConsumer);
if ($requiresDataPlaneUrl && (!isset($args['data_plane_url']) || trim((string)$args['data_plane_url']) === '')) {
    fwrite(STDERR, "--data_plane_url must be given\n");
    exit(1);
}
if (!isset($args['file']) || $args['file'] === '') {
    fwrite(STDERR, "--file must be given\n");
    exit(1);
}

$hadError = false;

// Report each error. For queue consumers, the exit status depends on the final delivery
// outcome, so an attempt that fails and then succeeds on retry does not fail the run.
$error_handler = static function ($code, $msg) use (&$hadError): void {
    $hadError = true;
    fwrite(STDERR, "$code: $msg\n");
};

$initOptions = [
    'ssl' => ($args['ssl'] ?? 'true') !== 'false',
    'compress_request' => ($args['compress_request'] ?? 'true') !== 'false',
    'debug' => true,
    'error_handler' => $error_handler,
];

if (isset($args['data_plane_url'])) {
    $initOptions['data_plane_url'] = $args['data_plane_url'];
}

foreach (['consumer', 'flush_at', 'max_retries', 'max_elapsed_retry_time', 'max_blocking_retry_delay'] as $optKey) {
    if (isset($args[$optKey])) {
        $initOptions[$optKey] = $optKey === 'consumer' ? $args[$optKey] : (int)$args[$optKey];
    }
}

if ($requiresDataPlaneUrl || isset($args['data_plane_url'])) {
    try {
        Rudder::validateDataPlaneUrl((string)($args['data_plane_url'] ?? ''), $initOptions['ssl']);
    } catch (RudderException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
}

$file = $args['file'];
if ($file[0] !== '/' && !file_exists($file)) {
    $file = __DIR__ . '/' . $file;
}

/**
 * Rename the input file before reading so concurrent writers start a fresh log file.
 */
$dir = dirname($file);
$old = $file;
$file = $dir . '/analytics-' . bin2hex(random_bytes(8)) . '.log';

if (!file_exists($old)) {
    print("file: $old does not exist");
    exit(0);
}

$originalPerms = fileperms($old) & 0777;

if (!rename($old, $file)) {
    print("error renaming from $old to $file\n");
    exit(1);
}

try {
    Rudder::init($args['secret'], $initOptions);
} catch (RudderException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    fwrite(STDERR, "the rotated file $file is kept on disk for recovery\n");
    exit(1);
}

$consumer = Rudder::getConsumer();
if ($consumer instanceof QueueConsumer) {
    $consumer->trackDeliveredMessageIds();
}

$contents = @file_get_contents($file);
if ($contents === false) {
    fwrite(STDERR, "error reading $file; the file is kept on disk for recovery\n");
    exit(1);
}
$lines = explode("\n", $contents);

$records = [];
$indicesByMessageId = [];
$rejectedLines = [];
foreach ($lines as $rawLine) {
    $trimmedLine = trim($rawLine);
    if ($trimmedLine === '') {
        continue;
    }

    $payload = json_decode($trimmedLine, true);
    if (
        !is_array($payload)
        || !isset($payload['type'])
        || !is_string($payload['type'])
        || !in_array($payload['type'], ['track', 'identify', 'group', 'page', 'screen', 'alias'], true)
    ) {
        $rejectedLines[] = $trimmedLine;
        continue;
    }

    try {
        $dt = new DateTime((string)($payload['timestamp'] ?? 'now'));
    } catch (Exception $e) {
        $rejectedLines[] = $trimmedLine;
        continue;
    }

    if (!isset($payload['messageId']) || !is_string($payload['messageId']) || trim($payload['messageId']) === '') {
        $payload['messageId'] = Uuid::uuid4()->toString();
        $encodedLine = json_encode($payload);
        $preservedLine = $encodedLine !== false ? $encodedLine : $trimmedLine;
    } else {
        $preservedLine = $trimmedLine;
    }

    $ts = (float)($dt->getTimestamp() . '.' . $dt->format('u'));
    $idx = count($records);
    $messageId = (string)$payload['messageId'];

    $records[] = [
        'line' => $preservedLine,
        'payload' => $payload,
        'type' => $payload['type'],
        'ts' => $ts,
    ];
    $indicesByMessageId[$messageId][] = $idx;
}

$total = count($records);

$currentBatch = [];
$nextIndex = 0;
$stoppedForDeferral = false;

foreach ($records as $index => $record) {
    $payloadForSize = $record['payload'];
    $payloadForSize['timestamp'] = date('c', (int)$record['ts']);
    $currentBatch[] = $payloadForSize;

    $encodedBatch = json_encode(['batch' => $currentBatch, 'sentAt' => date('c')]);
    if ($encodedBatch !== false && strlen($encodedBatch) >= 512000) {
        $flushed = Rudder::flush();
        $currentBatch = [$payloadForSize];
        if (!$flushed && isDeferredOutcome(Rudder::getLastDeliveryOutcome())) {
            $stoppedForDeferral = true;
            break;
        }
    }

    $nextIndex = $index + 1;
    $sendPayload = $record['payload'];
    $sendPayload['timestamp'] = $record['ts'];
    $accepted = call_user_func([Rudder::class, $record['type']], $sendPayload);
    if (!$accepted && isDeferredOutcome(Rudder::getLastDeliveryOutcome())) {
        $stoppedForDeferral = true;
        break;
    }
}

$finalFlushSucceeded = true;
if (!$stoppedForDeferral) {
    $finalFlushSucceeded = Rudder::flush();
}

/**
 * Keep every record that the data plane did not acknowledge with HTTP 2xx. This includes records
 * that are still queued or deferred, records in batches that failed with a terminal status or used
 * all retries, and records that were not sent.
 */
$undeliveredIndices = [];
if ($consumer instanceof QueueConsumer) {
    // Remove queued and deferred items so that shutdown does not send records that are restored below.
    $consumer->drainPendingMessages();
    $deliveredIndices = [];
    foreach ($consumer->drainDeliveredMessageIds() as $mid) {
        if (!empty($indicesByMessageId[$mid])) {
            $deliveredIndices[array_shift($indicesByMessageId[$mid])] = true;
        }
    }
    for ($idx = 0; $idx < $total; $idx++) {
        if (!isset($deliveredIndices[$idx])) {
            $undeliveredIndices[$idx] = true;
        }
    }
    $runSucceeded = $undeliveredIndices === [];
} else {
    $runSucceeded = !$stoppedForDeferral && $finalFlushSucceeded && !$hadError;
    if (!$runSucceeded) {
        for ($idx = 0; $idx < $total; $idx++) {
            $undeliveredIndices[$idx] = true;
        }
    }
}
$successful = $total - count($undeliveredIndices);

if ($undeliveredIndices !== []) {
    ksort($undeliveredIndices);
    $linesToRestore = [];
    foreach (array_keys($undeliveredIndices) as $idx) {
        $linesToRestore[] = $records[$idx]['line'];
    }
    $existedBeforeRestore = file_exists($old);
    $restoredContent = implode("\n", $linesToRestore) . "\n";
    if (file_put_contents($old, $restoredContent, FILE_APPEND | LOCK_EX) === false) {
        fwrite(STDERR, "error restoring undelivered records from $file to $old\n");
        exit(1);
    }
    if (!$existedBeforeRestore) {
        @chmod($old, $originalPerms);
    }
}

/**
 * Keep lines that cannot be sent in a separate file. They are not added back to the input file,
 * so later runs do not read them again. An operator can repair them and add them to the input file.
 */
if ($rejectedLines !== []) {
    $rejectedFile = $old . '.rejected';
    $existedBeforeReject = file_exists($rejectedFile);
    $rejectedContent = implode("\n", $rejectedLines) . "\n";
    if (file_put_contents($rejectedFile, $rejectedContent, FILE_APPEND | LOCK_EX) === false) {
        fwrite(STDERR, "error saving unparsable records from $file to $rejectedFile\n");
        exit(1);
    }
    if (!$existedBeforeReject) {
        @chmod($rejectedFile, $originalPerms);
    }
    fwrite(STDERR, count($rejectedLines) . " unparsable records saved to $rejectedFile\n");
}

@unlink($file);

print("sent $successful from $total requests successfully\n");
exit(($runSucceeded && $rejectedLines === []) ? 0 : 1);

function isDeferredOutcome(?DeliveryOutcome $outcome): bool
{
    return $outcome !== null
        && (
            $outcome->kind === DeliveryOutcomeKind::RetryableLater
            || $outcome->kind === DeliveryOutcomeKind::RateLimited
        );
}

/**
 * Parse CLI flags: `--name value` or `--name=value`.
 *
 * In the `--name value` form, the next token is the value unless it is another option of this script
 * (for example `--consumer`). So `--file --events.log` reads the file `--events.log`, while a bare
 * `--secret --consumer file` reports `secret` as an option without a value. Use `--secret=--consumer`
 * for a value that is an option name.
 *
 * @param array<int,string> $argv
 * @return array{0: array<string,string>, 1: list<string>} the values, and the options given without a value
 */
function parse(array $argv): array
{
    $knownOptions = [
        'secret',
        'data_plane_url',
        'file',
        'consumer',
        'ssl',
        'compress_request',
        'flush_at',
        'max_retries',
        'max_elapsed_retry_time',
        'max_blocking_retry_delay',
    ];
    $optionName = static function (string $token): ?string {
        if (strpos($token, '--') !== 0) {
            return null;
        }
        $name = substr($token, 2);
        $equals = strpos($name, '=');

        return $equals === false ? $name : substr($name, 0, $equals);
    };

    $values = [];
    $withoutValue = [];
    $count = count($argv);
    for ($i = 1; $i < $count; $i++) {
        $token = $argv[$i];
        $name = $optionName($token);
        if ($name === null || $name === '') {
            continue;
        }
        $equals = strpos($token, '=');
        if ($equals !== false) {
            $value = trim(substr($token, $equals + 1));
            if ($value === '') {
                $withoutValue[] = $name;
            } else {
                $values[$name] = $value;
            }
            continue;
        }
        $next = $argv[$i + 1] ?? null;
        if ($next === null || trim($next) === '' || in_array($optionName($next), $knownOptions, true)) {
            $withoutValue[] = $name;
            continue;
        }
        $values[$name] = trim($next);
        $i++;
    }

    return [$values, $withoutValue];
}
