<?php

namespace App\Channels\WhatsApp;

use App\Channels\ChannelApiException;
use App\Channels\Contracts\ChannelAdapter;
use App\Channels\Meta\MetaGraph;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Message;
use Symfony\Component\HttpFoundation\Response;

/**
 * WhatsApp Business Platform (Cloud API). The channel's external_id is the
 * phone number id; its credentials hold the business token issued to this
 * app for that WhatsApp Business Account.
 */
class WhatsAppCloudAdapter implements ChannelAdapter
{
    public function __construct(private MetaGraph $graph) {}

    public function canSend(): bool
    {
        return true;
    }

    public function send(Channel $channel, Contact $contact, Message $message): ?string
    {
        $to = preg_replace('/\D/', '', (string) ($contact->external_id ?: $contact->phone));
        if ($to === '') {
            throw new ChannelApiException('The customer has no WhatsApp number.', permanent: true);
        }

        $payload = ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to];

        $url = $message->media['url'] ?? null;
        if ($message->type === 'image' && $url) {
            $payload['type'] = 'image';
            $payload['image'] = array_filter(['link' => $url, 'caption' => $message->body ?: null]);
        } elseif ($message->type === 'template' && ! empty($message->media['template'])) {
            $payload['type'] = 'template';
            $payload['template'] = $message->media['template'];
        } else {
            $payload['type'] = 'text';
            $payload['text'] = ['body' => (string) $message->body, 'preview_url' => false];
        }

        $result = $this->graph->post("{$channel->external_id}/messages", $payload, $this->token($channel));

        return $result['messages'][0]['id'] ?? null;
    }

    public function media(Channel $channel, array $media): ?Response
    {
        $mediaId = $media['whatsapp_media_id'] ?? null;
        if (! $mediaId) {
            return null;
        }

        $token = $this->token($channel);
        $info = $this->graph->get($mediaId, [], $token);
        if (empty($info['url'])) {
            return null;
        }

        $file = $this->graph->download($info['url'], $token);

        return response($file->body(), 200, [
            'Content-Type' => $info['mime_type'] ?? ($file->header('Content-Type') ?: 'application/octet-stream'),
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function disconnect(Channel $channel): void
    {
        // The WhatsApp Business Account stays subscribed so other numbers on it
        // keep working; deactivating the channel stops Nexus from using it.
    }

    private function token(Channel $channel): string
    {
        $token = $channel->credentials['whatsapp_token'] ?? null;

        if (! $token) {
            throw new ChannelApiException('This WhatsApp number has no access token. Reconnect it in Channels.', permanent: true, reconnect: true);
        }

        return $token;
    }
}
