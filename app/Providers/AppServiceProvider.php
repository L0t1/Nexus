<?php

namespace App\Providers;

use App\Services\Courier\CourierServiceInterface;
use App\Services\Courier\DefaultCourierService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(CourierServiceInterface::class, DefaultCourierService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Provider webhooks: generous, per source IP.
        RateLimiter::for('webhooks', fn (Request $request) => Limit::perMinute(600)->by($request->ip()));

        // Public website-chat widget: reads per IP and key, sends per visitor.
        RateLimiter::for('widget', fn (Request $request) => Limit::perMinute(120)->by($request->ip().'|'.$request->route('key')));
        RateLimiter::for('widget-send', fn (Request $request) => [
            Limit::perMinute(12)->by('v|'.$request->header('X-Visitor-Token', $request->ip())),
            Limit::perMinute(30)->by('ip|'.$request->ip()),
        ]);

        // Public order forms.
        RateLimiter::for('order-form', fn (Request $request) => [
            Limit::perMinute(5)->by($request->ip().'|'.$request->route('slug')),
            Limit::perHour(30)->by($request->ip()),
        ]);
    }
}
