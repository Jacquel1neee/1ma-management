<?php

namespace App\Providers;

use App\Models\User;
use App\Policies\StaffPolicy;
use App\Services\ActiveRoleGate;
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

        Gate::before(function (
            User $user,
            string $ability
        ): ?bool {
            return app(
                ActiveRoleGate::class
            )->check($user, $ability);
        });

        Gate::define(
            'staff-policy.view-any',
            [StaffPolicy::class, 'viewAny']
        );

        Gate::define(
            'staff-policy.view',
            [StaffPolicy::class, 'view']
        );

        Gate::define(
            'staff-policy.create',
            [StaffPolicy::class, 'create']
        );

        Gate::define(
            'staff-policy.update',
            [StaffPolicy::class, 'update']
        );

        Gate::define(
            'staff-policy.change-status',
            [StaffPolicy::class, 'changeStatus']
        );

        Gate::define(
            'staff-policy.view-permissions',
            [StaffPolicy::class, 'viewPermissions']
        );

        Gate::define(
            'staff-policy.assign-permission',
            [StaffPolicy::class, 'assignPermission']
        );

        Gate::define(
            'staff-policy.revoke-permission',
            [StaffPolicy::class, 'revokePermission']
        );
    }
}
