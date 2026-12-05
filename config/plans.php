<?php

/*
|--------------------------------------------------------------------------
| Subscription plans
|--------------------------------------------------------------------------
|
| The single source of truth for what each plan includes. Everything that
| gates access (route middleware, controllers, jobs, the Inertia props the
| frontend uses to lock navigation) reads from here through
| App\Support\Entitlements. Never hard-code a plan check anywhere else.
|
| Limits: null means unlimited. Order limits count orders created in the
| current calendar month in the merchant's timezone. Team members count
| staff users including the owner. AI credits are consumed by AI
| extraction, suggested replies, summaries and auto-replies.
|
*/

$starter = [
    'inbox', 'orders', 'contacts', 'products', 'analytics', 'tags',
    'templates', 'returns', 'exports', 'order_forms', 'website_chat',
];

$pro = array_merge($starter, [
    'advanced_analytics', 'invoices', 'coupons', 'team', 'team_activity',
    'storefront', 'telegram', 'followups', 'ai_extraction', 'ai_assist',
    'whatsapp_sync', 'couriers', 'cod_reconciliation',
]);

$ultimate = array_merge($pro, [
    'ai_chat', 'broadcasts', 'csat', 'forecast', 'priority_inbox',
    'custom_branding',
]);

return [

    'default' => 'starter',

    // Tier given to new self-service registrations, and for how long.
    'trial' => [
        'tier' => env('PLAN_TRIAL_TIER', 'pro'),
        'days' => (int) env('PLAN_TRIAL_DAYS', 30),
    ],

    // Shown on the plan page as the way to change plans until a payment
    // provider is integrated.
    'sales_email' => env('PLAN_SALES_EMAIL', 'sales@nexus.example'),

    'tiers' => [
        'starter' => [
            'name' => 'Starter',
            'price_eur' => 0,
            'features' => $starter,
            'limits' => [
                'orders_per_month' => 100,
                'channels' => 1,
                'team_members' => 1,
                'ai_credits_per_month' => 0,
            ],
        ],
        'pro' => [
            'name' => 'Pro',
            'price_eur' => 29,
            'features' => $pro,
            'limits' => [
                'orders_per_month' => 2000,
                'channels' => 5,
                'team_members' => 5,
                'ai_credits_per_month' => 1000,
            ],
        ],
        'ultimate' => [
            'name' => 'Ultimate',
            'price_eur' => 79,
            'features' => $ultimate,
            'limits' => [
                'orders_per_month' => null,
                'channels' => null,
                'team_members' => 20,
                'ai_credits_per_month' => 5000,
            ],
        ],
    ],
];
