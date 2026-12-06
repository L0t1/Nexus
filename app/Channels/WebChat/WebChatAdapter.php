<?php

namespace App\Channels\WebChat;

use App\Channels\Contracts\ChannelAdapter;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Message;
use Illuminate\Support\Facades\Storage;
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

    /** The private path of a visitor's photo, only if it belongs to this channel's shop. */
    public static function storedPath(Channel $channel, ?array $media): ?string
    {
        $path = (string) ($media['path'] ?? '');
        $prefix = 'webchat/'.$channel->merchant_id.'/';

        return ($media['disk'] ?? null) === 'local'
            && str_starts_with($path, $prefix)
            && preg_match('/^[A-Za-z0-9]+\.(jpe?g|png|webp)$/', substr($path, strlen($prefix))) === 1
            ? $path : null;
    }

    /** Photos visitors sent from the widget, kept on the private disk. */
    public function media(Channel $channel, array $media): ?Response
    {
        $path = self::storedPath($channel, $media);
        if ($path === null || ! Storage::disk('local')->exists($path)) {
            return null;
        }

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function disconnect(Channel $channel): void {}
}
