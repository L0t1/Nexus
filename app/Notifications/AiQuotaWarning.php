<?php

namespace App\Notifications;

use App\Models\Merchant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AiQuotaWarning extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Merchant $merchant,
        public int $percentUsed,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $limit = $this->merchant->entitlements()->aiCreditsLimit() ?? 0;
        $used = $this->merchant->ai_monthly_messages_count;
        $isMax = $this->percentUsed >= 100;
        $business = $this->merchant->business_name;

        $subject = $isMax
            ? "AI credits used up — {$business}"
            : "AI credits at {$this->percentUsed}% — {$business}";

        $headline = $isMax
            ? 'Your monthly AI credits have been used up.'
            : "Your AI credits are at {$this->percentUsed}% of your monthly limit.";

        $body = $isMax
            ? "**{$business}** has used all {$limit} AI credits for this month. "
              .'AI extraction and auto-replies are paused until the 1st of next month. You can still reply manually from your inbox.'
            : "**{$business}** has used {$used} out of {$limit} AI credits this month. "
              .'Consider upgrading to the **Ultimate** plan for more AI credits.';

        return (new MailMessage)
            ->subject($subject)
            ->greeting("Hello, {$notifiable->name}!")
            ->line($headline)
            ->line($body)
            ->action('Manage AI Settings', url('/settings/ai'))
            ->line('Thank you for using Nexus CRM.');
    }
}
