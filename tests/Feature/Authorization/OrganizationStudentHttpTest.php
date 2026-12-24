<?php

namespace Tests\Feature\Authorization;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\Student;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrganizationStudentHttpTest extends TestCase
{
    use RefreshDatabase;

    private Organization $local;

    private Organization $external;

    private User $admin;

    private Student $localStudent;

    private Student $externalStudent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        config([
            'organization.authorization_enabled' => true,
            'organization.switching_enabled' => false,
            'organization.staff_routes_enabled' => false,
        ]);

        $this->local = Organization::query()
            ->where('slug', config('organization.default_slug'))
            ->firstOrFail();

        $this->external = new Organization;

        $this->external->forceFill([
            'name' => 'BSK Test Academy',
            'slug' => 'bsk-http-test',
            'student_code_prefix' => 'BSK',
            'is_active' => true,
        ])->saveOrFail();

        $this->admin = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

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
            $this->local,
            'LOCAL-TEST-001',
            'Local Test Student'
        );

        $this->externalStudent = $this->makeStudent(
            $this->external,
            'BSK-TEST-001',
            'External Test Student'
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
    }

    private function makeStudent(
        Organization $organization,
        string $code,
        string $name
    ): Student {
        $student = new Student;

        $student->forceFill([
            'organization_id' => $organization->id,
            'student_code' => $code,
            'name' => $name,
            'belt_rank' => 'white',
            'status' => 'active',
            'joined_at' => '2026-12-01',
        ])->saveOrFail();

        return $student;
    }

    private function payload(array $overrides = []): array
    {
        return array_replace([
            'organization_id' => $this->local->id,
            'name' => 'New Local Student',
            'belt_rank' => 'white',
            'joined_at' => '2026-12-01',
        ], $overrides);
    }

    public function test_directory_only_displays_local_students(): void
    {
        $this->get(route('admin.students.index'))
            ->assertOk()
            ->assertSee('Local Test Student')
            ->assertDontSee('External Test Student');
    }

    public function test_search_cannot_disclose_external_students(): void
    {
        $this->get(route('admin.students.index', [
            'search' => 'External Test Student',
        ]))
            ->assertOk()
            ->assertDontSee('BSK-TEST-001');
    }

    public function test_local_student_edit_is_allowed(): void
    {
        $this->get(route(
            'admin.students.edit',
            $this->localStudent
        ))->assertOk();
    }

    public function test_external_student_edit_is_denied(): void
    {
        $this->get(route(
            'admin.students.edit',
            $this->externalStudent
        ))->assertNotFound();
    }

    public function test_student_creation_uses_local_organization(): void
    {
        $this->post(
            route('admin.students.store'),
            $this->payload([
                'student_code' => 'FORGED-CODE',
                'status' => 'withdrawn',
            ])
        )->assertRedirect(route('admin.students.index'));

        $this->assertDatabaseHas('students', [
            'organization_id' => $this->local->id,
            'student_code' => '1MA-2026120001',
            'name' => 'New Local Student',
            'status' => 'active',
            'created_by' => $this->admin->id,
        ]);

        $this->assertDatabaseHas('organization_student_sequences', [
            'organization_id' => $this->local->id,
            'period' => '202612',
            'last_number' => 1,
        ]);

        $this->assertDatabaseMissing('students', [
            'student_code' => 'FORGED-CODE',
        ]);
    }

    public function test_missing_creation_context_is_denied(): void
    {
        $payload = $this->payload();

        unset($payload['organization_id']);

        $this->post(
            route('admin.students.store'),
            $payload
        )->assertForbidden();

        $this->assertDatabaseCount('students', 2);
        $this->assertDatabaseCount('organization_student_sequences', 0);
    }

    public function test_external_creation_context_is_denied(): void
    {
        $this->post(
            route('admin.students.store'),
            $this->payload([
                'organization_id' => $this->external->id,
            ])
        )->assertForbidden();

        $this->assertDatabaseCount('students', 2);
        $this->assertDatabaseCount('organization_student_sequences', 0);
    }

    public function test_local_student_can_be_updated(): void
    {
        $this->patch(
            route('admin.students.update', $this->localStudent),
            $this->payload([
                'name' => 'Updated Local Student',
            ])
        )->assertRedirect(route('admin.students.index'));

        $this->assertDatabaseHas('students', [
            'id' => $this->localStudent->id,
            'organization_id' => $this->local->id,
            'name' => 'Updated Local Student',
            'student_code' => 'LOCAL-TEST-001',
        ]);
    }

    public function test_external_student_cannot_be_updated(): void
    {
        $this->patch(
            route('admin.students.update', $this->externalStudent),
            $this->payload()
        )->assertNotFound();

        $this->assertSame(
            'External Test Student',
            $this->externalStudent->fresh()->name
        );
    }

    public function test_stale_update_context_is_denied(): void
    {
        $this->patch(
            route('admin.students.update', $this->localStudent),
            $this->payload([
                'organization_id' => $this->external->id,
            ])
        )->assertForbidden();

        $this->assertSame(
            'Local Test Student',
            $this->localStudent->fresh()->name
        );
    }

    public function test_local_student_status_can_be_changed(): void
    {
        $this->patch(
            route('admin.students.status', $this->localStudent),
            [
                'organization_id' => $this->local->id,
                'status' => 'withdrawn',
            ]
        )->assertRedirect(route('admin.students.index'));

        $this->assertSame(
            'withdrawn',
            $this->localStudent->fresh()->status
        );
    }

    public function test_external_student_status_cannot_be_changed(): void
    {
        $this->patch(
            route('admin.students.status', $this->externalStudent),
            [
                'organization_id' => $this->local->id,
                'status' => 'withdrawn',
            ]
        )->assertNotFound();

        $this->assertSame(
            'active',
            $this->externalStudent->fresh()->status
        );
    }

    public function test_forged_organization_session_is_denied(): void
    {
        $this->withSession([
            config('organization.session_key') => [
                'user_id' => $this->admin->id,
                'organization_id' => $this->external->id,
            ],
        ]);

        $this->get(
            route('admin.students.index')
        )->assertForbidden();
    }
}
