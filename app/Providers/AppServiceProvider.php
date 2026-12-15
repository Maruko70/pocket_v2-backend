<?php

namespace App\Providers;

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
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        date_default_timezone_set('Africa/Khartoum');

        // Keyed by account first: many patients share one mobile-carrier IP.
        RateLimiter::for('login', function (Request $request) {
            $phone = preg_replace('/\D+/', '', (string) $request->input('phone'));

            return [
                Limit::perMinute(5)->by('login:'.substr($phone, -9).'|'.$request->ip()),
                Limit::perHour(30)->by('login-phone:'.substr($phone, -9)),
                Limit::perMinute(60)->by('login-ip:'.$request->ip()),
            ];
        });
    }
}
