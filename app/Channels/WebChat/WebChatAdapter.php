<?php

namespace App\Channels\WebChat;

use App\Channels\Contracts\ChannelAdapter;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Message;
use Symfony\Component\HttpFoundation\Response;

/**
 * Website chat. Replies are stored in Nexus and the widget fetches them, so
 * "sending" only means the message is ready for the visitor.
 */
class WebChatAdapter implements ChannelAdapter
{
    public function canSend(): bool
    {
        return true;
    }

    public function send(Channel $channel, Contact $contact, Message $message): ?string
    {
        return null;
    }

    public function media(Channel $channel, array $media): ?Response
    {
        return null;
    }

    public function disconnect(Channel $channel): void {}
}
