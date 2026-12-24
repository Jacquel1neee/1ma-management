<?php

namespace Tests\Feature\Authorization;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\OrganizationStaffStatusService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrganizationStaffStatusTest extends TestCase
{
    use RefreshDatabase;

    private Organization $local;

    private Organization $external;

    private User $admin;

    private User $coach;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        config([
            'organization.authorization_enabled' => true,
            'organization.switching_enabled' => false,
        ]);

        $this->local = Organization::query()
            ->where('slug', config('organization.default_slug'))
            ->firstOrFail();

        $this->external = new Organization;

        $this->external->forceFill([
            'name' => 'External Academy',
            'slug' => 'external-academy',
            'student_code_prefix' => 'EXT',
            'is_active' => true,
        ])->saveOrFail();

        $this->admin = User::factory()->create();
        $this->coach = User::factory()->create();

        $this->assign($this->admin, $this->local, 'admin');
        $this->assign($this->coach, $this->local, 'coach');
        $this->assign($this->coach, $this->external, 'coach');

        Route::middleware(['web', 'auth'])
            ->patch(
                '/_test/organization-staff-status/{target}',
                function (Request $request, int $target) {
                    $data = $request->validate([
                        'active' => ['required', 'boolean'],
                        'reason' => ['nullable', 'string', 'max:500'],
                    ]);

                    app(OrganizationStaffStatusService::class)
                        ->change(
                            $request->user(),
                            User::findOrFail($target),
                            (bool) $data['active'],
                            $data['reason'] ?? null,
                            $request
                        );

                    return response()->json(['success' => true]);
                }
            );

        $this->select($this->admin, 'admin');
    }

    private function assign(
        User $user,
        Organization $organization,
        string $role
    ): OrganizationMembership {
        $membership = OrganizationMembership::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $user->id)
            ->first();

        if (! $membership) {
            $membership = new OrganizationMembership;

            $membership->forceFill([
                'organization_id' => $organization->id,
                'user_id' => $user->id,
                'is_active' => true,
            ])->saveOrFail();
        }

        $assignment = new OrganizationUserRole;

        $assignment->forceFill([
            'membership_id' => $membership->id,
            'role_id' => Role::findByName($role, 'web')->id,
        ])->saveOrFail();

        return $membership;
    }

    private function select(User $user, string $role): void
    {
        $this->actingAs($user)->withSession([
            config('organization.session_key') => [
                'user_id' => $user->id,
                'organization_id' => $this->local->id,
            ],
            config('active-role.session_key') => [
                'user_id' => $user->id,
                'role' => $role,
            ],
        ]);
    }

    private function membership(
        User $user,
        Organization $organization
    ): OrganizationMembership {
        return OrganizationMembership::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $user->id)
            ->firstOrFail();
    }

    private function change(
        User $target,
        bool $active,
        ?string $reason = 'Membership status test'
    ) {
        return $this->patchJson(
            '/_test/organization-staff-status/'.$target->id,
            [
                'active' => $active,
                'reason' => $reason,
            ]
        );
    }

    public function test_deactivation_only_affects_local_membership(): void
    {
        $this->change($this->coach, false)->assertOk();

        $this->assertFalse(
            $this->membership($this->coach, $this->local)->is_active
        );

        $this->assertTrue(
            $this->membership($this->coach, $this->external)->is_active
        );

        $this->assertTrue($this->coach->fresh()->is_active);
    }

    public function test_reactivation_only_affects_local_membership(): void
    {
        $this->membership($this->coach, $this->local)
            ->forceFill(['is_active' => false])->saveOrFail();

        $this->membership($this->coach, $this->external)
            ->forceFill(['is_active' => false])->saveOrFail();

        $this->change($this->coach, true)->assertOk();

        $this->assertTrue(
            $this->membership($this->coach, $this->local)->is_active
        );

        $this->assertFalse(
            $this->membership($this->coach, $this->external)->is_active
        );
    }

    public function test_external_only_staff_cannot_be_deactivated(): void
    {
        $target = User::factory()->create();

        $this->assign($target, $this->external, 'coach');

        $this->change($target, false)->assertNotFound();

        $this->assertTrue(
            $this->membership($target, $this->external)->is_active
        );
    }

    public function test_default_coach_cannot_deactivate_staff(): void
    {
        $this->select($this->coach, 'coach');

        $this->change($this->admin, false)->assertForbidden();

        $this->assertTrue(
            $this->membership($this->admin, $this->local)->is_active
        );
    }

    public function test_staff_cannot_deactivate_self(): void
    {
        $this->change($this->admin, false)->assertForbidden();

        $this->assertTrue(
            $this->membership($this->admin, $this->local)->is_active
        );
    }

    public function test_local_developer_is_protected(): void
    {
        $target = User::factory()->create();

        $this->assign($target, $this->local, 'developer');

        $this->change($target, false)->assertForbidden();

        $this->assertTrue(
            $this->membership($target, $this->local)->is_active
        );
    }

    public function test_last_local_owner_is_protected(): void
    {
        $developer = User::factory()->create();
        $owner = User::factory()->create();
        $externalOwner = User::factory()->create();

        $this->assign($developer, $this->local, 'developer');
        $this->assign($owner, $this->local, 'owner');
        $this->assign($externalOwner, $this->external, 'owner');

        $this->select($developer, 'developer');

        $this->change($owner, false)->assertForbidden();

        $this->assertTrue(
            $this->membership($owner, $this->local)->is_active
        );
    }

    public function test_deactivation_requires_reason(): void
    {
        $this->change($this->coach, false, null)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');

        $this->assertTrue(
            $this->membership($this->coach, $this->local)->is_active
        );
    }

    public function test_audit_is_scoped_to_local_organization(): void
    {
        $this->change($this->coach, false, 'Left local academy')
            ->assertOk();

        $audit = AuditLog::query()
            ->where('module', 'staff')
            ->where('action', 'deactivated')
            ->latest('id')
            ->firstOrFail();

        $this->assertEquals(
            $this->local->id,
            $audit->organization_id
        );

        $this->assertEquals(
            $this->membership($this->coach, $this->local)->id,
            $audit->subject_id
        );

        $this->assertTrue($audit->old_values['is_active']);
        $this->assertFalse($audit->new_values['is_active']);

        $this->assertSame(
            'Left local academy',
            $audit->new_values['reason']
        );
    }

    public function test_repeated_status_does_not_duplicate_audit(): void
    {
        $this->change($this->coach, false)->assertOk();

        $count = AuditLog::count();

        $this->change($this->coach, false)->assertOk();

        $this->assertSame($count, AuditLog::count());
    }

    public function test_audit_failure_rolls_back_membership_change(): void
    {
        $this->mock(AuditLogService::class)
            ->shouldReceive('record')
            ->once()
            ->andThrow(new RuntimeException('Audit failure'));

        $this->change($this->coach, false)
            ->assertStatus(500);

        $this->assertTrue(
            $this->membership($this->coach, $this->local)->is_active
        );

        $this->assertTrue(
            $this->membership($this->coach, $this->external)->is_active
        );
    }

    public function test_global_account_credentials_are_unchanged(): void
    {
        $before = $this->coach->fresh();

        $this->change($this->coach, false)->assertOk();

        $after = $this->coach->fresh();

        foreach ([
            'password',
            'remember_token',
            'is_active',
            'must_change_password',
            'name',
            'email',
        ] as $field) {
            $this->assertSame(
                $before->getAttribute($field),
                $after->getAttribute($field)
            );
        }
    }

    public function test_inactive_global_account_cannot_be_reactivated_locally(): void
    {
        $this->coach->forceFill([
            'is_active' => false,
        ])->saveOrFail();

        $this->membership($this->coach, $this->local)
            ->forceFill(['is_active' => false])->saveOrFail();

        $this->change($this->coach, true)
            ->assertUnprocessable();

        $this->assertFalse(
            $this->membership($this->coach, $this->local)->is_active
        );

        $this->assertFalse($this->coach->fresh()->is_active);
    }

    public function test_forged_organization_context_is_rejected(): void
    {
        $this->withSession([
            config('organization.session_key') => [
                'user_id' => $this->admin->id,
                'organization_id' => $this->external->id,
            ],
        ]);

        $this->change($this->coach, false)->assertForbidden();

        $this->assertTrue(
            $this->membership($this->coach, $this->external)->is_active
        );
    }
}
