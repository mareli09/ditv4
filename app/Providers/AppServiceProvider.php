<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rules\Password;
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
        // §23 A9: https URLs in production; one password policy for every password set in the app
        if (config('security.force_https')) {
            URL::forceScheme('https');
        }
        Password::defaults(fn () => Password::min(max(8, (int) config('security.password_min_length')))->letters()->numbers());

        // Public feedback form (§23 A4): ML_FEEDBACK_RATE_LIMIT submissions per minute per client. The limiter key
        // lives only in the cache (hashed by Laravel) and is never stored with the feedback.
        RateLimiter::for('public-feedback', fn (Request $request) => Limit::perMinute(max(1, (int) config('ml.feedback_rate_limit')))
            ->by('public-feedback|' . $request->ip()));

        // 4CESO ML gates: view results (CESO, IT, Researcher), label activities (CESO), manage models (IT).
        // Partner-institution users never see ML results or IT pages (CLAUDE.md §23.1); they may label
        // their own institution's activities (the Activity scope limits what they can reach).
        $host = fn (User $user) => !$user->isPartner();
        Gate::define('ml.view', fn (User $user) => $host($user) && in_array($user->role, ['CESO', 'IT', 'Researcher'], true));
        Gate::define('ml.label', fn (User $user) => $user->role === 'CESO');
        Gate::define('ml.manage', fn (User $user) => $host($user) && $user->role === 'IT');
        // Phase 2: pilot reports and exports (Researcher + IT); Researcher cannot activate models
        Gate::define('research.view', fn (User $user) => $host($user) && in_array($user->role, ['Researcher', 'IT'], true));

        \Illuminate\Support\Facades\View::composer('*', function ($view) {
            $rawContents = \App\Models\WebsiteContent::all();
            $contents = $rawContents->groupBy('key')->map(function ($item) {
                return $item->first()->value;
            })->toArray();

            $view->with('contents', $contents);
            // colour palette: personal choice, else the CMS site palette
            $view->with('theme', \App\Services\ThemeService::resolve(auth()->user(), $contents));
        });
    }
}
