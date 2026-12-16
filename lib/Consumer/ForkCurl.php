<?php

declare(strict_types=1);

namespace Rudder\Consumer;

/**
 * @deprecated Deprecated in 3.0.0 because background curl execution cannot satisfy the full
 * RudderStack HTTP retry specification. Use the "lib_curl" consumer instead.
 */
class ForkCurl extends QueueConsumer
{
    protected string $type = 'ForkCurl';

    /**
     * Make an async request to our API. Fork a curl process, immediately send
     * to the API. If debug is enabled, we wait for the response.
     *
     * In background mode the shell exit status only confirms that curl started,
     * so the delivered item count does not change. In debug mode the count
     * changes only when the response status is 2xx.
     *
     * @param array $messages array of all the messages to send
     * @return bool whether the request succeeded, or in background mode whether curl started
     */
    public function flushBatch(array $messages): bool
    {
        $body = $this->payload($messages);
        $payload = json_encode($body);
        $isSingleEventBatch = count($messages) === 1;

        // Escape for shell usage.
        $payload = escapeshellarg($payload);
        $secret = escapeshellarg($this->secret);

        $path = '/v1/batch';
        $url = $this->protocol . $this->host . $path;

        $retryMaxTime = $this->retryMaxTimeSeconds();
        $maxRetries = $this->retryConfig->maxRetries;
        $cmd = 'curl --fail'
            . " --retry $maxRetries"
            . ' --retry-delay 0'
            . " --retry-max-time $retryMaxTime"
            . " -u $secret: -X POST -H 'Content-Type: application/json'";

        $tmpfname = '';
        if ($this->compress_request) {
            // Compress request to file
            $tmpfname = tempnam('/tmp', 'forkcurl_');
            $cmd2 = 'echo ' . $payload . ' | gzip > ' . $tmpfname;
            exec($cmd2, $output, $exit);

            if ($exit !== 0) {
                $output = implode(PHP_EOL, $output);
                $this->lastDeliveryOutcome = null;
                $this->handleError($exit, $output);
                return false;
            }

            $cmd .= " -H 'Content-Encoding: gzip'";

            $cmd .= " --data-binary '@" . $tmpfname . "'";
        } else {
            $cmd .= ' -d ' . $payload;
        }

        $cmd .= ' ' . escapeshellarg($url);

        // Verify payload size is below 512KB
        if (strlen($payload) >= 500 * 1024) {
            $msg = 'Payload size is larger than 512KB';
            error_log('[Analytics][' . $this->type . '] ' . $msg);
            $this->lastDeliveryOutcome = null;

            return false;
        }

        // Send user agent in the form of {library_name}/{library_version} as per RFC 7231.
        $library = $messages[0]['context']['library'];
        $libName = $library['name'];
        $libVersion = $library['version'];
        $cmd .= ' -H ' . escapeshellarg("User-Agent: $libName/$libVersion");

        // Add AnonymousId request header as required from server in order to retain event ordering
        if ($isSingleEventBatch) {
            $anonymousIdRequestHeader = '';
            if (!empty($messages[0]['userId'])) {
                $anonymousIdRequestHeader = $messages[0]['userId'];
            } elseif (!empty($messages[0]['anonymousId'])) {
                $anonymousIdRequestHeader = $messages[0]['anonymousId'];
            }

            if (!empty($anonymousIdRequestHeader)) {
                $encodedAnonymousId = base64_encode($anonymousIdRequestHeader);
                $cmd .= " -H 'AnonymousId: $encodedAnonymousId'";
            }
        }

        $waitForResponse = $this->debug();
        if ($waitForResponse) {
            // Print only the final HTTP status code so the response can confirm delivery.
            $cmd .= " --silent --show-error --output /dev/null --write-out '%{http_code}'";
        } else {
            $cmd .= ' > /dev/null 2>&1 &';
        }

        $output = [];
        exec($cmd, $output, $exit);

        if ($tmpfname !== '') {
            unlink($tmpfname);
        }

        if ($exit !== 0) {
            $this->lastDeliveryOutcome = null;
            $this->handleError($exit, implode(PHP_EOL, $output));

            return false;
        }

        if (!$waitForResponse) {
            return true;
        }

        $statusCode = (int)trim((string)end($output));
        if (!$this->isSuccessStatusCode($statusCode)) {
            $this->lastDeliveryOutcome = null;
            $this->handleError($statusCode, "Unexpected HTTP status code $statusCode");

            return false;
        }

        $this->recordDeliveredMessages($messages);

        return true;
    }
}
