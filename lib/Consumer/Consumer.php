<?php

declare(strict_types=1);

namespace Rudder\Consumer;

use Rudder\DeliveryOutcome;

abstract class Consumer
{
    protected string $type = 'Consumer';

    /**
     * @var array<string,mixed>
     */
    protected array $options;
    protected string $secret;
    protected ?DeliveryOutcome $lastDeliveryOutcome = null;

    /**
     * Store our secret and options as part of this consumer
     * @param string $secret
     * @param array $options
     */
    public function __construct(string $secret, array $options = [])
    {
        $this->secret = $secret;
        $this->options = $options;
    }

    /**
     * Tracks a user action
     *
     * @param array $message
     * @return bool whether the track call succeeded
     */
    abstract public function track(array $message): bool;

    /**
     * Tags traits about the user.
     *
     * @param array $message
     * @return bool whether the identify call succeeded
     */
    abstract public function identify(array $message): bool;

    /**
     * Tags traits about the group.
     *
     * @param array $message
     * @return bool whether the group call succeeded
     */
    abstract public function group(array $message): bool;

    /**
     * Tracks a page view.
     *
     * @param array $message
     * @return bool whether the page call succeeded
     */
    abstract public function page(array $message): bool;

    /**
     * Tracks a screen view.
     *
     * @param array $message
     * @return bool whether the group call succeeded
     */
    abstract public function screen(array $message): bool;

    /**
     * Aliases from one user id to another
     *
     * @param array $message
     * @return bool whether the alias call succeeded
     */
    abstract public function alias(array $message): bool;

    /**
     * Getter method for consumer type.
     *
     * @return string
     */
    public function getConsumer(): string
    {
        return $this->type;
    }

    /**
     * Return the outcome of the most recent delivery attempt or flush cycle.
     */
    public function getLastDeliveryOutcome(): ?DeliveryOutcome
    {
        return $this->lastDeliveryOutcome;
    }

    /**
     * On an error, try and call the error handler, if debugging output to
     * error_log as well.
     * @param int $code
     * @param string | array $msg
     */
    protected function handleError(int $code, $msg): void
    {
        $message = is_array($msg) ? (join(' ', $msg) ?? '') : $msg;
        if (isset($this->options['error_handler'])) {
            $handler = $this->options['error_handler'];
            $handler($code, $message);
        }

        if ($this->debug()) {
            error_log('[Analytics][' . $this->type . '] ' . $message);
        }
    }

    /**
     * Check whether debug mode is enabled
     * @return bool
     */
    protected function debug(): bool
    {
        return $this->options['debug'] ?? false;
    }
}
