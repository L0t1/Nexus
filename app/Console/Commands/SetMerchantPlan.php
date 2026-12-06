<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\Merchant;
use App\Support\Entitlements;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Change a shop's plan by hand. Until a payment provider is integrated this
 * is how a sale is applied (see config/plans.php "sales_email").
 */
class SetMerchantPlan extends Command
{
    protected $signature = 'nexus:plan
        {merchant : Merchant id or business slug}
        {tier? : starter, pro or ultimate; leave out to only show the current plan}
        {--months=1 : How long the plan runs from now}
        {--until= : End date instead of --months (YYYY-MM-DD, end of that day)}';

    protected $description = 'Show or change a shop\'s plan';

    public function handle(): int
    {
        $key = (string) $this->argument('merchant');
        $merchant = Merchant::query()->where(fn ($q) => ctype_digit($key) ? $q->whereKey((int) $key) : $q->where('business_slug', $key))->first();
        if (! $merchant) {
            $this->error("No shop found for \"{$key}\".");

            return self::FAILURE;
        }

        $tier = $this->argument('tier');
        if ($tier !== null) {
            if (! in_array($tier, Entitlements::TIERS, true)) {
                $this->error('The plan must be one of: '.implode(', ', Entitlements::TIERS).'.');

                return self::FAILURE;
            }

            $until = $this->option('until')
                ? Carbon::parse((string) $this->option('until'), $merchant->timezone())->endOfDay()
                : now()->addMonthsNoOverflow(max(1, (int) $this->option('months')));
            if ($until->isPast()) {
                $this->error('The end date is in the past.');

                return self::FAILURE;
            }

            $before = $merchant->subscription_tier;
            $merchant->forceFill(['subscription_tier' => $tier, 'subscription_expires_at' => $until])->save();
            ActivityLog::record($merchant->id, 'plan.changed', "Plan changed from {$before} to {$tier} until {$until->toDateString()} (console).", 'Merchant', $merchant->id, ['from' => $before, 'to' => $tier]);
        }

        $plan = $merchant->fresh()->entitlements()->toArray();
        $this->table(['Shop', 'Plan set', 'In force', 'Expires'], [[
            "{$merchant->business_name} (#{$merchant->id})", $merchant->subscription_tier, $plan['tier'] ?? '', $merchant->subscription_expires_at?->toDateTimeString() ?? 'never',
        ]]);

        return self::SUCCESS;
    }
}
