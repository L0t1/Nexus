<?php

namespace App\Channels;

/**
 * A delivery or read receipt for an outbound message.
 */
final class StatusUpdate
{
    public function __construct(
        public readonly string $externalMessageId,
        public readonly string $status,
        public readonly ?string $error = null,
    ) {}
}
