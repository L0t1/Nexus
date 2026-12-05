<?php

namespace App\Channels\Contracts;

use App\Channels\ChannelApiException;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Message;
use Symfony\Component\HttpFoundation\Response;

/**
 * One implementation per provider. Adapters translate between Nexus
 * messages and the provider API; they never decide business logic.
 */
interface ChannelAdapter
{
    /** Whether Nexus can send messages through this channel at all. */
    public function canSend(): bool;

    /**
     * Deliver an outbound message. Returns the provider message id when
     * the provider gives one.
     *
     * @throws ChannelApiException
     */
    public function send(Channel $channel, Contact $contact, Message $message): ?string;

    /**
     * Stream inbound media (images, voice notes...) through the server so
     * provider tokens never reach the browser. Null when the media is
     * already a public URL or unavailable.
     */
    public function media(Channel $channel, array $media): ?Response;

    /** Remove provider-side configuration when the merchant disconnects. Must not throw. */
    public function disconnect(Channel $channel): void;
}
