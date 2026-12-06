<?php

namespace App\Jobs;

use App\Channels\Meta\MessengerAdapter;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Scopes\MerchantScope;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Looks up the public profile name of a new Messenger or Instagram contact.
 * Runs on the queue so a slow Graph API call never delays the webhook.
 */
class FetchContactProfile implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public int $contactId, public int $channelId) {}

    public function handle(MessengerAdapter $messenger): void
    {
        $contact = Contact::withoutGlobalScope(MerchantScope::class)->find($this->contactId);
        $channel = Channel::withoutGlobalScope(MerchantScope::class)->find($this->channelId);

        if (! $contact || ! $channel || $contact->merchant_id !== $channel->merchant_id) {
            return;
        }

        $name = $messenger->profileName($channel, $contact->external_id);

        if ($name) {
            $contact->forceFill(['name' => $name])->save();
        }
    }
}
