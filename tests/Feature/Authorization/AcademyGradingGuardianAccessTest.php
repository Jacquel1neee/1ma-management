<?php

namespace Tests\Feature\Authorization;

use App\Models\Organization;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademyGradingGuardianAccess;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class AcademyGradingGuardianAccessTest extends TestCase
{
    use RefreshDatabase;

    private Organization $academy;

    private User $parent;

    private Student $student;

    private int $guardianId;

    private int $membershipId;

    protected function beforeRefreshingDatabase(): void
    {
        if (
            ! $this->app->environment('testing')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || DB::connection()->getDriverName() !== 'sqlite'
            || DB::connection()->getDatabaseName() !== ':memory:'
        ) {
            throw new \RuntimeException(
                'SQLite memory database required.'
            );
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        config([
            'organization.authorization_enabled' => true,
        ]);

        $this->academy = Organization::query()
            ->where('slug', '1ma-sungai-long')
            ->firstOrFail();

        $this->parent = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $this->membershipId = DB::table(
            'organization_memberships'
        )->insertGetId([
            'organization_id' => $this->academy->id,
            'user_id' => $this->parent->id,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('organization_user_roles')->insert([
            'membership_id' => $this->membershipId,
            'role_id' => Role::findByName('parent', 'web')->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->guardianId = DB::table('guardians')
            ->insertGetId([
                'uuid' => (string) Str::uuid(),
                'organization_id' => $this->academy->id,
                'user_id' => $this->parent->id,
                'name' => 'Test Guardian',
                'phone' => '0100000000',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        $this->student = $this->createStudent(
            $this->academy
        );

        DB::table('guardian_student')->insert([
            'organization_id' => $this->academy->id,
            'guardian_id' => $this->guardianId,
            'student_id' => $this->student->id,
            'relationship' => 'parent',
            'is_primary_contact' => true,
            'is_emergency_contact' => false,
            'portal_access_enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createStudent(
        Organization $academy
    ): Student {
        $student = new Student;

        $student->forceFill([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $academy->id,
            'student_code' => 'GT'.Str::upper(Str::random(8)),
            'name' => 'Grading Test Student',
            'date_of_birth' => '2015-01-01',
            'gender' => 'male',
            'belt_rank' => 'white',
            'dan' => null,
            'joined_at' => '2026-01-01',
            'status' => 'active',
            'created_by' => $this->parent->id,
        ])->saveOrFail();

        return $student;
    }

    private function resolveStudent(
        ?int $studentId = null,
        ?int $organizationId = null
    ): Student {
        return DB::transaction(
            fn () => app(
                AcademyGradingGuardianAccess::class
            )->requireLinkedStudent(
                $this->parent,
                $organizationId ?? $this->academy->id,
                $studentId ?? $this->student->id
            )
        );
    }

    private function assertAccessDenied(
        ?int $studentId = null,
        ?int $organizationId = null
    ): void {
        try {
            $this->resolveStudent(
                $studentId,
                $organizationId
            );

            $this->fail(
                'Unauthorized guardian access was allowed.'
            );
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(
                403,
                $exception->getStatusCode()
            );
        }
    }

    public function test_parent_can_resolve_authorized_child(): void
    {
        $student = $this->resolveStudent();

        $this->assertTrue(
            $student->is($this->student)
        );

        $this->assertEquals(
            $this->academy->id,
            $student->organization_id
        );
    }

    public function test_unrelated_student_is_denied(): void
    {
        $other = $this->createStudent($this->academy);

        $this->assertAccessDenied($other->id);
    }

    public function test_disabled_portal_access_is_denied(): void
    {
        DB::table('guardian_student')
            ->where('guardian_id', $this->guardianId)
            ->update([
                'portal_access_enabled' => false,
            ]);

        $this->assertAccessDenied();
    }

    public function test_inactive_guardian_is_denied(): void
    {
        DB::table('guardians')
            ->where('id', $this->guardianId)
            ->update(['is_active' => false]);

        $this->assertAccessDenied();
    }

    public function test_revoked_family_relationship_is_denied(): void
    {
        DB::table('guardian_student')
            ->where('guardian_id', $this->guardianId)
            ->delete();

        $this->assertAccessDenied();
    }

    public function test_inactive_parent_account_is_denied(): void
    {
        DB::table('users')
            ->where('id', $this->parent->id)
            ->update(['is_active' => false]);

        $this->assertAccessDenied();
    }

    public function test_forced_password_change_is_denied(): void
    {
        DB::table('users')
            ->where('id', $this->parent->id)
            ->update(['must_change_password' => true]);

        $this->assertAccessDenied();
    }

    public function test_inactive_membership_is_denied(): void
    {
        DB::table('organization_memberships')
            ->where('id', $this->membershipId)
            ->update(['is_active' => false]);

        $this->assertAccessDenied();
    }

    public function test_removed_parent_role_is_denied(): void
    {
        DB::table('organization_user_roles')
            ->where('membership_id', $this->membershipId)
            ->delete();

        $this->assertAccessDenied();
    }

    public function test_inactive_student_is_denied(): void
    {
        DB::table('students')
            ->where('id', $this->student->id)
            ->update(['status' => 'inactive']);

        $this->assertAccessDenied();
    }

    public function test_deleted_student_is_denied(): void
    {
        DB::table('students')
            ->where('id', $this->student->id)
            ->update(['deleted_at' => now()]);

        $this->assertAccessDenied();
    }

    public function test_inactive_academy_is_denied(): void
    {
        DB::table('organizations')
            ->where('id', $this->academy->id)
            ->update(['is_active' => false]);

        $this->assertAccessDenied();
    }

    public function test_external_student_is_denied(): void
    {
        $external = new Organization;

        $external->forceFill([
            'name' => 'Other Academy',
            'slug' => 'other-'.Str::lower(Str::random(8)),
            'student_code_prefix' => Str::upper(Str::random(8)),
            'timezone' => 'Asia/Kuala_Lumpur',
            'currency' => 'MYR',
            'locale' => 'en',
            'is_active' => true,
        ])->saveOrFail();

        $student = $this->createStudent($external);

        $this->assertAccessDenied($student->id);

        $this->assertAccessDenied(
            $this->student->id,
            $external->id
        );
    }

    public function test_missing_student_is_denied(): void
    {
        $this->assertAccessDenied(99999999);
    }
}
