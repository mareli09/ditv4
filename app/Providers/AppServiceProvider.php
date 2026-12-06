<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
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
        // 4CESO ML gates: view results (CESO, IT), label activities (CESO), manage models (IT)
        Gate::define('ml.view', fn (User $user) => in_array($user->role, ['CESO', 'IT'], true));
        Gate::define('ml.label', fn (User $user) => $user->role === 'CESO');
        Gate::define('ml.manage', fn (User $user) => $user->role === 'IT');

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
