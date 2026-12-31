<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use App\Services\PlatformAcademyCreation;
use App\Services\PlatformContext;
use App\Services\PlatformOwnerInvitation;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class PlatformOwnerInvitationTest extends TestCase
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

    private function invitationDenied(
        callable $operation,
        int $status
    ): void {
        try {
            $operation();

            $this->fail('Expected invitation denial.');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(
                $status,
                $e->getStatusCode()
            );
        }
    }

    public function test_developer_can_issue_first_owner_invitation(): void
    {
        [$actor, $request, $academy] = $this->invitationFixture();

        $result = $this->issueFor($request, $academy);

        $this->assertDatabaseHas('platform_owner_invitations', [
            'uuid' => $result['invitation_uuid'],
            'issued_by' => $actor->id,
            'revoked_at' => null,
            'accepted_at' => null,
        ]);
    }

    public function test_invitation_token_is_not_stored_in_plaintext(): void
    {
        [, $request, $academy] = $this->invitationFixture();

        $result = $this->issueFor($request, $academy);

        $stored = DB::table('platform_owner_invitations')
            ->where('uuid', $result['invitation_uuid'])
            ->value('token_hash');

        $this->assertNotSame($result['token'], $stored);

        $this->assertSame(
            hash('sha256', $result['token']),
            $stored
        );

        $this->assertSame(64, strlen($result['token']));
    }

    public function test_invitation_expires_after_48_hours(): void
    {
        $this->freezeTime();

        [, $request, $academy] = $this->invitationFixture();

        $result = $this->issueFor($request, $academy);

        $this->assertSame(
            now()->addHours(48)->getTimestamp(),
            CarbonImmutable::parse(
                $result['expires_at']
            )->getTimestamp()
        );
    }

    public function test_reissue_revokes_old_invitation(): void
    {
        [, $request, $academy] = $this->invitationFixture();

        $first = $this->issueFor($request, $academy);

        $second = $this->issueFor($request, $academy);

        $this->assertNotSame(
            $first['token'],
            $second['token']
        );

        $this->assertNotNull(
            DB::table('platform_owner_invitations')
                ->where('uuid', $first['invitation_uuid'])
                ->value('revoked_at')
        );

        $this->assertSame(
            1,
            DB::table('platform_owner_invitations')
                ->whereNull('revoked_at')
                ->whereNull('accepted_at')
                ->count()
        );
    }

    public function test_developer_can_revoke_invitation(): void
    {
        [$actor, $request, $academy] = $this->invitationFixture();

        $result = $this->issueFor($request, $academy);

        $this->invitations()->revoke(
            $request,
            $academy['setup_uuid'],
            $result['invitation_uuid'],
            'PlatformTest123!'
        );

        $record = DB::table('platform_owner_invitations')
            ->where('uuid', $result['invitation_uuid'])
            ->first();

        $this->assertSame(
            $actor->id,
            (int) $record->revoked_by
        );

        $this->assertNotNull($record->revoked_at);
    }

    public function test_repeated_revocation_is_safe(): void
    {
        [, $request, $academy] = $this->invitationFixture();

        $result = $this->issueFor($request, $academy);

        for ($i = 0; $i < 2; $i++) {
            $this->invitations()->revoke(
                $request,
                $academy['setup_uuid'],
                $result['invitation_uuid'],
                'PlatformTest123!'
            );
        }

        $this->assertSame(
            1,
            DB::table('platform_owner_invitations')
                ->whereNotNull('revoked_at')
                ->count()
        );
    }

    public function test_wrong_developer_password_is_rejected(): void
    {
        [, $request, $academy] = $this->invitationFixture();

        $this->invitationDenied(
            fn () => $this->invitations()->issue(
                $request,
                $academy['setup_uuid'],
                'IncorrectPassword!'
            ),
            403
        );

        $this->assertDatabaseCount(
            'platform_owner_invitations',
            0
        );
    }

    public function test_invitation_requires_provisioning_permission(): void
    {
        [, $request, $academy] = $this->invitationFixture();

        config(['provisioning.authorized_user_ids' => []]);

        $this->invitationDenied(
            fn () => $this->issueFor($request, $academy),
            403
        );
    }

    public function test_invitation_feature_lock(): void
    {
        [, $request, $academy] = $this->invitationFixture();

        config(['provisioning.enabled' => false]);

        $this->invitationDenied(
            fn () => $this->issueFor($request, $academy),
            404
        );
    }

    public function test_revoked_developer_cannot_invite(): void
    {
        [$actor, $request, $academy] = $this->invitationFixture();

        $actor->removeRole('developer');

        $this->invitationDenied(
            fn () => $this->issueFor($request, $academy),
            403
        );
    }

    public function test_inactive_developer_cannot_invite(): void
    {
        [$actor, $request, $academy] = $this->invitationFixture();

        DB::table('users')
            ->where('id', $actor->id)
            ->update(['is_active' => false]);

        $this->invitationDenied(
            fn () => $this->issueFor($request, $academy),
            403
        );
    }

    public function test_missing_setup_is_rejected(): void
    {
        [, $request] = $this->fixture();

        $this->invitationDenied(
            fn () => $this->invitations()->issue(
                $request,
                (string) Str::uuid(),
                'PlatformTest123!'
            ),
            404
        );
    }

    public function test_active_academy_cannot_receive_first_owner_invitation(): void
    {
        [, $request, $academy] = $this->invitationFixture();

        DB::table('organizations')
            ->where('id', $academy['organization_id'])
            ->update(['is_active' => true]);

        $this->invitationDenied(
            fn () => $this->issueFor($request, $academy),
            409
        );
    }

    public function test_cross_academy_revocation_is_rejected(): void
    {
        [, $request, $first] = $this->invitationFixture();

        $second = $this->createAcademy($request, [
            'name' => 'Another Academy',
            'slug' => 'another-academy',
            'student_code_prefix' => 'AN99',
        ]);

        $result = $this->issueFor($request, $first);

        $this->invitationDenied(
            fn () => $this->invitations()->revoke(
                $request,
                $second['setup_uuid'],
                $result['invitation_uuid'],
                'PlatformTest123!'
            ),
            404
        );

        $this->assertDatabaseHas('platform_owner_invitations', [
            'uuid' => $result['invitation_uuid'],
            'revoked_at' => null,
        ]);
    }

    public function test_invitation_does_not_activate_academy(): void
    {
        [, $request, $academy] = $this->invitationFixture();

        $this->issueFor($request, $academy);

        $this->assertDatabaseHas('organizations', [
            'id' => $academy['organization_id'],
            'is_active' => false,
        ]);

        $this->assertDatabaseHas('platform_academy_setups', [
            'organization_id' => $academy['organization_id'],
            'status' => 'pending_owner',
        ]);
    }

    public function test_invitation_does_not_create_membership(): void
    {
        [, $request, $academy] = $this->invitationFixture();

        $this->issueFor($request, $academy);

        $this->assertDatabaseMissing(
            'organization_memberships',
            ['organization_id' => $academy['organization_id']]
        );
    }

    public function test_invitation_does_not_create_user(): void
    {
        [, $request, $academy] = $this->invitationFixture();

        $before = DB::table('users')->count();

        $this->issueFor($request, $academy);

        $this->assertSame(
            $before,
            DB::table('users')->count()
        );
    }

    public function test_developer_account_cannot_be_invited_as_owner(): void
    {
        [, $request, $academy] = $this->invitationFixture();

        $target = User::factory()->create([
            'email' => 'owner@example.test',
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $target->assignRole('developer');

        $this->invitationDenied(
            fn () => $this->issueFor($request, $academy),
            409
        );
    }

    public function test_existing_active_account_can_receive_invitation(): void
    {
        [, $request, $academy] = $this->invitationFixture();

        $target = User::factory()->create([
            'email' => 'owner@example.test',
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $password = $target->password;

        $this->issueFor($request, $academy);

        $this->assertSame(
            $password,
            $target->fresh()->password
        );

        $this->assertDatabaseMissing(
            'organization_memberships',
            [
                'user_id' => $target->id,
                'organization_id' => $academy['organization_id'],
            ]
        );
    }

    public function test_inactive_owner_account_is_rejected(): void
    {
        [, $request, $academy] = $this->invitationFixture();

        User::factory()->create([
            'email' => 'owner@example.test',
            'is_active' => false,
            'must_change_password' => false,
        ]);

        $this->invitationDenied(
            fn () => $this->issueFor($request, $academy),
            409
        );
    }

    public function test_failed_reissue_preserves_previous_invitation(): void
    {
        [, $request, $academy] = $this->invitationFixture();

        $first = $this->issueFor($request, $academy);

        $this->assertSame(
            'sqlite',
            DB::getDriverName()
        );

        DB::unprepared(
            "CREATE TRIGGER platform_invitation_failure
             BEFORE INSERT ON platform_owner_invitations
             BEGIN
             SELECT RAISE(ABORT, 'Intentional invitation failure');
             END"
        );

        try {
            $this->issueFor($request, $academy);

            $this->fail('Expected invitation failure.');
        } catch (QueryException $e) {
            $this->assertStringContainsString(
                'Intentional invitation failure',
                $e->getMessage()
            );
        } finally {
            DB::unprepared(
                'DROP TRIGGER IF EXISTS platform_invitation_failure'
            );
        }

        $this->assertDatabaseHas('platform_owner_invitations', [
            'uuid' => $first['invitation_uuid'],
            'revoked_at' => null,
        ]);

        $this->assertDatabaseCount(
            'platform_owner_invitations',
            1
        );
    }
}
