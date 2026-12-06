<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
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
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Outside production, lazy loading a relation throws, so N+1 queries
        // show up in development and in the tests instead of in production.
        Model::preventLazyLoading(! $this->app->isProduction());

        // Provider webhooks: generous, per source IP.
        RateLimiter::for('webhooks', fn (Request $request) => Limit::perMinute(600)->by($request->ip()));

        // Public website-chat widget: reads per IP and key, sends per visitor.
        RateLimiter::for('widget', fn (Request $request) => Limit::perMinute(120)->by($request->ip().'|'.$request->route('key')));
        RateLimiter::for('widget-send', fn (Request $request) => [
            Limit::perMinute(12)->by('v|'.$request->header('X-Visitor-Token', $request->ip())),
            Limit::perMinute(30)->by('ip|'.$request->ip()),
        ]);
        // Customer photos are stored, so they get a tighter hourly cap.
        RateLimiter::for('widget-upload', fn (Request $request) => Limit::perHour(20)->by('up|'.$request->ip()));

        // Public order forms.
        RateLimiter::for('order-form', fn (Request $request) => [
            Limit::perMinute(5)->by($request->ip().'|'.$request->route('slug')),
            Limit::perHour(30)->by($request->ip()),
        ]);
    }
}
