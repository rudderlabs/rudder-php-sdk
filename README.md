<p align="center">
  <a href="https://rudderstack.com/">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="https://cdn.rudderlabs.com/brand/logo_watermark_dark.png">
      <img alt="RudderStack" width="512" src="https://cdn.rudderlabs.com/brand/logo_watermark_light.png">
    </picture>
  </a>
</p>

# What is RudderStack?

[![Ask DeepWiki](https://deepwiki.com/badge.svg)](https://deepwiki.com/rudderlabs/rudder-php-sdk)

[RudderStack](https://rudderstack.com/) is a **customer data pipeline** tool for collecting, routing and processing data
from your websites, apps, cloud tools, and data warehouse.

More information on RudderStack can be found [here](https://github.com/rudderlabs/rudder-server).

## Getting Started with PHP SDK

### Requirements

- PHP `>= 8.3` (`ext-json` required)
- Recommended extensions: `ext-curl` (for `lib_curl`), `ext-zlib` (for gzip request compression)

### Installation

Install `rudder-php-sdk` using [Composer](https://getcomposer.org/):

```sh
composer require rudderstack/rudder-php-sdk
```

For upgrading from v2.x, see [MIGRATION.md](./MIGRATION.md).

## Initialize the Client

```php
<?php

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use Rudder\Rudder;

Rudder::init('YOUR_WRITE_KEY', [
    'data_plane_url' => 'https://your-dataplane-url.example',
    'consumer'       => 'lib_curl',
    'debug'          => false,
    'max_queue_size' => 10000,
    'flush_at'       => 100,
]);
```

Or instantiate multiple clients independently with `new Rudder\Client(...)`.

## SDK Initialization options

Pass `$options` to `Rudder::init()` or `new Client()`. `data_plane_url` is required for HTTP consumers (`lib_curl`, `socket`, and `fork_curl`); all other options are optional:

| Name | Type | Default value | Description |
|:-----|:-----|:--------------|:------------|
| `consumer` | `string` | `lib_curl` | Delivery consumer (`lib_curl`, `socket`, `file`, or deprecated `fork_curl`). |
| `data_plane_url` | `string` | *Required* | Data plane URL for HTTP consumers. With `Rudder::init()`, use a bare host or `https://` when `ssl` is true (default). When `ssl` is false, include `http://`. With `new Client()`, `ssl` selects the protocol. A missing or empty endpoint throws `Rudder\RudderException`. |
| `debug` | `bool` | `false` | Logs consumer errors via `error_log()` (and runs deprecated `fork_curl` in the foreground when flushing). Does not change queueing; set `'flush_at' => 1` or call `Rudder::flush()` to send each event immediately. |
| `ssl` | `bool` | `true` | Use HTTPS/SSL for HTTP delivery. |
| `tls` | `bool\|string` | `''` | For `socket`, connect with `tls://` instead of `ssl://`. |
| `error_handler` | `callable` | `null` | Error callback `function (int $code, string $message): void` invoked on terminal, exhausted, transport, or queue-full failures. |
| `max_queue_size` | `int` | `10000` | Maximum number of events held in the in-memory queue (drops incoming events when full and reports `DeliveryOutcomeKind::QueueFull`). |
| `max_queue_size_bytes` | `int` | `33554432` | Maximum queued byte budget (32 MiB; drops incoming events when full and reports `DeliveryOutcomeKind::QueueFull`). |
| `max_item_size_bytes` | `int` | `32000` | Maximum serialized byte size of a single event (events must also fit inside the 512000-byte batch limit). |
| `flush_at` | `int` | `100` | Maximum number of events sent per batch request. |
| `flush_interval` | `int` | `10000` | Sleep duration in milliseconds between queued batches during `flush()` (minimum `1000`). |
| `compress_request` | `bool` | `true` | Gzip-compress batch request payloads (requires `ext-zlib`; supported on Data Plane 1.4.0+). |
| `timeout` | `int\|float` | `5` | Socket timeout in seconds for the `socket` consumer (bounded by remaining `max_elapsed_retry_time`). |
| `curl_timeout` | `int` | `0` | Transfer timeout in seconds for `lib_curl` (`0` bounds each attempt by remaining `max_elapsed_retry_time`). |
| `curl_connecttimeout` | `int` | `300` | Connect timeout in seconds for `lib_curl` (bounded by remaining `max_elapsed_retry_time`). |
| `filename` | `string` | `sys_get_temp_dir() . '/analytics.log'` | Log file path used by the `file` consumer. |
| `filepermissions` | `int` | `0644` | File mode applied when creating/opening the `file` consumer output file. |
| `max_retries` | `int` | `3` | Maximum retry attempts after the initial request (clamped to `0` to `10`). |
| `max_elapsed_retry_time` | `int` | `30000` | Cumulative monotonic elapsed budget in milliseconds across all attempts and waits for a batch (clamped to `100` to `300000`). |
| `retry_base_delay` | `int` | `100` | Initial exponential backoff delay in milliseconds (clamped to `10` to `30000`). |
| `max_retry_delay` | `int` | `30000` | Maximum exponential backoff delay in milliseconds (clamped to `retry_base_delay` to `300000`). |
| `retry_jitter_ratio` | `float` | `0.2` | Additive positive jitter ratio above the computed delay floor (clamped to `0.0` to `1.0`). |
| `max_blocking_retry_delay` | `int` | `5000` | Maximum blocking sleep in milliseconds for each individual retry or cooldown wait before deferring the batch (clamped to `100` to `300000`). Cumulative retry time is bounded by `max_elapsed_retry_time`. |
| `rate_limit_fallback_delay` | `int` | `1000` | Minimum delay floor in milliseconds for HTTP `429` responses without a valid integer `Retry-After` header (clamped to `0` to `300000`). |

> **Removed in v3.0.0:** `respect_retry_after` and `maximum_backoff_duration` were removed. Passing them logs a warning; `Retry-After` delay-seconds headers are always honored, and `max_retry_delay` caps exponential backoff.

## Delivery, Retry Behavior, and Consumers

- **HTTP Classification**:
  - `2xx`: Delivery succeeds.
  - `3xx`, `400`, `401`, `403`, `404`, `415`, `422`, and single-event `413`: Terminal (not retried).
  - Multi-event `413`: Splits the batch in half recursively without adding retry headers and drops single oversized items.
  - `429`: Retried within budget while honoring non-negative integer `Retry-After` (delay-seconds only; HTTP-date headers fall back to `rate_limit_fallback_delay` / backoff). Triggers an in-process cooldown scoped by `writeKey` and `data_plane_url`.
  - Unknown `4xx`, `5xx`, and network/timeout errors: Bounded retries with exponential backoff and positive jitter (`>= floor`).
  - Once status line and headers are received, classification completes even if the response body stream truncates early.
- **Retry Headers & Identity**: Retries preserve existing event `messageId` values and emit `Rsa-Retry-Attempt`, `Rsa-Since-Last-Attempt`, `Rsa-Since-First-Attempt`, and `Rsa-Retry-Reason` on retry attempts only.
- **Deferred Batches & PHP-FPM Shutdown**: Deferred batches live only in the consumer's memory. When a wait exceeds `max_blocking_retry_delay`, deferral across later `flush()` calls helps long-lived workers and CLI scripts. Under request-scoped runtimes such as PHP-FPM, `__destruct()` discards any deferred batches that still cannot be sent within `max_blocking_retry_delay` and reports each discarded batch to `error_handler`. To recover unsent events before request teardown (for example, to persist them to an external queue), inspect `Rudder::getConsumer()` and call `drainPendingMessages()` on a `QueueConsumer`.
- **Consumers**: `lib_curl` (default) and `socket` implement the full retry and outcome specification synchronously within `flush()`. `file` writes batches locally. `fork_curl` is `@deprecated` in 3.0.0 (scheduled for removal in 4.0.0) because detached shell `curl` execution cannot satisfy full retry, cooldown, or `413` splitting semantics.

## Send Events

```php
<?php

use Rudder\Consumer\QueueConsumer;
use Rudder\DeliveryOutcomeKind;
use Rudder\Rudder;

$accepted = Rudder::track([
    'userId'     => 'f4ca124298',
    'event'      => 'Signed Up',
    'messageId'  => 'signup-001', // Preserved unchanged across retries
    'properties' => [
        'plan' => 'Enterprise',
    ],
]);

if (!$accepted && Rudder::getLastDeliveryOutcome()?->kind === DeliveryOutcomeKind::QueueFull) {
    // Queue reached max_queue_size or max_queue_size_bytes; incoming event was dropped.
}

$flushed = Rudder::flush();
$outcome = Rudder::getLastDeliveryOutcome();

if ($outcome !== null && $outcome->kind !== DeliveryOutcomeKind::Success) {
    // Inspect $outcome->kind, $outcome->reason, $outcome->statusCode,
    // $outcome->attempts, $outcome->elapsedMs, $outcome->retryAfterMs, $outcome->nextDelayMs
    $consumer = Rudder::getConsumer();
    if ($consumer instanceof QueueConsumer) {
        // Recover queued and deferred messages before PHP-FPM request teardown if needed.
        $pending = $consumer->drainPendingMessages();
    }
}
```

For HTTP failures, `$outcome->statusText` contains the reason phrase when the server sends one.
`$outcome->serverMessage` contains the JSON string field `message` or the available UTF-8 response text.
Both transports use at most the first 65,536 body bytes. An empty body or a prefix with invalid UTF-8
leaves `serverMessage` null. The `error_handler` callback receives the raw body prefix when available
and the status text when the body is empty.

### Accessing the Active Consumer (`Rudder::getConsumer()`)

Use `Rudder::getConsumer()` (or `$client->getConsumer()`) to inspect the active `Rudder\Consumer` instance directly. For `QueueConsumer` implementations (`lib_curl`, `socket`, `fork_curl`), you can call:

- `$consumer->drainPendingMessages()`: Removes and returns all queued and deferred messages (for example, to hand off to a durable queue before PHP-FPM teardown).
- `$consumer->getDeliveredItemCount()`: Returns the total count of items acknowledged with HTTP `2xx`.
- `$consumer->trackDeliveredMessageIds()` / `$consumer->drainDeliveredMessageIds()`: Opt in to tracking acknowledged `messageId` values and draining them for reconciliation.

## Acknowledgements

This project is a fork of [analytics-php](https://github.com/segmentio/analytics-php) by [segmentio].

## Contact Us

If you come across any issues while configuring or using this SDK, feel free to start a conversation on our
[Slack](https://resources.rudderstack.com/join-rudderstack-slack) channel. We will be happy to help you.
