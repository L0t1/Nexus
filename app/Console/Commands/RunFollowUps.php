<?php

namespace App\Console\Commands;

use App\Models\Conversation;
use App\Models\FollowUpLog;
use App\Models\FollowUpSequence;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\Scopes\MerchantScope;
use App\Services\OutboundMessageService;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Sends follow-up sequence messages and records conversions.
 *
 * - "no_order": the customer wrote, and no order was created for the
 *   conversation in the `delay_hours` since their last message.
 * - "no_reply": the merchant wrote last and the customer has not answered
 *   in `delay_hours`.
 *
 * Each sequence messages a conversation at most once, only while the
 * platform still allows a reply (WhatsApp, Messenger and Instagram: 24 hours
 * after the customer's last message), and only for activity from the last
 * two days, so turning on a sequence never messages old customers.
 */
class RunFollowUps extends Command
{
    protected $signature = 'followups:run';

    protected $description = 'Send due follow-up messages and record conversions';

    private const LOOKBACK_HOURS = 48;

    public function handle(OutboundMessageService $outbound): int
    {
        $this->recordConversions();

        $sent = 0;
        $sequences = FollowUpSequence::withoutGlobalScope(MerchantScope::class)->where('is_active', true)->get();

        foreach ($sequences as $sequence) {
            $merchant = Merchant::find($sequence->merchant_id);
            if (! $merchant || ! $merchant->is_active || ! $merchant->hasFeature('followups')) {
                continue;
            }

            foreach ($this->candidates($sequence) as $conversation) {
                if ($this->sendOne($sequence, $merchant, $conversation, $outbound)) {
                    $sent++;
                }
            }
        }

        $this->info("Sent {$sent} follow-up messages.");

        return self::SUCCESS;
    }

    /** @return iterable<Conversation> */
    private function candidates(FollowUpSequence $sequence): iterable
    {
        $due = now()->subHours($sequence->delay_hours);
        $oldest = $due->copy()->subHours(self::LOOKBACK_HOURS);

        $query = Conversation::withoutGlobalScope(MerchantScope::class)
            ->where('merchant_id', $sequence->merchant_id)
            ->whereNotNull('channel_id')
            ->where('platform', '!=', 'manual')
            ->whereNotIn('status', ['resolved', 'archived'])
            ->whereDoesntHave('followUpLogs', fn ($q) => $q->where('sequence_id', $sequence->id));

        if ($sequence->trigger_condition === 'no_reply') {
            // The merchant's message is the newest one, and it is old enough.
            $query->whereBetween('last_message_at', [$oldest, $due])
                ->where(fn ($q) => $q->whereNull('last_inbound_at')->orWhereColumn('last_message_at', '>', 'last_inbound_at'));
        } else {
            $query->whereBetween('last_inbound_at', [$oldest, $due])
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('orders')
                    ->whereColumn('orders.conversation_id', 'conversations.id')
                    ->whereColumn('orders.created_at', '>=', 'conversations.last_inbound_at'));
        }

        return $query->with('contact')->orderBy('id')->limit(500)->get();
    }

    private function sendOne(FollowUpSequence $sequence, Merchant $merchant, Conversation $conversation, OutboundMessageService $outbound): bool
    {
        $window = $conversation->replyWindow();
        if ($window && ! $window['open']) {
            return false;
        }

        try {
            return DB::transaction(function () use ($sequence, $merchant, $conversation, $outbound) {
                // The unique (sequence, conversation) index makes this the claim.
                $log = FollowUpLog::create([
                    'sequence_id' => $sequence->id,
                    'conversation_id' => $conversation->id,
                    'contact_id' => $conversation->contact_id,
                    'status' => 'sent',
                    'sent_at' => now(),
                ]);

                $message = $outbound->send($conversation, $this->render($sequence->message_template, $merchant, $conversation));
                $log->forceFill(['message_id' => $message->id])->save();
                $sequence->increment('sent_count');

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            return false; // Another run got there first.
        }
    }

    private function render(string $template, Merchant $merchant, Conversation $conversation): string
    {
        $name = trim((string) $conversation->contact?->name);

        return trim(strtr($template, [
            '{customer_name}' => $name !== '' ? strtok($name, ' ') : '',
            '{shop_name}' => (string) $merchant->business_name,
        ]));
    }

    /** A follow-up converted when the conversation got an order after it was sent. */
    private function recordConversions(): void
    {
        FollowUpLog::query()
            ->where('status', 'sent')
            ->where('sent_at', '>=', now()->subDays(14))
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('orders')
                ->whereColumn('orders.conversation_id', 'follow_up_logs.conversation_id')
                ->whereColumn('orders.created_at', '>=', 'follow_up_logs.sent_at')
                ->whereNull('orders.deleted_at'))
            ->each(function (FollowUpLog $log) {
                $order = Order::withoutGlobalScope(MerchantScope::class)->where('conversation_id', $log->conversation_id)
                    ->where('created_at', '>=', $log->sent_at)->oldest()->first();
                $log->forceFill(['status' => 'converted', 'converted_at' => $order->created_at ?? Carbon::now()])->save();
                FollowUpSequence::withoutGlobalScope(MerchantScope::class)->whereKey($log->sequence_id)->increment('converted_count');
            });
    }
}
