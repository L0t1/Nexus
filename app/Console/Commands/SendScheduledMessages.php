<?php

namespace App\Console\Commands;

use App\Models\Merchant;
use App\Models\ScheduledMessage;
use App\Models\Scopes\MerchantScope;
use App\Models\User;
use App\Services\OutboundMessageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Sends scheduled messages whose time has come. Runs every minute from the
 * scheduler. Each message is claimed under a row lock so two overlapping
 * runs can never send it twice.
 */
class SendScheduledMessages extends Command
{
    protected $signature = 'messages:send-scheduled {--limit=200 : Most messages to send in one run}';

    protected $description = 'Send scheduled messages that are due';

    public function handle(OutboundMessageService $outbound): int
    {
        $ids = ScheduledMessage::withoutGlobalScope(MerchantScope::class)->due()
            ->orderBy('scheduled_at')
            ->limit((int) $this->option('limit'))
            ->pluck('id');

        $sent = $failed = 0;

        foreach ($ids as $id) {
            $result = DB::transaction(function () use ($id, $outbound) {
                $scheduled = ScheduledMessage::withoutGlobalScope(MerchantScope::class)->lockForUpdate()->find($id);
                if (! $scheduled || $scheduled->status !== 'pending') {
                    return null;
                }

                if ($reason = $this->blocker($scheduled)) {
                    $scheduled->forceFill(['status' => 'failed', 'error' => $reason])->save();

                    return false;
                }

                $conversation = $scheduled->conversation()->withoutGlobalScope(MerchantScope::class)->first();
                $author = $scheduled->created_by ? User::find($scheduled->created_by) : null;
                $message = $outbound->send($conversation, $scheduled->body, $author);

                $scheduled->forceFill(['status' => 'sent', 'sent_at' => now(), 'message_id' => $message->id, 'error' => null])->save();

                return true;
            });

            if ($result === true) {
                $sent++;
            } elseif ($result === false) {
                $failed++;
            }
        }

        $this->info("Sent {$sent}, could not send {$failed}.");

        return self::SUCCESS;
    }

    /** Why this message cannot go out, or null when it can. */
    private function blocker(ScheduledMessage $scheduled): ?string
    {
        $merchant = Merchant::find($scheduled->merchant_id);
        if (! $merchant || ! $merchant->is_active) {
            return 'The account is not active.';
        }

        $conversation = $scheduled->conversation()->withoutGlobalScope(MerchantScope::class)->first();
        if (! $conversation || $conversation->merchant_id !== $scheduled->merchant_id) {
            return 'The conversation no longer exists.';
        }

        $window = $conversation->replyWindow();
        if ($window && ! $window['open']) {
            return 'The 24-hour reply window had closed, so the platform would refuse the message.';
        }

        return null;
    }
}
