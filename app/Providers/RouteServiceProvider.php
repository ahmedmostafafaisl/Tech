<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(150)->by($request->user()?->id ?: $request->ip());
        });

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            // Support panel login (public; brute-force limited to 10 attempts a minute per IP).
            Route::middleware(['api', 'throttle:10,1'])
                ->prefix('api/support')
                ->post('login', [\App\Http\Controllers\Api\Support\SupportAuthController::class, 'login'])
                ->name('support.login');

            // Supervisor login (public): phone -> OTP -> token. 5 OTP requests / 10 verifications a minute per IP.
            Route::middleware('api')->prefix('api/supervisor/auth')->name('supervisor.auth.')->group(function () {
                Route::post('send-otp', [\App\Http\Controllers\Api\Supervisor\SupervisorAuthController::class, 'sendOtp'])
                    ->middleware('throttle:5,1')->name('send-otp');
                Route::post('verify-otp', [\App\Http\Controllers\Api\Supervisor\SupervisorAuthController::class, 'verifyOtp'])
                    ->middleware('throttle:10,1')->name('verify-otp');
            });

            // Supervisor panel: /api/supervisor/*, for users with the "supervisor" role.
            Route::middleware(['api', 'auth:sanctum', 'role:supervisor'])
                ->prefix('api/supervisor')
                ->name('supervisor.')
                ->group(base_path('routes/supervisor.php'));

            // Support panel: /api/support/*, for users with the "support" (or super_admin) role.
            Route::middleware(['api', 'auth:sanctum', 'role:support|super_admin'])
                ->prefix('api/support')
                ->name('support.')
                ->group(base_path('routes/support.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }
}
