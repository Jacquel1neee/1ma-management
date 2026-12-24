<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use App\Services\PlatformContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PlatformContextTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        config(['platform.monitoring_enabled' => true]);
    }

    private function account(
        string $role = 'developer'
    ): User {
        $user = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
            'password' => Hash::make('PlatformTest123!'),
        ]);

        $user->assignRole($role);

        return $user;
    }

    private function makePlatformSession(): Store
    {
        $session = new Store(
            'platform-test',
            new ArraySessionHandler(120)
        );

        $session->start();

        return $session;
    }

    public function test_developer_can_enter_without_membership(): void
    {
        $user = $this->account();
        $session = $this->makePlatformSession();

        $this->assertDatabaseMissing(
            'organization_memberships',
            ['user_id' => $user->id]
        );

        $context = app(PlatformContext::class);

        $context->enter(
            $user,
            $session,
            'PlatformTest123!'
        );

        $this->assertTrue($context->resolve($user, $session));
    }

    public function test_entering_clears_academy_context(): void
    {
        $user = $this->account();
        $user->assignRole(['admin', 'coach']);

        $session = $this->makePlatformSession();

        $session->put(config('active-role.session_key'), [
            'user_id' => $user->id,
            'role' => 'admin',
        ]);

        $session->put(config('organization.session_key'), [
            'user_id' => $user->id,
            'organization_id' => 1,
        ]);

        $oldId = $session->getId();

        $context = app(PlatformContext::class);

        $context->enter(
            $user,
            $session,
            'PlatformTest123!'
        );

        $this->assertNotSame($oldId, $session->getId());

        $this->assertFalse(
            $session->exists(config('active-role.session_key'))
        );

        $this->assertFalse(
            $session->exists(config('organization.session_key'))
        );

        $this->assertTrue($context->resolve($user, $session));

        $this->assertTrue($user->hasRole('admin'));
        $this->assertTrue($user->hasRole('coach'));
    }

    public function test_owner_cannot_enter_platform(): void
    {
        $this->expectException(HttpException::class);

        app(PlatformContext::class)->enter(
            $this->account('owner'),
            $this->makePlatformSession(),
            'PlatformTest123!'
        );
    }

    public function test_wrong_password_is_rejected(): void
    {
        $this->expectException(HttpException::class);

        app(PlatformContext::class)->enter(
            $this->account(),
            $this->makePlatformSession(),
            'WrongPassword'
        );
    }

    public function test_disabled_platform_rejects_entry(): void
    {
        config(['platform.monitoring_enabled' => false]);

        $this->expectException(HttpException::class);

        app(PlatformContext::class)->enter(
            $this->account(),
            $this->makePlatformSession(),
            'PlatformTest123!'
        );
    }

    public function test_platform_context_cannot_be_shared(): void
    {
        $user = $this->account();
        $other = $this->account();
        $session = $this->makePlatformSession();

        $context = app(PlatformContext::class);

        $context->enter(
            $user,
            $session,
            'PlatformTest123!'
        );

        $this->assertFalse(
            $context->resolve($other, $session)
        );
    }

    public function test_revoked_developer_loses_platform_access(): void
    {
        $user = $this->account();
        $session = $this->makePlatformSession();

        $context = app(PlatformContext::class);

        $context->enter(
            $user,
            $session,
            'PlatformTest123!'
        );

        $user->removeRole('developer');

        $this->assertFalse(
            $context->resolve($user, $session)
        );
    }

    public function test_mixed_context_is_rejected(): void
    {
        $user = $this->account();
        $session = $this->makePlatformSession();

        $context = app(PlatformContext::class);

        $context->enter(
            $user,
            $session,
            'PlatformTest123!'
        );

        $session->put(config('active-role.session_key'), [
            'user_id' => $user->id,
            'role' => 'admin',
        ]);

        $this->assertFalse(
            $context->resolve($user, $session)
        );
    }

    public function test_leaving_clears_platform_context(): void
    {
        $user = $this->account();
        $session = $this->makePlatformSession();

        $context = app(PlatformContext::class);

        $context->enter(
            $user,
            $session,
            'PlatformTest123!'
        );

        $oldId = $session->getId();

        $context->leave($session);

        $this->assertFalse($context->selected($session));

        $this->assertFalse(
            $context->resolve($user, $session)
        );

        $this->assertNotSame($oldId, $session->getId());
    }

    public function test_deactivated_developer_loses_access(): void
    {
        $user = $this->account();
        $session = $this->makePlatformSession();

        $context = app(PlatformContext::class);

        $context->enter(
            $user,
            $session,
            'PlatformTest123!'
        );

        $user->forceFill(['is_active' => false])->save();

        $this->assertFalse(
            $context->resolve($user, $session)
        );
    }
}
