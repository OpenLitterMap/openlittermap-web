<?php

namespace App\Providers;

use App\Services\Auth\AdminTwoFactor;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        parent::boot();

        // Horizon::routeSmsNotificationsTo('15556667777');
        // Horizon::routeMailNotificationsTo('example@example.com');
        // Horizon::routeSlackNotificationsTo('slack-webhook-url', '#channel');

        // Horizon::night();
    }

    /**
     * Register the Horizon gate.
     *
     * @return void
     */
    protected function gate()
    {
        Gate::define('viewHorizon', function ($user) {
            return $user->hasRole('superadmin') && app(AdminTwoFactor::class)->passes($user);
        });
    }

    protected function authorization()
    {
        $this->gate();

        // Check directly in every environment. A matching permission can answer a gate early.
        Horizon::auth(function ($request) {
            $user = $request->user();

            return $user?->hasRole('superadmin') && app(AdminTwoFactor::class)->passes($user);
        });
    }
}
