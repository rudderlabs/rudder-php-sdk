<?php

declare(strict_types=1);

namespace Rudder;

use Rudder\Consumer\Consumer;
use Rudder\Consumer\File;
use Rudder\Consumer\QueueConsumer;

class Rudder
{
    private static ?Client $client = null;

    /**
     * Initializes the default client to use. Uses the libcurl consumer by default.
     *
     * @param string $writeKey your project's write key
     * @param array $options passed straight to the client; must include 'data_plane_url' for HTTP consumers
     *
     * @throws RudderException
     */
    public static function init(string $writeKey, array $options = []): void
    {
        self::assert($writeKey, 'Rudder::init() requires write key');

        $requiresDataPlaneUrl = self::consumerRequiresDataPlaneUrl($options['consumer'] ?? 'lib_curl');
        $hasDataPlaneUrl = array_key_exists('data_plane_url', $options);
        $hasHost = array_key_exists('host', $options);

        if ($hasHost && ($requiresDataPlaneUrl || $options['host'] !== null)) {
            $msg = 'WARNING: host option to be deprecated soon, please use new option data_plane_url';
            error_log('[Analytics] ' . $msg);
        }

        if ($requiresDataPlaneUrl) {
            if (!$hasDataPlaneUrl && !$hasHost) {
                throw new RudderException("Rudder::init() requires a non-empty 'data_plane_url' option");
            }

            $rawDataPlaneUrl = $hasDataPlaneUrl ? $options['data_plane_url'] : $options['host'];
            if (!is_string($rawDataPlaneUrl) || trim($rawDataPlaneUrl) === '') {
                throw new RudderException("Rudder::init() requires a non-empty 'data_plane_url' option");
            }

            $dataPlaneUrl = self::handleSSL(trim($rawDataPlaneUrl), (bool)($options['ssl'] ?? true));
            $options['data_plane_url'] = $dataPlaneUrl;
            $options['host'] = $dataPlaneUrl;
        } elseif (
            ($hasDataPlaneUrl && $options['data_plane_url'] !== null)
            || ($hasHost && $options['host'] !== null)
        ) {
            $rawDataPlaneUrl = ($hasDataPlaneUrl && $options['data_plane_url'] !== null)
                ? $options['data_plane_url']
                : $options['host'];
            if (!is_string($rawDataPlaneUrl) || trim($rawDataPlaneUrl) === '') {
                throw new RudderException("Rudder::init() requires a non-empty 'data_plane_url' option");
            }

            $dataPlaneUrl = self::handleSSL(trim($rawDataPlaneUrl), (bool)($options['ssl'] ?? true));
            $options['data_plane_url'] = $dataPlaneUrl;
            $options['host'] = $dataPlaneUrl;
        }

        self::$client = new Client($writeKey, $options);

        if (!function_exists('json_encode')) {
            throw new RudderException('Rudder needs the JSON PHP extension.');
        }
    }

    /**
     * Determine whether the selected consumer requires a data plane URL.
     *
     * Public so that the bundled CLI examples validate options with the same rule.
     *
     * @internal
     *
     * @param mixed $consumerType
     */
    public static function consumerRequiresDataPlaneUrl($consumerType): bool
    {
        if ($consumerType === 'file' || $consumerType === File::class) {
            return false;
        }

        if (
            is_string($consumerType)
            && class_exists($consumerType)
            && is_subclass_of($consumerType, Consumer::class)
            && !is_subclass_of($consumerType, QueueConsumer::class)
        ) {
            return false;
        }

        return true;
    }

    /**
     * Assert `value` or throw.
     *
     * @param mixed $value
     * @param string $msg
     *
     * @throws RudderException
     */
    private static function assert($value, string $msg): void
    {
        if (empty($value)) {
            throw new RudderException($msg);
        }
    }

    /**
     * Tracks a user action
     *
     * @param array $message
     * @return bool whether the track call succeeded
     *
     * @throws RudderException
     */
    public static function track(array $message): bool
    {
        self::checkClient();
        $event = !empty($message['event']);
        self::assert($event, 'Rudder::track() expects an event');
        self::validate($message, 'track');

        return self::$client->track($message);
    }

    /**
     * Check the client.
     *
     * @throws RudderException
     */
    private static function checkClient(): void
    {
        if (self::$client !== null) {
            return;
        }

        throw new RudderException('Rudder::init() must be called before any other tracking method.');
    }

    /**
     * Validate common properties.
     *
     * @param array $message
     * @param string $type
     *
     * @throws RudderException
     */
    public static function validate(array $message, string $type): void
    {
        $userId = (array_key_exists('userId', $message) && (string)$message['userId'] !== '');
        $anonId = !empty($message['anonymousId']);
        self::assert($userId || $anonId, "Rudder::$type() requires userId or anonymousId");
    }

    /**
     * Tags traits about the user.
     *
     * @param array $message
     * @return bool whether the call succeeded
     *
     * @throws RudderException
     */
    public static function identify(array $message): bool
    {
        self::checkClient();
        $message['type'] = 'identify';
        self::validate($message, 'identify');

        return self::$client->identify($message);
    }

    /**
     * Tags traits about the group.
     *
     * @param array $message
     * @return bool whether the group call succeeded
     *
     * @throws RudderException
     */
    public static function group(array $message): bool
    {
        self::checkClient();
        $groupId = !empty($message['groupId']);
        self::assert($groupId, 'Rudder::group() expects a groupId');
        self::validate($message, 'group');

        return self::$client->group($message);
    }

    /**
     * Tracks a page view
     *
     * @param array $message
     * @return bool whether the page call succeeded
     *
     * @throws RudderException
     */
    public static function page(array $message): bool
    {
        self::checkClient();
        self::validate($message, 'page');

        return self::$client->page($message);
    }

    /**
     * Tracks a screen view
     *
     * @param array $message
     * @return bool whether the screen call succeeded
     *
     * @throws RudderException
     */
    public static function screen(array $message): bool
    {
        self::checkClient();
        self::validate($message, 'screen');

        return self::$client->screen($message);
    }

    /**
     * Aliases the user id from a temporary id to a permanent one
     *
     * @param array $message
     * @return bool whether the alias call succeeded
     *
     * @throws RudderException
     */
    public static function alias(array $message): bool
    {
        self::checkClient();
        $userId = (array_key_exists('userId', $message) && (string)$message['userId'] !== '');
        $previousId = (array_key_exists('previousId', $message) && (string)$message['previousId'] !== '');
        self::assert($userId && $previousId, 'Rudder::alias() requires both userId and previousId');

        return self::$client->alias($message);
    }

    /**
     * Flush the client
     *
     * @throws RudderException
     */
    public static function flush(): bool
    {
        self::checkClient();

        return self::$client->flush();
    }

    /**
     * Return the active consumer instance.
     *
     * @throws RudderException
     */
    public static function getConsumer(): Consumer
    {
        self::checkClient();

        return self::$client->getConsumer();
    }

    /**
     * Return the outcome of the most recent delivery attempt or flush cycle.
     *
     * @throws RudderException
     */
    public static function getLastDeliveryOutcome(): ?DeliveryOutcome
    {
        self::checkClient();

        return self::$client->getLastDeliveryOutcome();
    }

    /**
     * Validate and normalize a data plane URL against the SSL setting.
     *
     * @throws RudderException
     */
    public static function validateDataPlaneUrl(string $data_plane_url, bool $ssl = true): string
    {
        return self::handleSSL($data_plane_url, $ssl);
    }

    /**
     *
     * Rudder
     * checks the dataplane url format only is ssl key is present
     * @param string $data_plane_url passed straight to the client
     * @param bool $ssl passed straight to the client
     *
     * @throws RudderException
     */
    private static function handleSSL(string $data_plane_url, bool $ssl): string
    {
        $trimmed = trim($data_plane_url);
        if ($trimmed === '' || preg_match('(^https?://$)i', $trimmed) === 1) {
            throw new RudderException("'data_plane_url' input is invalid");
        }

        $urlComponentArray = parse_url($trimmed);
        if (!is_array($urlComponentArray)) {
            throw new RudderException("'data_plane_url' input is invalid");
        }

        if (!(isset($urlComponentArray['scheme']))) {
            $trimmed = 'https://' . $trimmed;
        }

        if (filter_var($trimmed, FILTER_VALIDATE_URL)) {
            $protocol = 'https';
            if ($ssl === false) {
                $protocol = 'http';
            }
            $urlWithoutProtocol = self::handleUrl($trimmed, $protocol);
            return $urlWithoutProtocol;
        } else {
            // log error
            $errstr = ("'data_plane_url' input is invalid");
            throw new RudderException($errstr);
        }
    }

    /**
     *
     * Rudder
     * checks the dataplane url format only is ssl key is present
     * @param string $data_plane_url dataplane url entered in the init() function
     * @param string $protocol the protocol needs to be used according to the ssl configuration
     *
     * @throws RudderException
     */
    private static function handleUrl(string $data_plane_url, string $protocol): string
    {
        $urlComponentArray = parse_url($data_plane_url);
        if ($urlComponentArray['scheme'] == $protocol) {
            // if the protocol does not exist then error is not thrown, rather added with https:// later on
            return preg_replace('(^https?://)', '', $data_plane_url);
        } else {
            // log error
            $errstr = ('Data plane URL protocol and SSL option values are incompatible with each other');
            throw new RudderException($errstr);
        }
    }
}
