<?php

namespace App\Channels;

use RuntimeException;

/**
 * A provider API call failed.
 *
 * $permanent means retrying the same request cannot succeed (invalid token,
 * missing permission, recipient outside the messaging window...). Queue jobs
 * stop retrying on permanent errors. $reconnect means the channel's
 * credentials no longer work and the merchant has to reconnect it.
 */
class ChannelApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $httpStatus = null,
        public readonly ?string $providerCode = null,
        public readonly bool $permanent = false,
        public readonly bool $reconnect = false,
    ) {
        parent::__construct($message);
    }
}
