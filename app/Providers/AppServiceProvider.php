<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One branch context per request (resolved by ApplyBranchContext).
        $this->app->scoped(\App\Support\BranchContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Every @csrf form also carries the branch context it was rendered in (stale-tab guard).
        \Illuminate\Support\Facades\Blade::directive('csrf', fn () => '<?php echo csrf_field(); echo app(\\App\\Support\\BranchContext::class)->formField(); ?>');
        \Illuminate\Support\Facades\RateLimiter::for('inquiry-submit', fn (\Illuminate\Http\Request $request) => [
            \Illuminate\Cache\RateLimiting\Limit::perMinutes(10, 5)->by('inquiry:10m:'.$request->ip()),
            \Illuminate\Cache\RateLimiting\Limit::perHour(20)->by('inquiry:hour:'.$request->ip()),
        ]);
    }
}
