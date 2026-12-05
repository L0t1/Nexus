<?php

namespace App\Enums;

enum Platform: string
{
    case Facebook = 'facebook';
    case Instagram = 'instagram';
    case WhatsApp = 'whatsapp';
    case Telegram = 'telegram';
    case WebChat = 'webchat';
    case Form = 'form';
    case Manual = 'manual';

    public function label(): string
    {
        return match ($this) {
            self::Facebook => 'Facebook Messenger',
            self::Instagram => 'Instagram',
            self::WhatsApp => 'WhatsApp',
            self::Telegram => 'Telegram',
            self::WebChat => 'Website chat',
            self::Form => 'Order form',
            self::Manual => 'Manual',
        };
    }

    /**
     * Messaging-provider channels count toward the plan's channel limit.
     * Website chat and order forms are built in and do not.
     */
    public function countsTowardLimit(): bool
    {
        return in_array($this, [self::Facebook, self::Instagram, self::WhatsApp, self::Telegram], true);
    }

    /** Hours a business may reply freely after the customer's last message, or null for no limit. */
    public function replyWindowHours(): ?int
    {
        return match ($this) {
            self::Facebook, self::Instagram, self::WhatsApp => 24,
            default => null,
        };
    }

    /** @return string[] */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
