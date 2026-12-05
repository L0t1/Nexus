<?php

namespace App\Channels;

use App\Models\Channel;
use Carbon\CarbonImmutable;

/**
 * A customer message normalised from any provider payload.
 */
final class InboundMessage
{
    public function __construct(
        public readonly Channel $channel,
        /** Provider id of the customer (PSID, IGSID, WhatsApp wa_id, Telegram chat id, web visitor id). */
        public readonly string $senderId,
        /** Provider message id; the idempotency key together with the channel. */
        public readonly string $externalMessageId,
        public readonly string $type = 'text',
        public readonly ?string $text = null,
        /** Provider-specific media reference. Never contains credentials. */
        public readonly ?array $media = null,
        public readonly ?string $senderName = null,
        public readonly ?string $senderPhone = null,
        public readonly ?CarbonImmutable $sentAt = null,
        /** Conversation key, when it differs from the sender (defaults to senderId). */
        public readonly ?string $threadId = null,
    ) {}

    public function threadKey(): string
    {
        return $this->threadId ?? $this->senderId;
    }
}
