<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route as Router;
use Tests\TestCase;

/**
 * Opens every signed-in page of the seeded demo shop, as the owner and as an
 * agent. Lazy loading throws outside production (AppServiceProvider), so a
 * page with an N+1 query fails here too.
 */
class PagesSmokeTest extends TestCase
{
    use RefreshDatabase;

    /** Route parameter => table holding that record. */
    private const PARAMS = [
        'contact' => 'contacts', 'conversation' => 'conversations', 'order' => 'orders', 'invoice' => 'invoices',
        'product' => 'products', 'message' => 'messages',
    ];

    /** Pages that leave Nexus or need a provider round trip. */
    private const SKIP = ['auth/meta', 'auth/meta/callback', 'email/verify', 'email/verify/{id}/{hash}', 'channels/webchat/test'];

    /** @return list<string> */
    private function pages(int $merchantId): array
    {
        $urls = [];
        foreach (Router::getRoutes() as $route) {
            /** @var Route $route */
            if (! in_array('GET', $route->methods(), true) || ! in_array('auth', $route->gatherMiddleware(), true)
                || in_array($route->uri(), self::SKIP, true)) {
                continue;
            }
            $uri = $route->uri();
            foreach ($route->parameterNames() as $name) {
                $table = self::PARAMS[$name] ?? null;
                $this->assertNotNull($table, "No record for {{$name}} in {$uri}: add it to PARAMS.");
                $query = DB::table($table);
                $query = $table === 'messages'
                    ? $query->whereIn('conversation_id', DB::table('conversations')->where('merchant_id', $merchantId)->pluck('id'))->where('type', 'image')
                    : $query->where('merchant_id', $merchantId);
                $id = $query->value('id');
                if ($id === null) {
                    continue 2; // The demo shop has no such record.
                }
                $uri = str_replace("{{$name}}", (string) $id, $uri);
            }
            $urls[] = '/'.ltrim($uri, '/');
        }

        return $urls;
    }

    public function test_every_page_opens_for_the_owner_and_the_agent(): void
    {
        Http::fake();
        $this->seed(DatabaseSeeder::class);

        $owner = User::where('email', 'admin@nexus.test')->firstOrFail();
        $merchant = $owner->merchant;
        $agent = User::where('merchant_id', $merchant->id)->whereKeyNot($owner->id)->firstOrFail();

        $pages = $this->pages($merchant->id);
        $this->assertGreaterThan(30, count($pages));

        foreach ([$owner, $agent] as $user) {
            foreach ($pages as $url) {
                $status = $this->actingAs($user)->get($url)->getStatusCode();
                $this->assertTrue($status < 400 || ($user->is($agent) && $status === 403),
                    "{$url} answered {$status} for ".($user->is($owner) ? 'the owner' : 'the agent'));
            }
        }
    }
}
