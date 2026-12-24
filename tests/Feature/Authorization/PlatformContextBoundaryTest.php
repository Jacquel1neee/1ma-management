<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use App\Services\ActiveRoleAuthorization;
use App\Services\ActiveRoleContext;
use App\Services\ActiveRoleGate;
use App\Services\OrganizationAuthorization;
use App\Services\OrganizationContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Tests\TestCase;

class PlatformContextBoundaryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_platform_context_blocks_legacy_role_resolution(): void
    {
        $user = $this->makeAdmin();
        $session = $this->makeBoundarySession($user);

        $this->assertNull(
            app(ActiveRoleContext::class)->resolve($user, $session)
        );
    }

    public function test_platform_context_blocks_organization_resolution(): void
    {
        $user = $this->makeAdmin();
        $session = $this->makeBoundarySession($user);

        $this->assertNull(
            app(OrganizationContext::class)->resolve($user, $session)
        );

        $this->assertNull(
            app(OrganizationAuthorization::class)->role($user, $session)
        );

        $this->assertTrue(
            app(OrganizationAuthorization::class)
                ->permissions($user, $session)->isEmpty()
        );
    }

    public function test_platform_context_blocks_business_gate_even_with_forged_attributes(): void
    {
        $user = $this->makeAdmin();
        $session = $this->makeBoundarySession($user);

        $request = Request::create('/platform/dashboard');

        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => $user);

        $request->attributes->set('active_role', 'admin');
        $request->attributes->set('organization_id', 1);
        $request->attributes->set('platform_active', true);

        $this->app->instance('request', $request);

        $this->assertNull(
            app(ActiveRoleAuthorization::class)->role($user)
        );

        $this->assertTrue(
            app(ActiveRoleAuthorization::class)
                ->permissions($user)->isEmpty()
        );

        foreach ([
            'students.view',
            'students.update',
            'payments.approve',
            'payroll.view-all',
            'staff.update',
            'settings.manage',
            'staff-policy.update',
        ] as $ability) {
            $this->assertFalse(
                app(ActiveRoleGate::class)->check($user, $ability)
            );
        }
    }

    public function test_invalid_platform_context_also_blocks_business_roles(): void
    {
        $user = $this->makeAdmin();
        $session = $this->makeBoundarySession($user);

        $session->put(config('platform.session_key'), 'invalid');

        $this->assertNull(
            app(ActiveRoleContext::class)->resolve($user, $session)
        );

        $this->assertNull(
            app(OrganizationContext::class)->resolve($user, $session)
        );
    }

    public function test_normal_admin_role_remains_available(): void
    {
        $user = $this->makeAdmin();
        $session = $this->makeBoundarySession($user);

        $session->forget(config('platform.session_key'));

        $this->assertSame(
            'admin',
            app(ActiveRoleContext::class)->resolve($user, $session)
        );
    }

    private function makeAdmin(): User
    {
        $user = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $user->assignRole('admin');

        return $user;
    }

    private function makeBoundarySession(User $user): Store
    {
        $session = new Store(
            'platform-boundary',
            new ArraySessionHandler(120)
        );

        $session->start();

        $session->put(config('platform.session_key'), [
            'user_id' => $user->getKey(),
            'role' => 'developer',
        ]);

        $session->put(config('active-role.session_key'), [
            'user_id' => $user->getKey(),
            'role' => 'admin',
        ]);

        return $session;
    }
}
