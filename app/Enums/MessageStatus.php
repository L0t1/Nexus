<?php

namespace App\Enums;

enum MessageStatus: string
{
    /** Inbound message stored. */
    case Received = 'received';
    /** Outbound message waiting for the queue worker. */
    case Queued = 'queued';
    /** Accepted by the provider. */
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Read = 'read';
    case Failed = 'failed';
    /** Outbound note on a conversation with no provider (manual). Never leaves Nexus. */
    case Logged = 'logged';

    /** Provider status callbacks only ever move a message forward. */
    public function rank(): int
    {
        return match ($this) {
            self::Queued => 0,
            self::Failed => 1,
            self::Sent => 2,
            self::Delivered => 3,
            self::Read => 4,
            default => 0,
        };
    }
}
