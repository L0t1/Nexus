<?php

namespace Tests\Feature;

use App\Models\Merchant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route as Router;
use Tests\Concerns\CreatesMerchants;
use Tests\TestCase;

/**
 * Every signed-in route that takes a record must refuse a record that
 * belongs to another shop, whatever the method, and change nothing.
 */
class CrossTenantRoutesTest extends TestCase
{
    use CreatesMerchants, RefreshDatabase;

    /** Route parameter => table holding that record. */
    private const PARAMS = [
        'channel' => 'channels', 'contact' => 'contacts', 'coupon' => 'coupons', 'courier' => 'couriers',
        'order' => 'orders', 'sequence' => 'follow_up_sequences', 'message' => 'messages', 'note' => 'conversation_notes',
        'conversation' => 'conversations', 'invoice' => 'invoices', 'orderForm' => 'order_forms', 'product' => 'products',
        'return' => 'returns', 'scheduledMessage' => 'scheduled_messages', 'agent' => 'users', 'rule' => 'auto_tag_rules',
        'tag' => 'tags', 'template' => 'reply_templates',
    ];

    /** @return array<string, int> one record of each kind for the shop */
    private function recordsFor(Merchant $merchant, User $owner): array
    {
        $m = $merchant->id;
        $now = now();
        $insert = fn (string $table, array $row) => DB::table($table)->insertGetId($row + ['created_at' => $now, 'updated_at' => $now]);

        $ids['channel'] = $this->channelFor($merchant, 'whatsapp')->id;
        $ids['contact'] = $insert('contacts', ['merchant_id' => $m, 'platform' => 'whatsapp', 'external_id' => "c{$m}", 'name' => 'Arta']);
        $ids['conversation'] = $insert('conversations', ['merchant_id' => $m, 'contact_id' => $ids['contact'], 'channel_id' => $ids['channel'], 'platform' => 'whatsapp', 'last_inbound_at' => $now]);
        $ids['message'] = $insert('messages', ['conversation_id' => $ids['conversation'], 'channel_id' => $ids['channel'], 'direction' => 'outbound', 'type' => 'image', 'body' => 'x', 'status' => 'failed', 'media' => json_encode(['whatsapp_media_id' => '1'])]);
        $ids['note'] = $insert('conversation_notes', ['merchant_id' => $m, 'conversation_id' => $ids['conversation'], 'user_id' => $owner->id, 'body' => 'secret']);
        $ids['scheduledMessage'] = $insert('scheduled_messages', ['merchant_id' => $m, 'conversation_id' => $ids['conversation'], 'body' => 'x', 'scheduled_at' => $now->copy()->addHour(), 'status' => 'pending']);
        $ids['product'] = $insert('products', ['merchant_id' => $m, 'name' => 'Cap', 'price' => 10, 'stock' => 5]);
        $ids['order'] = $insert('orders', ['merchant_id' => $m, 'order_number' => "NX-{$m}", 'customer_name' => 'Arta', 'customer_phone' => '044', 'fulfillment_status' => 'delivered', 'total' => 10]);
        $ids['invoice'] = $insert('invoices', ['merchant_id' => $m, 'order_id' => $ids['order'], 'invoice_number' => "INV-{$m}", 'issued_at' => $now]);
        $ids['return'] = $insert('returns', ['merchant_id' => $m, 'order_id' => $ids['order'], 'return_number' => "RET-{$m}"]);
        $ids['coupon'] = $insert('coupons', ['merchant_id' => $m, 'code' => "C{$m}", 'name' => 'c', 'value' => 5]);
        $ids['courier'] = $insert('couriers', ['merchant_id' => $m, 'name' => 'Post']);
        $ids['sequence'] = $insert('follow_up_sequences', ['merchant_id' => $m, 'name' => 's', 'message_template' => 'hi']);
        $ids['orderForm'] = $insert('order_forms', ['merchant_id' => $m, 'slug' => "form-{$m}", 'title' => 'Form']);
        $ids['tag'] = $insert('tags', ['merchant_id' => $m, 'name' => 'VIP']);
        $ids['rule'] = $insert('auto_tag_rules', ['merchant_id' => $m, 'tag_id' => $ids['tag'], 'field' => 'city', 'operator' => 'equals', 'value' => 'x']);
        $ids['template'] = $insert('reply_templates', ['merchant_id' => $m, 'shortcut' => '/hi', 'name' => 'Hi', 'body' => 'Hello']);
        $ids['agent'] = $this->agentFor($merchant)->id;

        return $ids;
    }

    private function snapshot(int $merchantId): string
    {
        $tables = array_unique(array_values(self::PARAMS));

        return md5(json_encode(array_map(function ($table) use ($merchantId) {
            $query = DB::table($table);
            $query = $table === 'messages'
                ? $query->whereIn('conversation_id', DB::table('conversations')->where('merchant_id', $merchantId)->pluck('id'))
                : $query->where('merchant_id', $merchantId);

            return $query->orderBy('id')->get()->map(fn ($r) => collect((array) $r)->except(['updated_at', 'last_used_at'])->all())->all();
        }, $tables)));
    }

    public function test_no_route_reaches_another_shops_records(): void
    {
        Http::fake();
        [$victimOwner, $victim] = $this->merchantWithOwner('ultimate');
        $ids = $this->recordsFor($victim, $victimOwner);
        [$attacker] = $this->merchantWithOwner('ultimate');
        $before = $this->snapshot($victim->id);

        $checked = 0;
        $leaks = [];
        foreach (Router::getRoutes() as $route) {
            /** @var Route $route */
            $params = $route->parameterNames();
            if (! $params || array_diff($params, array_keys(self::PARAMS)) || ! in_array('auth', $route->gatherMiddleware(), true)) {
                continue;
            }

            $uri = preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => $ids[$m[1]], $route->uri());
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $status = $this->actingAs($attacker)->json($method, '/'.$uri, ['status' => 'cancelled', 'body' => 'x', 'user_id' => $attacker->id])->status();
                $checked++;
                if (! in_array($status, [403, 404], true)) {
                    $leaks[] = "{$method} /{$route->uri()} answered {$status}";
                }
            }
        }

        $this->assertGreaterThan(40, $checked, 'the route list was read');
        $this->assertSame([], $leaks);
        $this->assertSame($before, $this->snapshot($victim->id), "the other shop's records are unchanged");
    }
}
