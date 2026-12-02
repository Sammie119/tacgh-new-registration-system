<?php

namespace App\Providers;

use App\Enums\RolesEnum;
use App\Models\Admin\Event;
use App\Models\Admin\EventVenue;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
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
    public function boot(UrlGenerator $url): void
    {
        //        if (env('APP_ENV') === 'production') {
        //            URL::forceScheme('https');
        //        }

        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }

        Paginator::useBootstrapFive();

        // The admin header shows which event every page is working on, and
        // lets admins switch event from anywhere.
        View::composer('layouts.navbar', function ($view) {
            $user = Auth::user();
            $event = $user?->event_id ? Event::find($user->event_id) : null;
            $canSwitch = $user && $user->hasAnyRole([RolesEnum::SYSTEMADMIN->value, RolesEnum::SUPERADMIN->value]);

            $view->with([
                'activeEvent' => $event,
                'activeVenue' => $event?->venue_id ? EventVenue::find($event->venue_id) : null,
                'switchableEvents' => $canSwitch
                    ? Event::where('active_flag', 1)->orderByDesc('start_date')->get(['id', 'name', 'start_date'])
                    : collect(),
                'canSearchRegistrants' => $user && $user->hasAnyRole([
                    RolesEnum::SYSTEMADMIN->value, RolesEnum::ROOMALLOCATOR->value, RolesEnum::SUPERADMIN->value,
                ]),
            ]);
        });
    }
}
