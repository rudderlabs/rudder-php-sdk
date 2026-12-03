<?php

declare(strict_types=1);

use Rudder\Rudder;

/**
 * require client
 */

require __DIR__ . '/../vendor/autoload.php';

/**
 * Args
 */

$args = parse($argv);

/**
 * Make sure both are set
 */

if (!isset($args['secret'])) {
    die('--secret must be given');
}
if (!isset($args['file'])) {
    die('--file must be given');
}

$file = $args['file'];
if ($file[0] !== '/') {
    $file = __DIR__ . 'SendBatchFromFile.php/' . $file;
}

/**
 * Rename the file so we don't write the same calls
 * multiple times
 */

$dir = dirname($file);
$old = $file;
$file = $dir . '/analytics-' . mt_rand() . '.log';

if (!file_exists($old)) {
    print("file: $old does not exist");
    exit(0);
}

if (!rename($old, $file)) {
    print("error renaming from $old to $file\n");
    exit(1);
}

/**
 * File contents.
 */

$contents = file_get_contents($file);
$lines = explode("\n", $contents);

/**
 * Initialize the client.
 */

$error_handler = static function ($code, $msg) {
    print("$code: $msg\n");
    exit(1);
};

Rudder::init($args['secret'], [
    'ssl' => $args['ssl'] != 'false',
    'compress_request' => $args['compress_request'] != 'false',
    'data_plane_url' => $args['data_plane_url'],
    'debug' => true,
    'error_handler' => $error_handler,
]);

/**
 * Payloads
 */

$total = 0;
$successful = 0;
foreach ($lines as $line) {
    if (!trim($line)) {
        continue;
    }
    $total++;
    $payload = json_decode($line, true);
    $dt = new DateTime($payload['timestamp']);
    $ts = (float)($dt->getTimestamp() . '.' . $dt->format('u'));
    $payload['timestamp'] = date('c', (int)$ts);
    $type = $payload['type'];
    $currentBatch[] = $payload;
    // flush before batch gets too big
    $encodedBatch = json_encode(['batch' => $currentBatch, 'sentAt' => date('c')]);
    if ($encodedBatch !== false && strlen($encodedBatch) >= 512000) {
        $libCurlResponse = Rudder::flush();
        if ($libCurlResponse) {
            $successful += count($currentBatch) - 1;
            //} else {
            // todo: maybe write batch to analytics-error.log for more controlled errorhandling
        }
        $currentBatch = [];
    }
    $payload['timestamp'] = $ts;
    call_user_func([Rudder::class, $type], $payload);
}

$libCurlResponse = Rudder::flush();
if ($libCurlResponse) {
    $successful += $total - $successful;
}
unlink($file);

/**
 * Sent
 */

print("sent $successful from $total requests successfully");
exit(0);

/**
 * Parse arguments
 */

function parse($argv): array
{
    $ret = [];

    foreach ($argv as $i => $iValue) {
        $arg = $iValue;
        if (strpos($arg, '--') !== 0) {
            continue;
        }
        $ret[substr($arg, 2, strlen($arg))] = trim($argv[++$i]);
    }

    return $ret;
}
