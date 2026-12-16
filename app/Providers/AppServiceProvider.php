<?php

namespace App\Providers;

use App\Http\Middleware\ThrottleMcpRequests;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Requests per minute per client IP on the HTTP MCP route.
     */
    public const MCP_REQUESTS_PER_MINUTE = 60;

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
        // Keyed by IP, not by user: the limiter runs before auth so it also
        // slows down guessing tokens.
        RateLimiter::for(ThrottleMcpRequests::LIMITER, fn (Request $request): Limit => Limit::perMinute(self::MCP_REQUESTS_PER_MINUTE)
            ->by($request->ip()));
    }
}
