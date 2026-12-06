<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\Scopes\MerchantScope;

/**
 * Order status messages to customers.
 *
 * A notification goes through the conversation the customer already has
 * with the merchant, on the merchant's own channel, and appears in the
 * inbox like any other reply. Meta only allows free-form business messages
 * within 24 hours of the customer's last message; outside that window a
 * WhatsApp channel can use an approved template (configured per channel),
 * and otherwise the notification is skipped and recorded on the order.
 * Nexus has no SMS provider, so nothing is sent by SMS.
 */
class NotificationService
{
    public function __construct(private OutboundMessageService $outbound) {}

    /** @return string 'sent' or 'skipped' */
    public function sendOrderNotification(Order $order, string $event): string
    {
        $text = $this->buildMessage($order, $event);
        if (! $text) {
            return 'skipped';
        }

        $conversation = $this->conversationFor($order);
        if (! $conversation) {
            return $this->skip($order, $event, 'the customer has no conversation on a connected channel');
        }

        $window = $conversation->replyWindow();

        if ($window === null || $window['open']) {
            $this->outbound->send($conversation, $text);
            OrderEvent::log($order, 'notification_sent', "Customer notified ({$event}) via {$conversation->platform}.", isSystem: true);

            return 'sent';
        }

        $template = $conversation->channel?->setting('order_update_template');
        if ($conversation->platform === 'whatsapp' && ! empty($template['name'])) {
            $this->outbound->send($conversation, $text, type: 'template', media: ['template' => [
                'name' => $template['name'],
                'language' => ['code' => $template['language'] ?? 'en'],
                'components' => [[
                    'type' => 'body',
                    'parameters' => [
                        ['type' => 'text', 'text' => $order->customer_name ?: 'there'],
                        ['type' => 'text', 'text' => $order->order_number],
                        ['type' => 'text', 'text' => str_replace('_', ' ', $event)],
                    ],
                ]],
            ]]);
            OrderEvent::log($order, 'notification_sent', "Customer notified ({$event}) with WhatsApp template {$template['name']}.", isSystem: true);

            return 'sent';
        }

        return $this->skip($order, $event, 'more than 24 hours have passed since the customer\'s last message');
    }

    private function conversationFor(Order $order): ?Conversation
    {
        $query = Conversation::withoutGlobalScope(MerchantScope::class)
            ->where('merchant_id', $order->merchant_id)
            ->whereNotNull('channel_id')
            ->whereHas('channel', fn ($q) => $q->withoutGlobalScope(MerchantScope::class)->where('is_active', true));

        if ($order->conversation_id) {
            $conversation = (clone $query)->whereKey($order->conversation_id)->first();
            if ($conversation) {
                return $conversation;
            }
        }

        if ($order->contact_id) {
            return $query->where('contact_id', $order->contact_id)->latest('last_inbound_at')->first();
        }

        return null;
    }

    private function skip(Order $order, string $event, string $reason): string
    {
        OrderEvent::log($order, 'notification_skipped', "Customer was not notified ({$event}): {$reason}.", isSystem: true);

        return 'skipped';
    }

    private function buildMessage(Order $order, string $event): ?string
    {
        $name = $order->customer_name ?: 'there';
        $number = $order->order_number;
        $tracking = $order->tracking_number;

        return match ($event) {
            'confirmed' => "Hi {$name}! Your order {$number} is confirmed. We'll let you know when it ships.",
            'dispatched' => "Hi {$name}! Your order {$number} has been dispatched.".($tracking ? " Tracking: {$tracking}" : ''),
            'out_for_delivery' => "Hi {$name}! Your order {$number} is out for delivery today. Please keep your phone nearby.",
            'delivered' => "Hi {$name}! Your order {$number} has been delivered. Thank you for shopping with us!",
            default => null,
        };
    }
}
