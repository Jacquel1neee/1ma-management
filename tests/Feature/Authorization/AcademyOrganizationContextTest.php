<?php

namespace Tests\Feature\Authorization;

use App\Models\Guardian;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademyOrganizationContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AcademyOrganizationContextTest extends TestCase
{
    use RefreshDatabase;

    private Organization $local;

    private Organization $external;

    private User $admin;

    private Student $localStudent;

    private Student $externalStudent;

    private Guardian $localGuardian;

    private Guardian $externalGuardian;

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
            'slug' => 'external-academy-context',
            'student_code_prefix' => 'EXT',
            'is_active' => true,
        ])->saveOrFail();

        $this->admin = User::factory()->create();

        $membership = new OrganizationMembership;

        $membership->forceFill([
            'organization_id' => $this->local->id,
            'user_id' => $this->admin->id,
            'is_active' => true,
        ])->saveOrFail();

        $assignment = new OrganizationUserRole;

        $assignment->forceFill([
            'membership_id' => $membership->id,
            'role_id' => Role::findByName('admin', 'web')->id,
        ])->saveOrFail();

        $this->localStudent = $this->makeStudent(
            $this->local, 'LOCAL-001'
        );

        $this->externalStudent = $this->makeStudent(
            $this->external, 'EXTERNAL-001'
        );

        $this->localGuardian = $this->makeGuardian(
            $this->local, 'Local Guardian'
        );

        $this->externalGuardian = $this->makeGuardian(
            $this->external, 'External Guardian'
        );

        $this->actingAs($this->admin)->withSession([
            config('organization.session_key') => [
                'user_id' => $this->admin->id,
                'organization_id' => $this->local->id,
            ],
            config('active-role.session_key') => [
                'user_id' => $this->admin->id,
                'role' => 'admin',
            ],
        ]);

        Route::middleware(['web', 'auth'])
            ->get('/_test/academy-context', function (
                Request $request,
                AcademyOrganizationContext $context
            ) {
                return response()->json([
                    'organization_id' => $context->id($request),
                    'students' => $context->students($request)
                        ->pluck('id')->all(),
                    'guardians' => $context->guardians($request)
                        ->pluck('id')->all(),
                ]);
            });

        Route::middleware(['web', 'auth'])
            ->get('/_test/academy-student/{id}', function (
                Request $request,
                AcademyOrganizationContext $context,
                int $id
            ) {
                return response()->json([
                    'id' => $context->student($request, $id)->id,
                ]);
            });

        Route::middleware(['web', 'auth'])
            ->get('/_test/academy-guardian/{id}', function (
                Request $request,
                AcademyOrganizationContext $context,
                int $id
            ) {
                return response()->json([
                    'id' => $context->guardian($request, $id)->id,
                ]);
            });

        Route::middleware(['web', 'auth'])
            ->post('/_test/academy-write', function (
                Request $request,
                AcademyOrganizationContext $context
            ) {
                return response()->json([
                    'organization_id' => $context->assertWriteContext($request),
                ]);
            });
    }

    private function makeStudent(
        Organization $organization,
        string $code
    ): Student {
        $student = new Student;

        $student->forceFill([
            'organization_id' => $organization->id,
            'student_code' => $code,
            'name' => $code,
            'belt_rank' => 'white',
            'status' => 'active',
            'joined_at' => now()->toDateString(),
        ])->saveOrFail();

        return $student;
    }

    private function makeGuardian(
        Organization $organization,
        string $name
    ): Guardian {
        $guardian = new Guardian;

        $guardian->forceFill([
            'organization_id' => $organization->id,
            'name' => $name,
            'phone' => '0123456789',
            'is_active' => true,
        ])->saveOrFail();

        return $guardian;
    }

    public function test_only_local_academy_records_are_returned(): void
    {
        $this->getJson('/_test/academy-context')
            ->assertOk()
            ->assertExactJson([
                'organization_id' => $this->local->id,
                'students' => [$this->localStudent->id],
                'guardians' => [$this->localGuardian->id],
            ]);
    }

    public function test_local_student_can_be_resolved(): void
    {
        $this->getJson(
            '/_test/academy-student/'.$this->localStudent->id
        )->assertOk()
            ->assertJsonPath('id', $this->localStudent->id);
    }

    public function test_external_student_cannot_be_resolved(): void
    {
        $this->getJson(
            '/_test/academy-student/'.$this->externalStudent->id
        )->assertNotFound();
    }

    public function test_local_guardian_can_be_resolved(): void
    {
        $this->getJson(
            '/_test/academy-guardian/'.$this->localGuardian->id
        )->assertOk()
            ->assertJsonPath('id', $this->localGuardian->id);
    }

    public function test_external_guardian_cannot_be_resolved(): void
    {
        $this->getJson(
            '/_test/academy-guardian/'.$this->externalGuardian->id
        )->assertNotFound();
    }

    public function test_missing_write_context_is_denied(): void
    {
        $this->postJson('/_test/academy-write')
            ->assertForbidden();
    }

    public function test_stale_write_context_is_denied(): void
    {
        $this->postJson('/_test/academy-write', [
            'organization_id' => $this->external->id,
        ])->assertForbidden();
    }

    public function test_valid_write_context_is_accepted(): void
    {
        $this->postJson('/_test/academy-write', [
            'organization_id' => $this->local->id,
        ])->assertOk()
            ->assertJsonPath(
                'organization_id', $this->local->id
            );
    }

    public function test_html_form_context_is_accepted(): void
    {
        $this->post('/_test/academy-write', [
            'organization_id' => (string) $this->local->id,
        ])->assertOk();
    }

    public function test_array_write_context_is_denied(): void
    {
        $this->postJson('/_test/academy-write', [
            'organization_id' => [$this->local->id],
        ])->assertForbidden();
    }

    public function test_forged_organization_session_is_denied(): void
    {
        $this->withSession([
            config('organization.session_key') => [
                'user_id' => $this->admin->id,
                'organization_id' => $this->external->id,
            ],
        ])->getJson('/_test/academy-context')
            ->assertForbidden();
    }

    public function test_inactive_membership_is_denied(): void
    {
        OrganizationMembership::query()
            ->where('organization_id', $this->local->id)
            ->where('user_id', $this->admin->id)
            ->update(['is_active' => false]);

        $this->getJson('/_test/academy-context')
            ->assertForbidden();
    }

    public function test_student_cannot_have_null_organization(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('NOT NULL');

        $this->localStudent->forceFill([
            'organization_id' => null,
        ])->saveOrFail();
    }

    public function test_guardian_cannot_have_null_organization(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('NOT NULL');

        $this->localGuardian->forceFill([
            'organization_id' => null,
        ])->saveOrFail();
    }

    public function test_legacy_mode_rejects_multiple_organizations(): void
    {
        config([
            'organization.authorization_enabled' => false,
        ]);

        $this->getJson('/_test/academy-context')
            ->assertForbidden();
    }
}
