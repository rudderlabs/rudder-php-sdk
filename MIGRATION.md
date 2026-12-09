# Migrating from RudderStack PHP SDK 2.x to 3.0

RudderStack PHP SDK `v3.0.0` raises the runtime floor to PHP 8.3, requires an explicit `data_plane_url` (removing the `hosted.rudderlabs.com` default), implements the unified RudderStack `http-error-retry` specification across `lib_curl` and `socket`, adds structured delivery outcomes (`DeliveryOutcome`), enforces strict drop-newest queue-full reporting, and deprecates `fork_curl` for removal in v4.0.

For general setup and options, see [README.md](./README.md).

---

## 1. Runtime, Initialization & Dependency Requirements

| Change | 2.x | 3.0 | Action Needed |
|:-------|:----|:----|:--------------|
| Minimum PHP version | `^7.4 \|\| ^8.0` | `^8.3` | Upgrade PHP runtime to PHP 8.3 to 8.5. |
| `data_plane_url` | Defaulted to `hosted.rudderlabs.com` | **Required** for HTTP consumers | Pass `data_plane_url` explicitly in `Rudder::init()` and `new Client()`. Both entry points accept the deprecated `host` alias when `data_plane_url` is omitted or null. An empty string is invalid even with a valid `host`. |
| `vlucas/phpdotenv` | Required (`require`) | Dev-only (`require-dev`) | Require `vlucas/phpdotenv` in your application if your app loads `.env` files itself. |
| `Rudder\Test\` namespace | `autoload` | `autoload-dev` | No impact in application code; test classes are autoloaded only in dev installs. |

---

## 2. Retry Configuration Changes

All retry options are now validated and clamped to SDK-owned bounds in `Rudder\Retry\RetryConfig`:

| Option | 2.x Default & Bounds | 3.0 Default & Clamped Bounds | Notes |
|:-------|:---------------------|:-----------------------------|:------|
| `max_retries` | `3` (`>= 0`, no upper bound) | `3` (`0` to `10`) | Maximum retries after the initial request attempt; values above `10` now clamp to `10`. |
| `max_elapsed_retry_time` | *Not available* | `30000` (`100` to `300000` ms) | Cumulative monotonic elapsed budget across all attempts and waits for one batch delivery lifecycle. |
| `retry_base_delay` | `100` (`>= 0`, no upper bound) | `100` (`10` to `30000` ms) | Initial exponential backoff base delay; minimum rises from `0` to `10` ms and values above `30000` clamp to `30000`. |
| `max_retry_delay` | `30000` (`>= 0`, no upper bound) | `30000` (`retry_base_delay` to `300000` ms) | Caps exponential backoff (`>= retry_base_delay`); never shortens a server `Retry-After` floor. |
| `retry_jitter_ratio` | `0.2` (`0.0` to `1.0`, positive additive) | `0.2` (`0.0` to `1.0`, positive additive) | Adds jitter above the delay floor (`floor + floor * ratio * u`, `u` in `[0, 1]`); non-finite `NAN` values clamp to `0.0`. |
| `max_blocking_retry_delay` | *Not available* | `5000` (`100` to `300000` ms) | Maximum blocking sleep for each individual retry or cooldown wait before deferring with `RetryableLater` or `RateLimited`. |
| `rate_limit_fallback_delay` | *Not available* | `1000` (`0` to `300000` ms) | Minimum delay floor when HTTP `429` lacks a valid integer `Retry-After`. |
| `respect_retry_after` | `true` (`bool`, delay-seconds or HTTP-date) | **Removed** | Delay-seconds `Retry-After` is always honored; passing this option logs a warning (`error_log`). |
| `maximum_backoff_duration` | `30000` (`>= 0`, no upper bound) | **Removed** | Replaced by `max_retry_delay`; passing this option logs a warning (`error_log`). |

### Configuration Before and After

**2.x:**

```php
Rudder::init('YOUR_WRITE_KEY', [
    'consumer'                 => 'fork_curl',
    'respect_retry_after'      => false,
    'maximum_backoff_duration' => 60000,
    'max_retries'              => 50,
]);
```

**3.0:**

```php
Rudder::init('YOUR_WRITE_KEY', [
    'data_plane_url'            => 'https://your-dataplane-url.example',
    'consumer'                  => 'lib_curl',
    'max_retries'               => 5,
    'max_elapsed_retry_time'    => 30000,
    'retry_base_delay'          => 100,
    'max_retry_delay'           => 30000,
    'retry_jitter_ratio'        => 0.2,
    'max_blocking_retry_delay'  => 5000,
    'rate_limit_fallback_delay' => 1000,
]);
```

---

## 3. HTTP Classification, Retry & Backoff Behavior

1. **Terminal vs. Retryable Status Codes**:
   - **Success**: `2xx`
   - **Terminal (never retried)**: `3xx` (`protocol-incompatible`), `400`, `401`, `403`, `404`, `415`, `422`, and single-event `413` (`payload-too-large`).
   - **Batch splitting (`413`)**: Multi-event `413` responses split the batch in half recursively without adding retry headers to split sub-batches. Single oversized events are dropped and reported.
   - **Retryable**: `429` (`server-429`), unknown `4xx` (`server-<code>`), `5xx` (`server-<code>`), `client-timeout`, `client-network`, and `client-unknown`.
2. **`Retry-After` Parsing**:
   - Only non-negative integer delay-seconds (e.g., `Retry-After: 120`) are parsed as a delay floor in milliseconds.
   - HTTP-date values, negative numbers, decimals, and unparseable values are ignored; the SDK falls back to `rate_limit_fallback_delay` / exponential backoff.
   - Server `Retry-After` delays are never shortened below the requested floor (`max(backoff, retryAfter)`).
3. **Elapsed & Blocking Budgets**:
   - Attempt timeouts (`CURLOPT_TIMEOUT_MS`, `CURLOPT_CONNECTTIMEOUT_MS`, and socket stream timeouts) are clamped to the batch's remaining `max_elapsed_retry_time`, and deferred batches retain the deadline established on their first HTTP attempt.
   - `max_blocking_retry_delay` limits each individual retry or cooldown sleep (not cumulative sleep across `flush()`). When a single wait exceeds `max_blocking_retry_delay`, `flush()` stops blocking, preserves the deferred batch in memory, and sets the last delivery outcome to `RateLimited` or `RetryableLater`.
   - **In-memory deferral & PHP-FPM teardown**: Deferred batches exist only in the consumer's in-memory state. During shutdown, `__destruct()` clears any deferred batches whose remaining wait still exceeds `max_blocking_retry_delay` and reports each discarded batch to `error_handler`. As a result, cross-flush deferral only helps long-lived workers or CLI scripts; under PHP-FPM, call `Rudder::getConsumer()->drainPendingMessages()` (when the consumer is a `QueueConsumer`) before request teardown if you need to persist or re-queue unsent events.
   - `max_elapsed_retry_time` bounds cumulative elapsed time across a batch's delivery lifecycle (default `30000` ms to protect request-scoped PHP web requests; long-lived workers can configure up to `300000` ms). If a wait or retry attempt cannot complete before that deadline, retrying stops with `RetryExhausted`.
4. **In-Process `429` Cooldown**:
   - HTTP `429` records an in-process cooldown keyed by `writeKey` + normalized `data_plane_url` (case-insensitive scheme and hostname, case-sensitive path).
   - Follow-up calls during an active cooldown beyond `max_blocking_retry_delay` return `false` (`RateLimited`, `attempts = 0`) without issuing extra HTTP requests or advancing attempt counters.
   - Long-lived worker test suites can reset cooldown state via `Rudder\Consumer\QueueConsumer::resetCooldowns()`.
5. **Status/Headers-First Completion & Event Identity**:
   - Both `lib_curl` and `socket` classify responses once HTTP status and headers arrive, even if the response body closes prematurely.
   - Events retain their `messageId` unchanged across retries, and retry attempts send `Rsa-Retry-Attempt`, `Rsa-Since-Last-Attempt`, `Rsa-Since-First-Attempt`, and `Rsa-Retry-Reason` headers (absent on initial attempt `0`).

---

## 4. Structured Delivery Outcomes & Consumer Inspection

In 2.x, callers only observed a `bool` return value from `flush()` or synchronous calls. In 3.0, callers can inspect detailed metadata via `Rudder::getLastDeliveryOutcome()` (or `$client->getLastDeliveryOutcome()` / `$consumer->getLastDeliveryOutcome()`), and access the underlying consumer via `Rudder::getConsumer()` (or `$client->getConsumer()`):

Check `DeliveryOutcomeKind::QueueFull` immediately after an event call returns `false`, because a later successful `flush()` overwrites the last delivery outcome:

```php
<?php

use Rudder\Consumer\QueueConsumer;
use Rudder\DeliveryOutcomeKind;
use Rudder\Rudder;

$accepted = Rudder::track([
    'userId' => 'user-123',
    'event'  => 'Order Completed',
]);

if (!$accepted) {
    $enqueueOutcome = Rudder::getLastDeliveryOutcome();
    if ($enqueueOutcome?->kind === DeliveryOutcomeKind::QueueFull) {
        error_log("Queue full ({$enqueueOutcome->reason}); incoming event dropped");
    }
}

$ok = Rudder::flush();
$outcome = Rudder::getLastDeliveryOutcome();

if (!$ok && $outcome !== null) {
    match ($outcome->kind) {
        DeliveryOutcomeKind::Terminal       => error_log("Terminal failure ({$outcome->reason}, HTTP {$outcome->statusCode})"),
        DeliveryOutcomeKind::RateLimited    => error_log("Rate limited; next delay {$outcome->nextDelayMs}ms"),
        DeliveryOutcomeKind::RetryableLater => error_log("Deferred; next delay {$outcome->nextDelayMs}ms"),
        DeliveryOutcomeKind::RetryExhausted => error_log("Exhausted {$outcome->attempts} attempts in {$outcome->elapsedMs}ms"),
        DeliveryOutcomeKind::QueueFull      => error_log("Queue full ({$outcome->reason}); incoming event dropped"),
        DeliveryOutcomeKind::Success        => null,
    };

    // Recover queued and deferred messages before PHP-FPM request teardown if needed:
    $consumer = Rudder::getConsumer();
    if ($consumer instanceof QueueConsumer) {
        $pendingMessages = $consumer->drainPendingMessages();
    }
}
```

Available properties on `Rudder\DeliveryOutcome`:
- `kind`: `Rudder\DeliveryOutcomeKind` (`Success`, `QueueFull`, `Terminal`, `RetryExhausted`, `RateLimited`, `RetryableLater`)
- `reason`: `?string` (e.g., `'queue-full'`, `'bad-request'`, `'invalid-write-key'`, `'server-429'`, `'server-503'`, `'client-timeout'`, or `null` on success)
- `statusCode`: `?int`
- `attempts`: `int` (total HTTP attempts made in that delivery lifecycle; `0` for `QueueFull` drops)
- `elapsedMs`: `int`
- `retryAfterMs`: `?int` (parsed integer `Retry-After` header in milliseconds when present, or `null`)
- `nextDelayMs`: `?int` (selected wait or remaining cooldown in milliseconds when deferred due to `RateLimited` or `RetryableLater`)

---

## 5. Consumer Changes (`fork_curl` Deprecation)

- **`fork_curl` is `@deprecated` in v3.0.0 and scheduled for removal in v4.0.0.** Because `fork_curl` shells out to a detached background `curl` command, it cannot inspect headers incrementally, honor `Rsa-*` retry metadata headers, split `413` batches, enforce process-wide `429` cooldowns, or populate accurate `DeliveryOutcome` results. It remains in 3.0 for backwards compatibility (passing `--retry` and `--retry-max-time` from bounded `RetryConfig`).
- **Recommended replacement**: Switch `'consumer' => 'lib_curl'` (default) or `'socket'` (when `ext-curl` is unavailable), or `'file'` for log-shipping pipelines.
