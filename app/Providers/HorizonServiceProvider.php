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
     * This gate determines who can access Horizon in non-local environments.
     *
     * @return void
     */
    protected function gate()
    {
        Gate::define('viewHorizon', function ($user) {
            return $user->hasRole('superadmin') && app(AdminTwoFactor::class)->passes($user);
        });
    }

    /**
     * Horizon allows everyone in the local environment. Keep that only while two-factor is not enforced.
     * Role and proof are checked here directly, because a matching permission can answer a gate early.
     *
     * @return void
     */
    protected function authorization()
    {
        $this->gate();

        Horizon::auth(function ($request) {
            $twoFactor = app(AdminTwoFactor::class);
            $user = $request->user();

            if (app()->environment('local') && ! $twoFactor->enforced()) {
                return true;
            }

            return $user !== null && $user->hasRole('superadmin') && $twoFactor->passes($user);
        });
    }
}
