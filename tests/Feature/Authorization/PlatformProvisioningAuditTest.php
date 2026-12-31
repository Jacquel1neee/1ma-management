<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use App\Services\PlatformAcademyCreation;
use App\Services\PlatformContext;
use App\Services\PlatformOwnerActivation;
use App\Services\PlatformOwnerInvitation;
use App\Services\PlatformProvisioningAudit;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class PlatformProvisioningAuditTest extends TestCase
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

    private function auditRows()
    {
        return DB::table('platform_provisioning_audits')
            ->orderBy('id')
            ->get();
    }

    private function failAuditWrites(): void
    {
        $this->assertSame('sqlite', DB::getDriverName());

        DB::unprepared(
            "CREATE TRIGGER provisioning_audit_failure
             BEFORE INSERT ON platform_provisioning_audits
             BEGIN
             SELECT RAISE(ABORT, 'Intentional audit failure');
             END"
        );
    }

    private function expectAuditFailure(callable $operation): void
    {
        $this->failAuditWrites();

        try {
            $operation();

            $this->fail('Expected audit failure.');
        } catch (QueryException $e) {
            $this->assertStringContainsString(
                'Intentional audit failure',
                $e->getMessage()
            );
        } finally {
            DB::unprepared(
                'DROP TRIGGER IF EXISTS provisioning_audit_failure'
            );
        }
    }

    public function test_academy_creation_is_audited(): void
    {
        [$actor, , $academy] = $this->invitationFixture();

        $this->assertDatabaseHas('platform_provisioning_audits', [
            'organization_id' => $academy['organization_id'],
            'actor_id' => $actor->id,
            'setup_uuid' => $academy['setup_uuid'],
            'action' => 'academy_created',
            'invitation_uuid' => null,
        ]);

        $this->assertCount(1, $this->auditRows());
    }

    public function test_invitation_issue_is_audited(): void
    {
        [$actor, $request, $academy] = $this->invitationFixture();

        $invite = $this->issueFor($request, $academy);

        $this->assertDatabaseHas('platform_provisioning_audits', [
            'organization_id' => $academy['organization_id'],
            'actor_id' => $actor->id,
            'action' => 'owner_invitation_issued',
            'invitation_uuid' => $invite['invitation_uuid'],
        ]);

        $this->assertCount(2, $this->auditRows());
    }

    public function test_reissue_audits_both_events(): void
    {
        [, $request, $academy] = $this->invitationFixture();

        $first = $this->issueFor($request, $academy);
        $second = $this->issueFor($request, $academy);

        $this->assertDatabaseHas('platform_provisioning_audits', [
            'action' => 'owner_invitation_revoked',
            'invitation_uuid' => $first['invitation_uuid'],
        ]);

        $this->assertDatabaseHas('platform_provisioning_audits', [
            'action' => 'owner_invitation_reissued',
            'invitation_uuid' => $second['invitation_uuid'],
        ]);

        $this->assertCount(4, $this->auditRows());
    }

    public function test_explicit_revocation_is_audited(): void
    {
        [$actor, $request, $academy] = $this->invitationFixture();

        $invite = $this->issueFor($request, $academy);

        $this->invitations()->revoke(
            $request,
            $academy['setup_uuid'],
            $invite['invitation_uuid'],
            'PlatformTest123!'
        );

        $this->assertDatabaseHas('platform_provisioning_audits', [
            'actor_id' => $actor->id,
            'action' => 'owner_invitation_revoked',
            'invitation_uuid' => $invite['invitation_uuid'],
        ]);
    }

    public function test_repeated_revocation_does_not_duplicate_audit(): void
    {
        [, $request, $academy] = $this->invitationFixture();

        $invite = $this->issueFor($request, $academy);

        for ($i = 0; $i < 2; $i++) {
            $this->invitations()->revoke(
                $request,
                $academy['setup_uuid'],
                $invite['invitation_uuid'],
                'PlatformTest123!'
            );
        }

        $this->assertSame(
            1,
            DB::table('platform_provisioning_audits')
                ->where('action', 'owner_invitation_revoked')
                ->count()
        );
    }

    public function test_owner_activation_is_audited(): void
    {
        [, $owner, $request, $academy, $invite] =
            $this->activationFixture();

        $this->activate($request, $invite);

        $this->assertDatabaseHas('platform_provisioning_audits', [
            'organization_id' => $academy['organization_id'],
            'actor_id' => $owner->id,
            'action' => 'owner_activated',
            'setup_uuid' => $academy['setup_uuid'],
            'invitation_uuid' => $invite['invitation_uuid'],
        ]);
    }

    public function test_complete_provisioning_event_order(): void
    {
        [, , $request, , $invite] =
            $this->activationFixture();

        $this->activate($request, $invite);

        $this->assertSame(
            [
                'academy_created',
                'owner_invitation_issued',
                'owner_activated',
            ],
            $this->auditRows()->pluck('action')->all()
        );
    }

    public function test_audit_excludes_sensitive_information(): void
    {
        [, , $request, , $invite] =
            $this->activationFixture();

        $this->activate($request, $invite);

        $json = json_encode(
            $this->auditRows(),
            JSON_THROW_ON_ERROR
        );

        foreach ([
            'owner@example.test',
            'PlatformTest123!',
            'OwnerPassword123!',
            $invite['token'],
            hash('sha256', $invite['token']),
        ] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
    }

    public function test_audit_table_has_no_sensitive_columns(): void
    {
        $columns = Schema::getColumnListing(
            'platform_provisioning_audits'
        );

        foreach ([
            'password',
            'email',
            'owner_email',
            'owner_email_encrypted',
            'token',
            'token_hash',
            'bank_account',
            'salary',
        ] as $column) {
            $this->assertNotContains($column, $columns);
        }
    }

    public function test_failed_password_does_not_record_success(): void
    {
        [, , $request, , $invite] =
            $this->activationFixture();

        $before = $this->auditRows()->count();

        $this->activationDenied(
            fn () => $this->activate(
                $request,
                $invite,
                'IncorrectPassword!'
            ),
            403
        );

        $this->assertCount($before, $this->auditRows());
    }

    public function test_creation_audit_failure_rolls_back(): void
    {
        [, $request] = $this->fixture();

        $before = DB::table('organizations')->count();

        $this->expectAuditFailure(
            fn () => $this->createAcademy($request)
        );

        $this->assertSame(
            $before,
            DB::table('organizations')->count()
        );

        $this->assertDatabaseMissing(
            'student_prefix_registry',
            ['prefix' => 'XMA99']
        );

        $this->assertDatabaseCount(
            'platform_academy_setups',
            0
        );
    }

    public function test_issue_audit_failure_rolls_back(): void
    {
        [, $request, $academy] =
            $this->invitationFixture();

        $this->expectAuditFailure(
            fn () => $this->issueFor($request, $academy)
        );

        $this->assertDatabaseCount(
            'platform_owner_invitations',
            0
        );

        $this->assertCount(1, $this->auditRows());
    }

    public function test_revocation_audit_failure_rolls_back(): void
    {
        [, $request, $academy] =
            $this->invitationFixture();

        $invite = $this->issueFor($request, $academy);

        $this->expectAuditFailure(
            fn () => $this->invitations()->revoke(
                $request,
                $academy['setup_uuid'],
                $invite['invitation_uuid'],
                'PlatformTest123!'
            )
        );

        $this->assertDatabaseHas('platform_owner_invitations', [
            'uuid' => $invite['invitation_uuid'],
            'revoked_at' => null,
        ]);
    }

    public function test_activation_audit_failure_rolls_back(): void
    {
        [, , $request, $academy, $invite] =
            $this->activationFixture();

        $this->expectAuditFailure(
            fn () => $this->activate($request, $invite)
        );

        $this->assertDatabaseHas('organizations', [
            'id' => $academy['organization_id'],
            'is_active' => false,
        ]);

        $this->assertDatabaseMissing(
            'organization_memberships',
            ['organization_id' => $academy['organization_id']]
        );

        $this->assertDatabaseHas('platform_owner_invitations', [
            'uuid' => $invite['invitation_uuid'],
            'accepted_at' => null,
        ]);

        $this->assertDatabaseHas('platform_academy_setups', [
            'organization_id' => $academy['organization_id'],
            'status' => 'pending_owner',
        ]);
    }

    public function test_unknown_audit_action_rejected(): void
    {
        [$actor, , $academy] = $this->invitationFixture();

        $this->expectException(\InvalidArgumentException::class);

        DB::transaction(
            fn () => app(
                PlatformProvisioningAudit::class
            )->record(
                $actor,
                'unauthorized_action',
                $academy['organization_id'],
                $academy['setup_uuid']
            )
        );
    }

    public function test_cross_academy_audit_rejected(): void
    {
        [$actor, $request, $first] =
            $this->invitationFixture();

        $second = $this->createAcademy($request, [
            'name' => 'Second Academy',
            'slug' => 'second-academy',
            'student_code_prefix' => 'SA99',
        ]);

        $this->expectException(\LogicException::class);

        DB::transaction(
            fn () => app(
                PlatformProvisioningAudit::class
            )->record(
                $actor,
                'academy_created',
                $first['organization_id'],
                $second['setup_uuid']
            )
        );
    }

    public function test_audit_identifiers_are_unique(): void
    {
        [, , $request, , $invite] =
            $this->activationFixture();

        $this->activate($request, $invite);

        $ids = $this->auditRows()->pluck('uuid');

        $this->assertCount(3, $ids);

        $this->assertCount(3, $ids->unique());

        foreach ($ids as $id) {
            $this->assertTrue(
                Str::isUuid($id)
            );
        }
    }
}
