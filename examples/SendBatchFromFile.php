<?php

declare(strict_types=1);

use Ramsey\Uuid\Uuid;
use Rudder\Consumer\QueueConsumer;
use Rudder\DeliveryOutcome;
use Rudder\DeliveryOutcomeKind;
use Rudder\Rudder;

/**
 * Require Composer autoloader.
 */
require __DIR__ . '/../vendor/autoload.php';

$args = parse($argv);

if (!isset($args['secret'])) {
    die('--secret must be given');
}
if (!isset($args['file'])) {
    die('--file must be given');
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

$contents = file_get_contents($file);
$lines = explode("\n", $contents === false ? '' : $contents);

$records = [];
$indicesByMessageId = [];
foreach ($lines as $rawLine) {
    $trimmedLine = trim($rawLine);
    if ($trimmedLine === '') {
        continue;
    }

    $payload = json_decode($trimmedLine, true);
    if (!is_array($payload) || !isset($payload['type']) || !is_string($payload['type'])) {
        continue;
    }

    if (!isset($payload['messageId']) || !is_string($payload['messageId']) || trim($payload['messageId']) === '') {
        $payload['messageId'] = Uuid::uuid4()->toString();
        $encodedLine = json_encode($payload);
        $preservedLine = $encodedLine !== false ? $encodedLine : $trimmedLine;
    } else {
        $preservedLine = $trimmedLine;
    }

    $dt = new DateTime((string)($payload['timestamp'] ?? 'now'));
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
$hadError = false;

$error_handler = static function ($code, $msg) use (&$hadError): void {
    $hadError = true;
    fwrite(STDERR, "$code: $msg\n");
};

$initOptions = [
    'ssl' => ($args['ssl'] ?? 'true') !== 'false',
    'compress_request' => ($args['compress_request'] ?? 'true') !== 'false',
    'data_plane_url' => $args['data_plane_url'] ?? 'hosted.rudderlabs.com',
    'debug' => true,
    'error_handler' => $error_handler,
];

foreach (['consumer', 'flush_at', 'max_retries', 'max_elapsed_retry_time', 'max_blocking_retry_delay'] as $optKey) {
    if (isset($args[$optKey])) {
        $initOptions[$optKey] = $optKey === 'consumer' ? $args[$optKey] : (int)$args[$optKey];
    }
}

Rudder::init($args['secret'], $initOptions);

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

$consumer = Rudder::getConsumer();
$pendingMessages = $consumer instanceof QueueConsumer ? $consumer->drainPendingMessages() : [];
$successful = $consumer instanceof QueueConsumer
    ? $consumer->getDeliveredItemCount()
    : (($finalFlushSucceeded && !$hadError) ? $total : 0);

$undeliveredIndices = [];
foreach ($pendingMessages as $pendingMessage) {
    if (!is_array($pendingMessage)) {
        continue;
    }
    $mid = isset($pendingMessage['messageId']) ? (string)$pendingMessage['messageId'] : '';
    if ($mid !== '' && !empty($indicesByMessageId[$mid])) {
        $matchedIdx = array_shift($indicesByMessageId[$mid]);
        $undeliveredIndices[$matchedIdx] = true;
    }
}

for ($idx = $nextIndex; $idx < $total; $idx++) {
    $undeliveredIndices[$idx] = true;
}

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

@unlink($file);

print("sent $successful from $total requests successfully\n");
exit(($undeliveredIndices === [] && $finalFlushSucceeded && !$hadError) ? 0 : 1);

function isDeferredOutcome(?DeliveryOutcome $outcome): bool
{
    return $outcome !== null
        && (
            $outcome->kind === DeliveryOutcomeKind::RetryableLater
            || $outcome->kind === DeliveryOutcomeKind::RateLimited
        );
}

/**
 * Parse CLI flags (--key value).
 *
 * @param array<int,string> $argv
 * @return array<string,string>
 */
function parse(array $argv): array
{
    $ret = [];

    foreach ($argv as $i => $iValue) {
        $arg = $iValue;
        if (strpos($arg, '--') !== 0 || !isset($argv[$i + 1])) {
            continue;
        }
        $ret[substr($arg, 2)] = trim($argv[$i + 1]);
    }

    return $ret;
}
