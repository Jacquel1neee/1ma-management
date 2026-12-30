<?php

namespace Tests\Feature\Authorization;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\Student;
use App\Models\User;
use App\Services\OrganizationContext;
use App\Services\OrganizationStudentCodeService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AcademyStudentPrefixTest extends TestCase
{
    use RefreshDatabase;

    private Organization $academy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        config([
            'organization.authorization_enabled' => true,
            'organization.switching_enabled' => false,
            'organization.staff_routes_enabled' => false,
            'platform.monitoring_enabled' => false,
        ]);

        $this->academy = Organization::query()
            ->where('slug', '1ma-sungai-long')
            ->firstOrFail();

        $this->withoutVite();
    }

    private function assign(
        User $user,
        Organization $academy,
        string $role
    ): void {
        $membership = OrganizationMembership::query()
            ->where('organization_id', $academy->id)
            ->where('user_id', $user->id)
            ->first();

        if (! $membership) {
            $membership = new OrganizationMembership;

            $membership->forceFill([
                'organization_id' => $academy->id,
                'user_id' => $user->id,
                'is_active' => true,
            ])->saveOrFail();
        }

        $assignment = new OrganizationUserRole;

        $assignment->forceFill([
            'membership_id' => $membership->id,
            'role_id' => Role::findByName($role, 'web')->id,
        ])->saveOrFail();
    }

    private function loginAs(
        string $role = 'owner'
    ): User {
        $user = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $this->assign($user, $this->academy, $role);

        $this->actingAs($user)->withSession([
            OrganizationContext::SESSION_KEY => [
                'user_id' => $user->id,
                'organization_id' => $this->academy->id,
            ],
            config('active-role.session_key') => [
                'user_id' => $user->id,
                'role' => $role,
            ],
        ]);

        return $user;
    }

    private function externalAcademy(): Organization
    {
        $academy = new Organization;

        $academy->forceFill([
            'name' => 'External Academy',
            'slug' => 'external-'.Str::lower(Str::random(8)),
            'student_code_prefix' => Str::upper(Str::random(8)),
            'timezone' => 'Asia/Kuala_Lumpur',
            'currency' => 'MYR',
            'locale' => 'en',
            'is_active' => true,
        ])->saveOrFail();

        return $academy;
    }

    private function prefixLogin(string $role = 'owner'): User
    {
        $user = $this->loginAs($role);

        $user->forceFill([
            'password' => Hash::make('PrefixTest!234'),
        ])->saveOrFail();

        return $user;
    }

    private function submitPrefix(
        string $prefix,
        string $current = '1MA',
        string $password = 'PrefixTest!234'
    ) {
        return $this->postJson('/academy/settings/student-prefix', [
            'organization_id' => $this->academy->id,
            'current_prefix' => $current,
            'prefix' => $prefix,
            'password' => $password,
        ]);
    }

    public function test_owner_can_view_prefix_settings(): void
    {
        $this->prefixLogin();

        $this->get('/academy/settings')
            ->assertOk()
            ->assertSee('Student ID Settings')
            ->assertSee('href="#student-id"', false)
            ->assertSee('name="current_prefix"', false);
    }

    public function test_existing_prefix_is_registered(): void
    {
        $this->assertDatabaseHas('student_prefix_registry', [
            'organization_id' => $this->academy->id,
            'prefix' => '1MA',
        ]);
    }

    public function test_owner_can_change_prefix(): void
    {
        $this->prefixLogin();

        $this->submitPrefix('1MASL')->assertRedirect();

        $this->assertSame(
            '1MASL',
            $this->academy->fresh()->student_code_prefix
        );
    }

    public function test_old_prefix_remains_reserved(): void
    {
        $this->prefixLogin();

        $this->submitPrefix('1MASL')->assertRedirect();

        foreach (['1MA', '1MASL'] as $prefix) {
            $this->assertDatabaseHas('student_prefix_registry', [
                'organization_id' => $this->academy->id,
                'prefix' => $prefix,
            ]);
        }
    }

    public function test_same_academy_can_reuse_old_prefix(): void
    {
        $this->prefixLogin();

        $this->submitPrefix('1MASL')->assertRedirect();
        $this->submitPrefix('1MA', '1MASL')->assertRedirect();

        $this->assertSame(
            '1MA',
            $this->academy->fresh()->student_code_prefix
        );

        $this->assertDatabaseCount('student_prefix_changes', 2);
    }

    public function test_other_academy_prefix_is_rejected(): void
    {
        $this->prefixLogin();

        $other = $this->externalAcademy();

        $this->submitPrefix($other->student_code_prefix)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('prefix');

        $this->assertSame(
            '1MA',
            $this->academy->fresh()->student_code_prefix
        );
    }

    public function test_other_academy_historical_prefix_is_rejected(): void
    {
        $this->prefixLogin();

        $other = $this->externalAcademy();

        $old = $other->student_code_prefix;

        $other->forceFill([
            'student_code_prefix' => 'OTHERNEW',
        ])->saveOrFail();

        $this->submitPrefix($old)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('prefix');
    }

    public function test_incorrect_password_is_rejected(): void
    {
        $this->prefixLogin();

        $this->submitPrefix('NEWCODE', '1MA', 'wrong')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');

        $this->assertDatabaseCount('student_prefix_changes', 0);

        $this->assertSame(
            '1MA',
            $this->academy->fresh()->student_code_prefix
        );
    }

    public function test_admin_is_denied(): void
    {
        $this->prefixLogin('admin');

        $this->submitPrefix('NEWCODE')->assertForbidden();
    }

    public function test_coach_is_denied(): void
    {
        $this->prefixLogin('coach');

        $this->submitPrefix('NEWCODE')->assertForbidden();
    }

    public function test_guest_is_denied(): void
    {
        $this->postJson('/academy/settings/student-prefix', [])
            ->assertUnauthorized();
    }

    public function test_lowercase_is_rejected_by_server(): void
    {
        $this->prefixLogin();

        $this->submitPrefix('abc')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('prefix');
    }

    public function test_special_characters_are_rejected(): void
    {
        $this->prefixLogin();

        $this->submitPrefix('ABC_%')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('prefix');
    }

    public function test_overlong_prefix_is_rejected(): void
    {
        $this->prefixLogin();

        $this->submitPrefix(str_repeat('A', 16))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('prefix');
    }

    public function test_same_prefix_is_rejected(): void
    {
        $this->prefixLogin();

        $this->submitPrefix('1MA')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('prefix');
    }

    public function test_stale_prefix_is_rejected(): void
    {
        $this->prefixLogin();

        $this->submitPrefix('NEWCODE', 'STALE')
            ->assertStatus(409);

        $this->assertDatabaseCount('student_prefix_changes', 0);
    }

    public function test_cross_academy_request_is_rejected(): void
    {
        $owner = $this->prefixLogin();

        $other = $this->externalAcademy();

        $this->assign($owner, $other, 'owner');

        $this->postJson('/academy/settings/student-prefix', [
            'organization_id' => $other->id,
            'current_prefix' => $other->student_code_prefix,
            'prefix' => 'CROSS',
            'password' => 'PrefixTest!234',
        ])->assertStatus(409);

        $this->assertDatabaseCount('student_prefix_changes', 0);
    }

    public function test_prefix_change_is_audited(): void
    {
        $owner = $this->prefixLogin();

        $this->submitPrefix('1MASL')->assertRedirect();

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->academy->id,
            'actor_id' => $owner->id,
            'module' => 'student_prefix',
            'action' => 'changed',
        ]);

        $this->assertDatabaseHas('student_prefix_changes', [
            'organization_id' => $this->academy->id,
            'old_prefix' => '1MA',
            'new_prefix' => '1MASL',
        ]);
    }

    public function test_existing_student_id_is_preserved(): void
    {
        $this->prefixLogin();

        $student = new Student;

        $student->forceFill([
            'organization_id' => $this->academy->id,
            'student_code' => '1MA-2026120035',
            'name' => 'Prefix Test Student',
            'belt_rank' => 'white',
            'status' => 'active',
            'joined_at' => '2026-12-01',
        ])->saveOrFail();

        $this->submitPrefix('1MASL')->assertRedirect();

        $this->assertSame(
            '1MA-2026120035',
            $student->fresh()->student_code
        );
    }

    public function test_monthly_sequence_continues(): void
    {
        $this->prefixLogin();

        $service = app(
            OrganizationStudentCodeService::class
        );

        $first = DB::transaction(
            fn () => $service->next(
                $this->academy->id,
                '2026-12-10'
            )
        );

        $this->assertSame('1MA-2026120001', $first);

        $this->submitPrefix('1MASL')->assertRedirect();

        $second = DB::transaction(
            fn () => $service->next(
                $this->academy->id,
                '2026-12-10'
            )
        );

        $this->assertSame('1MASL-2026120002', $second);
    }

    public function test_disabled_settings_feature_blocks_change(): void
    {
        $this->prefixLogin();

        config([
            'organization.authorization_enabled' => false,
        ]);

        $this->submitPrefix('NEWCODE')->assertNotFound();
    }

    public function test_direct_database_reassignment_of_old_prefix_is_blocked(): void
    {
        $this->prefixLogin();

        $this->submitPrefix('1MASL')->assertRedirect();

        $other = $this->externalAcademy();

        $this->expectException(
            QueryException::class
        );

        $other->forceFill([
            'student_code_prefix' => '1MA',
        ])->saveOrFail();
    }
}
