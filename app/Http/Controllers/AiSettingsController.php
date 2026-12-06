<?php

namespace App\Http\Controllers;

use App\Models\AiRun;
use App\Models\Merchant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class AiSettingsController extends Controller
{
    /**
     * Show the AI settings page.
     */
    public function show(Request $request): Response
    {
        $merchant = $request->user()->merchant;

        $settings = $merchant->settings ?? [];
        $aiInfo = $settings['ai_business_info'] ?? [];

        $entitlements = $merchant->entitlements();
        $limit = $entitlements->aiCreditsLimit();
        $remaining = $entitlements->aiCreditsRemaining();

        return Inertia::render('Settings/Ai', [
            'ai_enabled' => $merchant->ai_enabled,
            'ai_extraction_enabled' => $merchant->ai_extraction_enabled !== false,
            'ai_settings' => [
                'description' => $aiInfo['description'] ?? '',
                'language' => $aiInfo['language'] ?? 'auto',
                'greeting' => $aiInfo['greeting'] ?? '',
                'return_policy' => $aiInfo['return_policy'] ?? '',
                'shipping_info' => $aiInfo['shipping_info'] ?? '',
                'business_hours' => $aiInfo['business_hours'] ?? '',
                'faqs' => $aiInfo['faqs'] ?? [],
            ],
            'usage' => [
                'used' => $entitlements->aiCreditsUsed(),
                'extra' => (int) $merchant->ai_extra_credits,
                'limit' => $limit,          // null = unlimited
                'remaining' => $remaining,       // null = unlimited
            ],
            'runs' => $this->runSummary($merchant),
        ]);
    }

    /**
     * Save AI business info settings.
     */
    public function update(Request $request): RedirectResponse
    {
        $merchant = $request->user()->merchant;

        $validated = $request->validate([
            'description' => 'nullable|string|max:2000',
            'language' => 'required|in:auto,en,sq',
            'greeting' => 'nullable|string|max:500',
            'return_policy' => 'nullable|string|max:1000',
            'shipping_info' => 'nullable|string|max:1000',
            'business_hours' => 'nullable|string|max:500',
            'faqs' => 'nullable|array|max:20',
            'faqs.*.q' => 'required|string|max:300',
            'faqs.*.a' => 'required|string|max:500',
        ]);

        $current = $merchant->settings ?? [];
        $current['ai_business_info'] = array_filter($validated, fn ($v) => $v !== null);

        $merchant->update(['settings' => $current]);

        return back()->with('success', 'AI settings saved.');
    }

    /**
     * Toggle AI auto-reply on or off.
     */
    public function toggle(Request $request): RedirectResponse
    {
        $merchant = $request->user()->merchant;

        $merchant->update(['ai_enabled' => ! $merchant->ai_enabled]);

        $status = $merchant->ai_enabled ? 'enabled' : 'disabled';

        return back()->with('success', "AI auto-reply {$status}.");
    }

    /**
     * Turn AI order detection on incoming messages on or off.
     */
    public function toggleExtraction(Request $request): RedirectResponse
    {
        $merchant = $request->user()->merchant;
        $enabled = $merchant->ai_extraction_enabled === false;
        $merchant->update(['ai_extraction_enabled' => $enabled]);

        return back()->with('success', $enabled ? 'AI order detection is on.' : 'AI order detection is off.');
    }

    /** This month's AI calls in the merchant's time zone: counts, failures and estimated cost. */
    private function runSummary(Merchant $merchant): array
    {
        $since = now($merchant->timezone())->startOfMonth()->utc();
        $runs = AiRun::where('merchant_id', $merchant->id)->where('created_at', '>=', $since);

        return [
            'by_purpose' => (clone $runs)->selectRaw('purpose, count(*) as total, sum(case when status = ? then 1 else 0 end) as succeeded', ['succeeded'])
                ->groupBy('purpose')->toBase()->get()->mapWithKeys(fn ($r) => [$r->purpose => ['total' => (int) $r->total, 'succeeded' => (int) $r->succeeded]]),
            'failed' => (clone $runs)->where('status', '!=', 'succeeded')->count(),
            'tokens' => (int) (clone $runs)->sum(DB::raw('input_tokens + output_tokens')),
            'cost_usd' => round((float) (clone $runs)->sum('cost_usd'), 4),
            'recent_errors' => (clone $runs)->whereNotNull('error')->latest('id')->limit(3)->get(['purpose', 'status', 'error', 'created_at']),
        ];
    }
}
