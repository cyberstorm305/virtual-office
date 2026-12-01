<?php

namespace App\Providers;

use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(CurrentWorkspace::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('pair', fn (Request $request) => Limit::perMinute(10)->by('pair|'.$request->ip()));
        RateLimiter::for('invite', fn (Request $request) => Limit::perMinute(10)->by('invite|'.$request->ip()));
        RateLimiter::for('password-email', fn (Request $request) => Limit::perMinute(5)->by('password-email|'.$request->ip()));
        RateLimiter::for('report', fn (Request $request) => Limit::perMinute(60)->by('report|'.$request->user()?->id));

        // Behind a proxy that ends HTTPS, links must still be https. Plain-http installs (a LAN) stay http.
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }
    }
}
