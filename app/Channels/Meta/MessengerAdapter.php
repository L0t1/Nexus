<?php

namespace App\Channels\Meta;

use App\Channels\ChannelApiException;
use App\Channels\Contracts\ChannelAdapter;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Message;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Facebook Messenger and Instagram messaging through a Facebook Page.
 * Both use the Page access token and the Send API.
 */
class MessengerAdapter implements ChannelAdapter
{
    public function __construct(private MetaGraph $graph) {}

    public function canSend(): bool
    {
        return true;
    }

    public function send(Channel $channel, Contact $contact, Message $message): ?string
    {
        $token = $this->token($channel);

        $payload = [
            'recipient' => ['id' => $contact->external_id],
            'messaging_type' => 'RESPONSE',
        ];

        $url = $message->media['url'] ?? null;
        if ($message->type === 'image' && $url) {
            $payload['message'] = ['attachment' => ['type' => 'image', 'payload' => ['url' => $url, 'is_reusable' => true]]];
        } else {
            $payload['message'] = ['text' => (string) $message->body];
        }

        $result = $this->graph->post('me/messages', $payload, $token);

        // An image with a caption is two Messenger messages.
        if ($message->type === 'image' && $url && filled($message->body)) {
            $this->graph->post('me/messages', [
                'recipient' => ['id' => $contact->external_id],
                'messaging_type' => 'RESPONSE',
                'message' => ['text' => (string) $message->body],
            ], $token);
        }

        return $result['message_id'] ?? null;
    }

    public function media(Channel $channel, array $media): ?Response
    {
        return null; // Meta sends public CDN URLs for Messenger and Instagram attachments.
    }

    public function disconnect(Channel $channel): void
    {
        if ($channel->platform !== 'facebook') {
            return;
        }

        try {
            $this->graph->delete("{$channel->external_id}/subscribed_apps", [], $this->token($channel));
        } catch (\Throwable $e) {
            Log::info('Could not unsubscribe page from app', ['channel_id' => $channel->id, 'error' => $e->getMessage()]);
        }
    }

    /** Public profile name of a customer, used when a new contact first writes. */
    public function profileName(Channel $channel, string $userId): ?string
    {
        $fields = $channel->platform === 'instagram' ? 'name,username' : 'first_name,last_name';

        try {
            $data = $this->graph->get($userId, ['fields' => $fields], $this->token($channel));
        } catch (ChannelApiException) {
            return null;
        }

        $name = $data['name'] ?? trim(($data['first_name'] ?? '').' '.($data['last_name'] ?? ''));

        return $name !== '' ? $name : ($data['username'] ?? null);
    }

    private function token(Channel $channel): string
    {
        $token = $channel->credentials['page_token'] ?? $channel->credentials['instagram_token'] ?? null;

        if (! $token) {
            throw new ChannelApiException('This channel has no access token. Reconnect it in Channels.', permanent: true, reconnect: true);
        }

        return $token;
    }
}
