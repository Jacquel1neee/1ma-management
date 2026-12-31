<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use App\Services\OrganizationContext;
use App\Services\PlatformAcademyCreation;
use App\Services\PlatformContext;
use App\Services\PlatformOwnerActivation;
use App\Services\PlatformOwnerInvitation;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class PlatformOwnerActivationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function service(): PlatformAcademyCreation
    {
        return app(PlatformAcademyCreation::class);
    }

    private function payload(): array
    {
        return [
            'name' => 'Example Martial Arts Academy',
            'slug' => 'example-martial-arts',
            'student_code_prefix' => 'XMA99',
            'owner_email' => 'owner@example.test',
        ];
    }

    private function fixture(): array
    {
        $user = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
            'password' => Hash::make('PlatformTest123!'),
        ]);

        $user->assignRole('developer');

        config([
            'platform.monitoring_enabled' => true,
            'provisioning.enabled' => true,
            'provisioning.authorized_user_ids' => [
                (int) $user->id,
            ],
        ]);

        $session = new Store(
            'platform-provisioning-test',
            new ArraySessionHandler(120)
        );

        $session->start();

        app(PlatformContext::class)->enter(
            $user,
            $session,
            'PlatformTest123!'
        );

        $request = app('request');

        $request->setLaravelSession($session);

        $request->setUserResolver(
            fn () => $user
        );

        $request->attributes->set('platform_active', true);

        return [$user, $request];
    }

    private function createAcademy(
        Request $request,
        array $changes = []
    ): array {
        return $this->service()->create(
            $request,
            array_replace($this->payload(), $changes),
            'PlatformTest123!'
        );
    }

    private function invitations(): PlatformOwnerInvitation
    {
        return app(PlatformOwnerInvitation::class);
    }

    private function invitationFixture(): array
    {
        [$actor, $request] = $this->fixture();

        $academy = $this->createAcademy($request);

        return [$actor, $request, $academy];
    }

    private function issueFor(
        Request $request,
        array $academy
    ): array {
        return $this->invitations()->issue(
            $request,
            $academy['setup_uuid'],
            'PlatformTest123!'
        );
    }

    private function activationFixture(): array
    {
        [$developer, $request, $academy] = $this->invitationFixture();

        $invite = $this->issueFor($request, $academy);

        $owner = User::factory()->create([
            'email' => 'owner@example.test',
            'is_active' => true,
            'must_change_password' => false,
            'email_verified_at' => now(),
            'password' => Hash::make('OwnerPassword123!'),
        ]);

        config([
            'organization.authorization_enabled' => true,
        ]);

        $session = new Store(
            'owner-activation-test',
            new ArraySessionHandler(120)
        );

        $session->start();

        $request->setLaravelSession($session);

        $request->setUserResolver(
            fn () => $owner
        );

        $request->attributes->set('platform_active', false);

        return [$developer, $owner, $request, $academy, $invite];
    }

    private function activate(
        Request $request,
        array $invite,
        string $password = 'OwnerPassword123!'
    ): array {
        return app(
            PlatformOwnerActivation::class
        )->accept(
            $request,
            $invite['invitation_uuid'],
            $invite['token'],
            $password
        );
    }

    private function activationDenied(
        callable $operation,
        int $status
    ): void {
        try {
            $operation();

            $this->fail('Expected activation denial.');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(
                $status,
                $e->getStatusCode()
            );
        }
    }

    public function test_owner_can_activate_academy(): void
    {
        [, $owner, $request, $academy, $invite] =
            $this->activationFixture();

        $result = $this->activate($request, $invite);

        $this->assertSame('active', $result['status']);

        $this->assertDatabaseHas('organizations', [
            'id' => $academy['organization_id'],
            'is_active' => true,
        ]);

        $this->assertDatabaseHas('organization_memberships', [
            'organization_id' => $academy['organization_id'],
            'user_id' => $owner->id,
            'is_active' => true,
        ]);

        $this->assertDatabaseHas('platform_academy_setups', [
            'organization_id' => $academy['organization_id'],
            'status' => 'active',
        ]);
    }

    public function test_owner_role_is_organization_scoped(): void
    {
        [, $owner, $request, , $invite] =
            $this->activationFixture();

        $result = $this->activate($request, $invite);

        $role = Role::findByName(
            'owner',
            'web'
        );

        $this->assertDatabaseHas('organization_user_roles', [
            'membership_id' => $result['membership_id'],
            'role_id' => $role->id,
        ]);

        $this->assertFalse(
            $owner->fresh()->hasRole('owner')
        );
    }

    public function test_developer_does_not_receive_membership(): void
    {
        [$developer, , $request, $academy, $invite] =
            $this->activationFixture();

        $this->activate($request, $invite);

        $this->assertDatabaseMissing('organization_memberships', [
            'organization_id' => $academy['organization_id'],
            'user_id' => $developer->id,
        ]);
    }

    public function test_invitation_is_consumed(): void
    {
        [, $owner, $request, , $invite] =
            $this->activationFixture();

        $this->activate($request, $invite);

        $row = DB::table('platform_owner_invitations')
            ->where('uuid', $invite['invitation_uuid'])
            ->first();

        $this->assertSame(
            $owner->id,
            (int) $row->accepted_by
        );

        $this->assertNotNull($row->accepted_at);
    }

    public function test_invitation_cannot_be_replayed(): void
    {
        [, , $request, $academy, $invite] =
            $this->activationFixture();

        $this->activate($request, $invite);

        $this->activationDenied(
            fn () => $this->activate($request, $invite),
            410
        );

        $this->assertSame(
            1,
            DB::table('organization_memberships')
                ->where('organization_id', $academy['organization_id'])
                ->count()
        );
    }

    public function test_expired_invitation_rejected(): void
    {
        [, , $request, , $invite] =
            $this->activationFixture();

        $this->travel(49)->hours();

        $this->activationDenied(
            fn () => $this->activate($request, $invite),
            410
        );
    }

    public function test_revoked_invitation_rejected(): void
    {
        [, , $request, , $invite] =
            $this->activationFixture();

        DB::table('platform_owner_invitations')
            ->where('uuid', $invite['invitation_uuid'])
            ->update(['revoked_at' => now()]);

        $this->activationDenied(
            fn () => $this->activate($request, $invite),
            410
        );
    }

    public function test_invalid_token_rejected(): void
    {
        [, , $request, , $invite] =
            $this->activationFixture();

        $invite['token'] = str_repeat('a', 64);

        $this->activationDenied(
            fn () => $this->activate($request, $invite),
            404
        );
    }

    public function test_unknown_invitation_rejected(): void
    {
        [, , $request, , $invite] =
            $this->activationFixture();

        $invite['invitation_uuid'] =
            (string) Str::uuid();

        $this->activationDenied(
            fn () => $this->activate($request, $invite),
            404
        );
    }

    public function test_wrong_password_rejected(): void
    {
        [, , $request, , $invite] =
            $this->activationFixture();

        $this->activationDenied(
            fn () => $this->activate(
                $request,
                $invite,
                'WrongPassword!'
            ),
            403
        );
    }

    public function test_unverified_email_rejected(): void
    {
        [, $owner, $request, , $invite] =
            $this->activationFixture();

        DB::table('users')
            ->where('id', $owner->id)
            ->update(['email_verified_at' => null]);

        $this->activationDenied(
            fn () => $this->activate($request, $invite),
            403
        );
    }

    public function test_wrong_email_rejected(): void
    {
        [, $owner, $request, , $invite] =
            $this->activationFixture();

        DB::table('users')
            ->where('id', $owner->id)
            ->update(['email' => 'other@example.test']);

        $this->activationDenied(
            fn () => $this->activate($request, $invite),
            403
        );
    }

    public function test_inactive_owner_rejected(): void
    {
        [, $owner, $request, , $invite] =
            $this->activationFixture();

        DB::table('users')
            ->where('id', $owner->id)
            ->update(['is_active' => false]);

        $this->activationDenied(
            fn () => $this->activate($request, $invite),
            403
        );
    }

    public function test_owner_password_change_required_rejected(): void
    {
        [, $owner, $request, , $invite] =
            $this->activationFixture();

        DB::table('users')
            ->where('id', $owner->id)
            ->update(['must_change_password' => true]);

        $this->activationDenied(
            fn () => $this->activate($request, $invite),
            403
        );
    }

    public function test_developer_account_cannot_accept_owner_role(): void
    {
        [, $owner, $request, , $invite] =
            $this->activationFixture();

        $owner->assignRole('developer');

        $this->activationDenied(
            fn () => $this->activate($request, $invite),
            403
        );
    }

    public function test_platform_session_rejected(): void
    {
        [, , $request, , $invite] =
            $this->activationFixture();

        $request->session()->put(
            config('platform.session_key'),
            ['role' => 'developer']
        );

        $this->activationDenied(
            fn () => $this->activate($request, $invite),
            403
        );
    }

    public function test_removed_issuer_authorization_rejected(): void
    {
        [, , $request, , $invite] =
            $this->activationFixture();

        config(['provisioning.authorized_user_ids' => []]);

        $this->activationDenied(
            fn () => $this->activate($request, $invite),
            403
        );
    }

    public function test_inactive_issuer_rejected(): void
    {
        [$developer, , $request, , $invite] =
            $this->activationFixture();

        DB::table('users')
            ->where('id', $developer->id)
            ->update(['is_active' => false]);

        $this->activationDenied(
            fn () => $this->activate($request, $invite),
            403
        );
    }

    public function test_revoked_issuer_role_rejected(): void
    {
        [$developer, , $request, , $invite] =
            $this->activationFixture();

        $developer->removeRole('developer');

        $this->activationDenied(
            fn () => $this->activate($request, $invite),
            403
        );
    }

    public function test_feature_lock_blocks_activation(): void
    {
        [, , $request, , $invite] =
            $this->activationFixture();

        config(['provisioning.enabled' => false]);

        $this->activationDenied(
            fn () => $this->activate($request, $invite),
            404
        );
    }

    public function test_organization_authorization_required(): void
    {
        [, , $request, , $invite] =
            $this->activationFixture();

        config(['organization.authorization_enabled' => false]);

        $this->activationDenied(
            fn () => $this->activate($request, $invite),
            404
        );
    }

    public function test_activation_does_not_change_owner_password(): void
    {
        [, $owner, $request, , $invite] =
            $this->activationFixture();

        $before = $owner->password;

        $this->activate($request, $invite);

        $this->assertSame(
            $before,
            $owner->fresh()->password
        );
    }

    public function test_activation_clears_old_business_context(): void
    {
        [, , $request, , $invite] =
            $this->activationFixture();

        $request->session()->put(
            config('active-role.session_key'),
            ['role' => 'coach']
        );

        $request->session()->put(
            OrganizationContext::SESSION_KEY,
            ['organization_id' => 999]
        );

        $this->activate($request, $invite);

        $this->assertFalse(
            $request->session()->exists(
                config('active-role.session_key')
            )
        );

        $this->assertFalse(
            $request->session()->exists(
                OrganizationContext::SESSION_KEY
            )
        );
    }

    public function test_previous_academy_membership_is_preserved(): void
    {
        [, $owner, $request, $academy, $invite] =
            $this->activationFixture();

        $previous = DB::table('organizations')
            ->where('id', '!=', $academy['organization_id'])
            ->first();

        $this->assertNotNull($previous);

        $id = DB::table('organization_memberships')
            ->insertGetId([
                'organization_id' => $previous->id,
                'user_id' => $owner->id,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        $this->activate($request, $invite);

        $this->assertDatabaseHas('organization_memberships', [
            'id' => $id,
            'user_id' => $owner->id,
            'organization_id' => $previous->id,
            'is_active' => true,
        ]);

        $this->assertSame(
            2,
            DB::table('organization_memberships')
                ->where('user_id', $owner->id)
                ->count()
        );
    }

    public function test_activation_failure_rolls_back_everything(): void
    {
        [, , $request, $academy, $invite] =
            $this->activationFixture();

        $this->assertSame('sqlite', DB::getDriverName());

        DB::unprepared(
            "CREATE TRIGGER owner_activation_failure
             BEFORE UPDATE ON platform_academy_setups
             BEGIN
             SELECT RAISE(ABORT, 'Intentional activation failure');
             END"
        );

        try {
            $this->activate($request, $invite);

            $this->fail('Expected activation failure.');
        } catch (QueryException $e) {
            $this->assertStringContainsString(
                'Intentional activation failure',
                $e->getMessage()
            );
        } finally {
            DB::unprepared(
                'DROP TRIGGER IF EXISTS owner_activation_failure'
            );
        }

        $this->assertDatabaseHas('organizations', [
            'id' => $academy['organization_id'],
            'is_active' => false,
        ]);

        $this->assertDatabaseMissing('organization_memberships', [
            'organization_id' => $academy['organization_id'],
        ]);

        $this->assertDatabaseHas('platform_owner_invitations', [
            'uuid' => $invite['invitation_uuid'],
            'accepted_at' => null,
            'accepted_by' => null,
        ]);

        $this->assertDatabaseHas('platform_academy_setups', [
            'organization_id' => $academy['organization_id'],
            'status' => 'pending_owner',
        ]);
    }
}
