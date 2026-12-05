<?php

namespace App\Channels;

use App\Channels\Contracts\ChannelAdapter;
use App\Channels\Meta\MessengerAdapter;
use App\Channels\Telegram\TelegramAdapter;
use App\Channels\WebChat\WebChatAdapter;
use App\Channels\WhatsApp\WhatsAppCloudAdapter;

class ChannelRegistry
{
    /** @var array<string, class-string<ChannelAdapter>> */
    private const ADAPTERS = [
        'facebook' => MessengerAdapter::class,
        'instagram' => MessengerAdapter::class,
        'whatsapp' => WhatsAppCloudAdapter::class,
        'telegram' => TelegramAdapter::class,
        'webchat' => WebChatAdapter::class,
    ];

    public function for(string $platform): ?ChannelAdapter
    {
        $class = self::ADAPTERS[$platform] ?? null;

        return $class ? app($class) : null;
    }

    public function supports(string $platform): bool
    {
        return isset(self::ADAPTERS[$platform]);
    }
}
