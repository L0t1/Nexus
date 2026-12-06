<?php

namespace App\Services;

use App\Channels\InboundMessage;
use App\Channels\StatusUpdate;
use App\Enums\MessageStatus;
use App\Jobs\ProcessAiExtraction;
use App\Jobs\ProcessAiReply;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Scopes\MerchantScope;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The single entry point for customer messages from every channel.
 *
 * Ingestion is idempotent: providers retry webhooks, and the same message
 * id on the same channel is stored once (enforced by a unique index on
 * messages(channel_id, external_message_id)).
 */
class ConversationService
{
    /**
     * Store an inbound message. Returns null when it was already stored.
     */
    public function ingest(InboundMessage $in): ?Message
    {
        $channel = $in->channel;

        if ($this->alreadyStored($channel, $in->externalMessageId)) {
            return null;
        }

        try {
            $message = DB::transaction(function () use ($in, $channel) {
                $contact = $this->resolveContact($in);
                $conversation = $this->resolveConversation($in, $contact);

                $message = Message::create([
                    'conversation_id' => $conversation->id,
                    'channel_id' => $channel->id,
                    'contact_id' => $contact->id,
                    'external_message_id' => $in->externalMessageId,
                    'direction' => 'inbound',
                    'type' => $in->type,
                    'body' => $in->text,
                    'media' => $in->media,
                    'status' => MessageStatus::Received->value,
                ]);

                if ($in->media && empty($in->media['url'])) {
                    $message->forceFill(['media' => [...$in->media, 'url' => '/inbox/media/'.$message->id]])->save();
                }

                $conversation->recordInbound($message);

                return $message;
            });
        } catch (UniqueConstraintViolationException) {
            return null; // A concurrent delivery of the same webhook won the race.
        }

        $this->afterInbound($message);

        return $message;
    }

    /**
     * Apply a provider delivery/read receipt to an outbound message on this
     * channel. Receipts only move a message forward (sent → delivered → read),
     * so out-of-order webhooks cannot regress it.
     */
    public function applyStatus(Channel $channel, StatusUpdate $update): void
    {
        $new = MessageStatus::tryFrom($update->status);
        if (! $new) {
            return;
        }

        $message = Message::where('channel_id', $channel->id)
            ->where('external_message_id', $update->externalMessageId)
            ->where('direction', 'outbound')
            ->first();

        if (! $message) {
            return;
        }

        $current = MessageStatus::tryFrom($message->status);
        if ($new === MessageStatus::Failed) {
            if ($current !== MessageStatus::Read && $current !== MessageStatus::Delivered) {
                $message->update(['status' => $new->value, 'error' => $update->error]);
            }

            return;
        }

        if (! $current || $new->rank() > $current->rank()) {
            $message->update(['status' => $new->value]);
        }
    }

    /**
     * Mark outbound messages to this customer as read up to a watermark.
     */
    public function markReadUntil(Channel $channel, string $senderId, ?CarbonInterface $watermark = null, ?string $externalMessageId = null): void
    {
        $conversation = Conversation::withoutGlobalScope(MerchantScope::class)
            ->where('channel_id', $channel->id)
            ->where('external_thread_id', $senderId)
            ->first();

        if (! $conversation) {
            return;
        }

        $query = Message::where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->whereIn('status', [MessageStatus::Sent->value, MessageStatus::Delivered->value]);

        if ($watermark) {
            $query->where('created_at', '<=', $watermark);
        } elseif ($externalMessageId) {
            $target = Message::where('conversation_id', $conversation->id)->where('external_message_id', $externalMessageId)->first();
            if (! $target) {
                return;
            }
            $query->where('id', '<=', $target->id);
        }

        $query->update(['status' => MessageStatus::Read->value]);
    }

    private function alreadyStored(Channel $channel, string $externalId): bool
    {
        return Message::withTrashed()
            ->where('channel_id', $channel->id)
            ->where('external_message_id', $externalId)
            ->exists();
    }

    private function resolveContact(InboundMessage $in): Contact
    {
        $channel = $in->channel;

        $contact = Contact::withoutGlobalScope(MerchantScope::class)->withTrashed()->firstOrCreate(
            ['merchant_id' => $channel->merchant_id, 'external_id' => $in->senderId, 'platform' => $channel->platform],
            [
                'name' => $in->senderName ?: ($channel->platform === 'webchat' ? 'Website visitor' : 'Unknown customer'),
                'phone' => $in->senderPhone,
                'last_contacted_at' => now(),
            ]
        );

        if ($contact->trashed()) {
            $contact->restore();
        }

        $updates = ['last_contacted_at' => now()];
        if ($in->senderName && in_array($contact->name, [null, '', 'Unknown User', 'Unknown customer', 'Website visitor'], true)) {
            $updates['name'] = $in->senderName;
        }
        if ($in->senderPhone && ! $contact->phone) {
            $updates['phone'] = $in->senderPhone;
        }
        $contact->forceFill($updates)->save();

        return $contact;
    }

    private function resolveConversation(InboundMessage $in, Contact $contact): Conversation
    {
        $channel = $in->channel;
        $thread = $in->threadKey();

        $conversation = Conversation::withoutGlobalScope(MerchantScope::class)->withTrashed()
            ->where('channel_id', $channel->id)
            ->where('external_thread_id', $thread)
            ->lockForUpdate()
            ->first();

        // Conversations created before channels existed have no channel_id.
        if (! $conversation) {
            $conversation = Conversation::withoutGlobalScope(MerchantScope::class)->withTrashed()
                ->where('merchant_id', $channel->merchant_id)
                ->whereNull('channel_id')
                ->where('platform', $channel->platform)
                ->where('external_thread_id', $thread)
                ->lockForUpdate()
                ->first();

            $conversation?->forceFill(['channel_id' => $channel->id])->save();
        }

        if (! $conversation) {
            return Conversation::create([
                'merchant_id' => $channel->merchant_id,
                'channel_id' => $channel->id,
                'contact_id' => $contact->id,
                'external_thread_id' => $thread,
                'platform' => $channel->platform,
                'status' => 'active',
                'is_unread' => true,
                'unread_count' => 0,
            ]);
        }

        if ($conversation->trashed()) {
            $conversation->restore();
        }

        if ($conversation->contact_id !== $contact->id) {
            $conversation->contact_id = $contact->id;
        }

        if (in_array($conversation->status, ['resolved', 'archived'], true)) {
            $conversation->status = 'active';
        }

        $conversation->save();

        return $conversation;
    }

    private function afterInbound(Message $message): void
    {
        $conversation = $message->conversation()->withoutGlobalScope(MerchantScope::class)->first();
        $merchant = $conversation?->merchant;

        if (! $merchant || ! filled($message->body)) {
            return;
        }

        if (mb_strlen($message->body) > 10 && $merchant->canRunAiExtraction()) {
            ProcessAiExtraction::dispatch($message);
        }

        if ($merchant->canSendAiReply()) {
            ProcessAiReply::dispatch($message, $conversation);
        }
    }
}
