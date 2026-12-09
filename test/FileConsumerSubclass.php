<?php

declare(strict_types=1);

namespace Rudder\Test;

use Rudder\Consumer\File;

/**
 * A custom file consumer. The SDK and the CLI must not require a data plane URL for it.
 */
class FileConsumerSubclass extends File
{
}
