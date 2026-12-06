<?php

namespace App\Http\Middleware;

use App\Models\Channel;
use App\Models\Scopes\MerchantScope;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * CORS for the public website-chat API. A request is only answered for an
 * active website-chat channel, and browsers only accept the response on
 * the origins the merchant allowed (plus Nexus itself, for the test page).
 */
class WidgetCors
{
    public function handle(Request $request, Closure $next): Response
    {
        $channel = Channel::withoutGlobalScope(MerchantScope::class)
            ->where('platform', 'webchat')
            ->where('webhook_key', (string) $request->route('key'))
            ->where('is_active', true)
            ->first();

        $origin = rtrim(strtolower((string) $request->headers->get('Origin', '')), '/');
        $allowed = $channel && $this->originAllowed($channel, $origin);

        if (! $channel || ($origin !== '' && ! $allowed)) {
            return response()->json(['error' => 'This chat is not available here.'], 403);
        }

        $request->attributes->set('webchat_channel', $channel);

        $response = $request->isMethod('OPTIONS') ? response()->noContent() : $next($request);

        if ($origin !== '') {
            $response->headers->set('Access-Control-Allow-Origin', $origin);
            $response->headers->set('Vary', 'Origin');
            $response->headers->set('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');
            $response->headers->set('Access-Control-Allow-Headers', 'Content-Type, Accept, X-Visitor-Token');
            $response->headers->set('Access-Control-Max-Age', '600');
        }

        return $response;
    }

    private function originAllowed(Channel $channel, string $origin): bool
    {
        if ($origin === '') {
            return true; // Same-origin requests and non-browser clients send no Origin.
        }

        $appOrigin = rtrim(strtolower(config('app.url')), '/');
        $allowed = array_map(fn ($o) => rtrim(strtolower($o), '/'), $channel->setting('allowed_origins', []));

        return $origin === $appOrigin || in_array($origin, $allowed, true);
    }
}
