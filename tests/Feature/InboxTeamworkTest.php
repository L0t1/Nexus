<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationNote;
use App\Models\Merchant;
use App\Models\Tag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesMerchants;
use Tests\TestCase;

class InboxTeamworkTest extends TestCase
{
    use CreatesMerchants, RefreshDatabase;

    private function conversation(Merchant $merchant, string $name = 'Arta Berisha', array $attrs = []): Conversation
    {
        $contact = Contact::withoutGlobalScopes()->create([
            'merchant_id' => $merchant->id, 'platform' => 'whatsapp', 'external_id' => (string) random_int(10000, 99999),
            'name' => $name, 'phone' => '+38344'.random_int(100000, 999999),
        ]);

        return Conversation::withoutGlobalScopes()->create(array_merge([
            'merchant_id' => $merchant->id, 'contact_id' => $contact->id, 'platform' => 'whatsapp', 'last_message_at' => now(),
        ], $attrs));
    }

    public function test_conversations_can_be_assigned_within_the_team_only(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        $agent = $this->agentFor($merchant);
        [$stranger] = $this->merchantWithOwner();
        $conversation = $this->conversation($merchant);

        $this->actingAs($owner)->patch("/inbox/{$conversation->id}/assign", ['user_id' => $agent->id])->assertSessionHasNoErrors();
        $this->assertSame($agent->id, $conversation->fresh()->assigned_to);

        $this->actingAs($owner)->patch("/inbox/{$conversation->id}/assign", ['user_id' => $stranger->id])->assertSessionHasErrors('user_id');
        $this->assertSame($agent->id, $conversation->fresh()->assigned_to);

        // Agents can pass a conversation on, including back to the owner.
        $this->actingAs($agent)->patch("/inbox/{$conversation->id}/assign", ['user_id' => $owner->id])->assertSessionHasNoErrors();
        $this->assertSame($owner->id, $conversation->fresh()->assigned_to);

        $this->actingAs($owner)->patch("/inbox/{$conversation->id}/assign", ['user_id' => null]);
        $this->assertNull($conversation->fresh()->assigned_to);

        $this->actingAs($stranger)->patch("/inbox/{$conversation->id}/assign", ['user_id' => $stranger->id])->assertNotFound();
    }

    public function test_inbox_filters_by_assignee_status_and_search(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        $mine = $this->conversation($merchant, 'Arta Berisha', ['assigned_to' => $owner->id]);
        $open = $this->conversation($merchant, 'Blerim Krasniqi');
        $closed = $this->conversation($merchant, 'Dren 100%', ['status' => 'resolved']);

        $ids = fn (string $query) => collect($this->actingAs($owner)->get("/inbox?{$query}")->viewData('page')['props']['conversations']['data'])->pluck('id')->sort()->values()->all();

        $this->assertSame([$mine->id], $ids('assigned=me'));
        $this->assertSame([$open->id, $closed->id], $ids('assigned=unassigned'));
        $this->assertSame([$closed->id], $ids('status=closed'));
        $this->assertSame([$mine->id], $ids('search=arta'), 'search ignores case');
        $this->assertSame([$closed->id], $ids('search='.urlencode('100%')), 'a typed % is matched literally');
        $this->assertSame([], $ids('search=_'), 'a typed _ is not a wildcard');
    }

    public function test_customers_can_be_tagged_from_the_inbox_and_filtered_by_tag(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        [$stranger, $other] = $this->merchantWithOwner();
        $vip = Tag::withoutGlobalScopes()->create(['merchant_id' => $merchant->id, 'name' => 'VIP', 'color' => '#f59e0b']);
        $foreignTag = Tag::withoutGlobalScopes()->create(['merchant_id' => $other->id, 'name' => 'Theirs', 'color' => '#000000']);
        $tagged = $this->conversation($merchant, 'Arta');
        $plain = $this->conversation($merchant, 'Blerim');

        $this->actingAs($owner)->post("/contacts/{$tagged->contact_id}/tag", ['tag_id' => $vip->id])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post("/contacts/{$tagged->contact_id}/tag", ['tag_id' => $foreignTag->id])->assertNotFound();
        $this->actingAs($stranger)->post("/contacts/{$plain->contact_id}/tag", ['tag_id' => $foreignTag->id])->assertNotFound();

        $page = $this->actingAs($owner)->get("/inbox?tag={$vip->id}")->viewData('page')['props'];
        $this->assertSame([$tagged->id], collect($page['conversations']['data'])->pluck('id')->all());
        $this->assertSame('VIP', $page['conversations']['data'][0]['contact']['tags'][0]['name']);
        $this->assertSame(['VIP'], collect($page['tags'])->pluck('name')->all(), "only the shop's own tags are offered");

        $show = $this->actingAs($owner)->get("/inbox/{$tagged->id}")->viewData('page')['props'];
        $this->assertSame(['VIP'], collect($show['conversation']['contact']['tags'])->pluck('name')->all());
    }

    public function test_notes_stay_internal_and_only_their_author_or_an_admin_removes_them(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        $agent = $this->agentFor($merchant);
        $otherAgent = $this->agentFor($merchant);
        $conversation = $this->conversation($merchant);

        $this->actingAs($agent)->post("/inbox/{$conversation->id}/notes", ['body' => '  Wants delivery after 5pm  '])->assertSessionHasNoErrors();
        $note = ConversationNote::withoutGlobalScopes()->sole();
        $this->assertSame('Wants delivery after 5pm', $note->body);
        $this->assertSame(0, $conversation->messages()->count(), 'a note is not a message to the customer');

        $this->actingAs($owner)->get("/inbox/{$conversation->id}")->assertInertia(fn ($page) => $page
            ->where('notes.0.body', 'Wants delivery after 5pm')
            ->where('notes.0.author.name', $agent->name)
            ->has('team', 3));

        $this->actingAs($otherAgent)->delete("/inbox/notes/{$note->id}")->assertForbidden();
        [$stranger] = $this->merchantWithOwner();
        $this->actingAs($stranger)->delete("/inbox/notes/{$note->id}")->assertNotFound();
        $this->actingAs($owner)->delete("/inbox/notes/{$note->id}");
        $this->assertSame(0, ConversationNote::withoutGlobalScopes()->count());
    }

    public function test_status_can_be_changed(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        $conversation = $this->conversation($merchant);

        $this->actingAs($owner)->patch("/inbox/{$conversation->id}/status", ['status' => 'resolved'])->assertSessionHasNoErrors();
        $this->assertSame('resolved', $conversation->fresh()->status);
        $this->actingAs($owner)->patch("/inbox/{$conversation->id}/status", ['status' => 'deleted'])->assertSessionHasErrors('status');
    }
}
