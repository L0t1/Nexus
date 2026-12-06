<?php

namespace App\Channels\Meta;

use App\Channels\InboundMessage;
use App\Channels\StatusUpdate;
use App\Jobs\FetchContactProfile;
use App\Models\Channel;
use App\Models\Message;
use App\Models\Scopes\MerchantScope;
use App\Services\ConversationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Turns Meta webhook payloads (Messenger, Instagram, WhatsApp Cloud API)
 * into Nexus messages and receipts. Every event is matched to a connected
 * channel by the receiving account id; events for unknown or inactive
 * accounts are dropped.
 */
class MetaWebhookProcessor
{
    public function __construct(private ConversationService $conversations) {}

    /** @return array{messages: int, duplicates: int, statuses: int, ignored: int} */
    public function process(array $payload): array
    {
        $stats = ['messages' => 0, 'duplicates' => 0, 'statuses' => 0, 'ignored' => 0];

        $object = $payload['object'] ?? null;

        foreach ($payload['entry'] ?? [] as $entry) {
            match ($object) {
                'page' => $this->messaging('facebook', $entry, $stats),
                'instagram' => $this->messaging('instagram', $entry, $stats),
                'whatsapp_business_account' => $this->whatsapp($entry, $stats),
                default => $stats['ignored']++,
            };
        }

        return $stats;
    }

    // ── Messenger and Instagram ────────────────────────────────────────

    private function messaging(string $platform, array $entry, array &$stats): void
    {
        foreach ($entry['messaging'] ?? [] as $event) {
            $accountId = (string) ($event['recipient']['id'] ?? $entry['id'] ?? '');
            $senderId = (string) ($event['sender']['id'] ?? '');

            // Echoes are copies of messages the business itself sent.
            if (! empty($event['message']['is_echo'])) {
                $stats['ignored']++;

                continue;
            }

            $channel = $this->channel($platform, $accountId);
            if (! $channel || $senderId === '') {
                $stats['ignored']++;

                continue;
            }

            if (isset($event['message'])) {
                $this->messengerMessage($channel, $senderId, $event, $stats);
            } elseif (isset($event['postback'])) {
                $this->store($channel, new InboundMessage(
                    channel: $channel,
                    senderId: $senderId,
                    externalMessageId: (string) ($event['postback']['mid'] ?? 'postback-'.$senderId.'-'.($event['timestamp'] ?? microtime(true))),
                    text: $event['postback']['title'] ?? $event['postback']['payload'] ?? null,
                    sentAt: $this->ms($event['timestamp'] ?? null),
                ), $stats);
            } elseif (isset($event['delivery'])) {
                foreach ($event['delivery']['mids'] ?? [] as $mid) {
                    $this->conversations->applyStatus($channel, new StatusUpdate((string) $mid, 'delivered'));
                    $stats['statuses']++;
                }
            } elseif (isset($event['read'])) {
                $this->conversations->markReadUntil(
                    $channel,
                    $senderId,
                    isset($event['read']['watermark']) ? $this->ms($event['read']['watermark']) : null,
                    $event['read']['mid'] ?? null,
                );
                $stats['statuses']++;
            } else {
                $stats['ignored']++;
            }
        }
    }

    private function messengerMessage(Channel $channel, string $senderId, array $event, array &$stats): void
    {
        $msg = $event['message'];
        $mid = $msg['mid'] ?? null;

        if (! $mid || ! empty($msg['is_deleted'])) {
            $stats['ignored']++;

            return;
        }

        $type = 'text';
        $media = null;
        $attachment = $msg['attachments'][0] ?? null;

        if ($attachment) {
            $type = match ($attachment['type'] ?? '') {
                'image' => 'image',
                'video', 'ig_reel', 'reel' => 'video',
                'audio' => 'audio',
                'file' => 'document',
                'location' => 'location',
                default => 'unsupported',
            };
            $url = $attachment['payload']['url'] ?? null;
            $media = array_filter(['url' => $url, 'provider_type' => $attachment['type'] ?? null]);
        }

        $text = $msg['text'] ?? null;
        if ($type === 'unsupported' && ! $text) {
            $text = '[Unsupported attachment: '.($attachment['type'] ?? 'unknown').']';
        }

        $stored = $this->store($channel, new InboundMessage(
            channel: $channel,
            senderId: $senderId,
            externalMessageId: (string) $mid,
            type: $type === 'unsupported' ? 'text' : $type,
            text: $text,
            media: $media ?: null,
            sentAt: $this->ms($event['timestamp'] ?? null),
        ), $stats);

        if ($stored && $stored->contact && in_array($stored->contact->name, ['Unknown customer', 'Unknown User'], true)) {
            FetchContactProfile::dispatch($stored->contact->id, $channel->id);
        }
    }

    // ── WhatsApp Cloud API ─────────────────────────────────────────────

    private function whatsapp(array $entry, array &$stats): void
    {
        foreach ($entry['changes'] ?? [] as $change) {
            if (($change['field'] ?? null) !== 'messages') {
                $stats['ignored']++;

                continue;
            }

            $value = $change['value'] ?? [];
            $phoneNumberId = (string) ($value['metadata']['phone_number_id'] ?? '');
            $channel = $this->channel('whatsapp', $phoneNumberId);

            if (! $channel) {
                $stats['ignored']++;

                continue;
            }

            $profiles = collect($value['contacts'] ?? [])->keyBy('wa_id');

            foreach ($value['messages'] ?? [] as $msg) {
                $from = (string) ($msg['from'] ?? '');
                if ($from === '' || empty($msg['id'])) {
                    $stats['ignored']++;

                    continue;
                }

                [$type, $text, $media] = $this->whatsappContent($msg);

                $this->store($channel, new InboundMessage(
                    channel: $channel,
                    senderId: $from,
                    externalMessageId: (string) $msg['id'],
                    type: $type,
                    text: $text,
                    media: $media,
                    senderName: $profiles[$from]['profile']['name'] ?? null,
                    senderPhone: '+'.$from,
                    sentAt: isset($msg['timestamp']) ? CarbonImmutable::createFromTimestamp((int) $msg['timestamp']) : null,
                ), $stats);
            }

            foreach ($value['statuses'] ?? [] as $status) {
                if (empty($status['id']) || empty($status['status'])) {
                    continue;
                }
                $error = $status['errors'][0] ?? null;
                $this->conversations->applyStatus($channel, new StatusUpdate(
                    (string) $status['id'],
                    (string) $status['status'],
                    $error ? trim(($error['title'] ?? '').' '.($error['error_data']['details'] ?? '')) : null,
                ));
                $stats['statuses']++;
            }
        }
    }

    /** @return array{0: string, 1: ?string, 2: ?array} */
    private function whatsappContent(array $msg): array
    {
        $type = $msg['type'] ?? 'text';

        return match ($type) {
            'text' => ['text', $msg['text']['body'] ?? null, null],
            'image', 'video', 'audio', 'document', 'sticker' => [
                $type,
                $msg[$type]['caption'] ?? ($type === 'document' ? ($msg[$type]['filename'] ?? null) : null),
                array_filter([
                    'whatsapp_media_id' => $msg[$type]['id'] ?? null,
                    'mime_type' => $msg[$type]['mime_type'] ?? null,
                    'filename' => $msg[$type]['filename'] ?? null,
                ]),
            ],
            'location' => ['location', trim(implode(' ', array_filter([
                $msg['location']['name'] ?? null,
                $msg['location']['address'] ?? null,
            ]))) ?: null, ['latitude' => $msg['location']['latitude'] ?? null, 'longitude' => $msg['location']['longitude'] ?? null, 'url' => isset($msg['location']['latitude']) ? 'https://maps.google.com/?q='.$msg['location']['latitude'].','.$msg['location']['longitude'] : null]],
            'button' => ['text', $msg['button']['text'] ?? null, null],
            'interactive' => ['text', $msg['interactive']['button_reply']['title'] ?? $msg['interactive']['list_reply']['title'] ?? null, null],
            'reaction' => ['text', isset($msg['reaction']['emoji']) ? 'Reacted '.$msg['reaction']['emoji'] : null, null],
            'contacts' => ['text', 'Shared contact: '.collect($msg['contacts'] ?? [])->map(fn ($c) => trim(($c['name']['formatted_name'] ?? '').' '.($c['phones'][0]['phone'] ?? '')))->implode(', '), null],
            default => ['text', '[Unsupported WhatsApp message type: '.$type.']', null],
        };
    }

    // ── Helpers ────────────────────────────────────────────────────────

    private function store(Channel $channel, InboundMessage $in, array &$stats): ?Message
    {
        $message = $this->conversations->ingest($in);
        $message ? $stats['messages']++ : $stats['duplicates']++;

        return $message;
    }

    private function channel(string $platform, string $accountId): ?Channel
    {
        if ($accountId === '') {
            return null;
        }

        $channel = Channel::withoutGlobalScope(MerchantScope::class)
            ->where('platform', $platform)
            ->where('external_id', $accountId)
            ->where('is_active', true)
            ->first();

        if (! $channel) {
            Log::info('Webhook for an account that is not connected', ['platform' => $platform, 'account' => $accountId]);
        }

        return $channel;
    }

    private function ms(mixed $timestamp): ?CarbonImmutable
    {
        return is_numeric($timestamp) ? CarbonImmutable::createFromTimestampMs((int) $timestamp) : null;
    }
}
