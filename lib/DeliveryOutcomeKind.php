<?php

declare(strict_types=1);

namespace Rudder;

/**
 * Caller-visible delivery outcome categories for SDK operations.
 */
enum DeliveryOutcomeKind: string
{
    case Success = 'success';
    case Terminal = 'terminal';
    case RetryExhausted = 'retry_exhausted';
    case RateLimited = 'rate_limited';
    case RetryableLater = 'retryable_later';
    case QueueFull = 'queue_full';
}
