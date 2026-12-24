<?php

namespace Tests\Feature\Management;

use App\Models\Organization;
use App\Models\Student;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\InteractsWithActiveRoles;
use Tests\TestCase;

class StudentManagementTest extends TestCase
{
    use InteractsWithActiveRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function loginAsRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        $this->activateRole($user, $role);

        return $user;
    }

    private function payload(array $overrides = []): array
    {
        return array_replace([
            'name' => 'Test Student',
            'chinese_name' => null,
            'date_of_birth' => '2015-01-01',
            'gender' => null,
            'phone' => null,
            'email' => null,
            'belt_rank' => 'white',
            'dan' => null,
            'joined_at' => now()->toDateString(),
        ], $overrides);
    }

    private function student(array $overrides = []): Student
    {
        $student = new Student($this->payload());

        $student->forceFill(array_replace([
            'organization_id' => Organization::query()
                ->where('slug', config('organization.default_slug'))
                ->sole()->id,
            'student_code' => '1MA-'.Str::ulid(),
            'status' => 'active',
        ], $overrides));

        $student->saveOrFail();

        return $student;
    }

    public function test_guest_cannot_access_students(): void
    {
        $this->get(route('admin.students.index'))
            ->assertRedirect(route('login'));
    }

    public function test_owner_can_view_directory(): void
    {
        $this->loginAsRole('owner');

        $this->student();

        $this->get(route('admin.students.index'))
            ->assertOk()
            ->assertSee('Test Student');
    }

    public function test_owner_can_open_create_form(): void
    {
        $this->loginAsRole('owner');

        $this->get(route('admin.students.create'))
            ->assertOk();
    }

    public function test_owner_can_create_student(): void
    {
        $owner = $this->loginAsRole('owner');

        $this->post(
            route('admin.students.store'),
            $this->payload()
        )->assertRedirect(route('admin.students.index'));

        $student = Student::firstOrFail();

        $this->assertSame('Test Student', $student->name);
        $this->assertSame('active', $student->status);
        $this->assertSame($owner->id, $student->created_by);
        $this->assertNotEmpty($student->uuid);
        $this->assertStringStartsWith('1MA-', $student->student_code);

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'students',
            'action' => 'created',
            'subject_id' => $student->id,
        ]);
    }

    public function test_student_codes_are_unique(): void
    {
        $this->loginAsRole('owner');

        $this->post(route('admin.students.store'), $this->payload())
            ->assertRedirect(route('admin.students.index'));

        $this->post(route('admin.students.store'), $this->payload())
            ->assertRedirect(route('admin.students.index'));

        $this->assertDatabaseCount('students', 2);

        $this->assertSame(
            2,
            Student::pluck('student_code')->unique()->count()
        );
    }

    public function test_owner_can_edit_student(): void
    {
        $this->loginAsRole('owner');

        $student = $this->student();

        $this->get(route('admin.students.edit', $student))
            ->assertOk();

        $this->patch(
            route('admin.students.update', $student),
            $this->payload([
                'name' => 'Updated Student',
                'belt_rank' => 'yellow',
            ])
        )->assertRedirect(route('admin.students.index'));

        $this->assertSame('Updated Student', $student->fresh()->name);
        $this->assertSame('yellow', $student->fresh()->belt_rank);

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'students',
            'action' => 'updated',
            'subject_id' => $student->id,
        ]);
    }

    public function test_student_can_be_withdrawn_without_deletion(): void
    {
        $this->loginAsRole('owner');

        $student = $this->student();

        $this->patch(
            route('admin.students.status', $student),
            ['status' => 'withdrawn']
        )->assertRedirect(route('admin.students.index'));

        $this->assertSame('withdrawn', $student->fresh()->status);
        $this->assertNull($student->fresh()->deleted_at);

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'students',
            'action' => 'status_changed',
            'subject_id' => $student->id,
        ]);
    }

    public function test_invalid_belt_is_rejected(): void
    {
        $this->loginAsRole('owner');

        $this->post(
            route('admin.students.store'),
            $this->payload(['belt_rank' => 'invalid'])
        )->assertSessionHasErrors('belt_rank');

        $this->assertDatabaseCount('students', 0);
    }

    public function test_non_black_belt_cannot_have_dan(): void
    {
        $this->loginAsRole('owner');

        $this->post(
            route('admin.students.store'),
            $this->payload(['belt_rank' => 'white', 'dan' => 2])
        )->assertSessionHasErrors('dan');

        $this->assertDatabaseCount('students', 0);
    }

    public function test_black_belt_can_have_dan(): void
    {
        $this->loginAsRole('owner');

        $this->post(
            route('admin.students.store'),
            $this->payload(['belt_rank' => 'black', 'dan' => 2])
        )->assertRedirect(route('admin.students.index'));

        $this->assertSame(2, Student::firstOrFail()->dan);
    }

    public function test_coach_can_view_but_cannot_create_students(): void
    {
        $this->loginAsRole('coach');

        $this->get(route('admin.students.index'))->assertOk();

        $this->get(route('admin.students.create'))->assertForbidden();

        $this->post(
            route('admin.students.store'),
            $this->payload()
        )->assertForbidden();
    }

    public function test_coach_cannot_change_enrollment_status(): void
    {
        $this->loginAsRole('coach');

        $student = $this->student();

        $this->patch(
            route('admin.students.status', $student),
            ['status' => 'withdrawn']
        )->assertForbidden();

        $this->assertSame('active', $student->fresh()->status);
    }

    public function test_parent_cannot_access_admin_students(): void
    {
        $this->loginAsRole('parent');

        $this->get(route('admin.students.index'))
            ->assertForbidden();
    }

    public function test_developer_using_coach_role_cannot_create_student(): void
    {
        $user = User::factory()->create();
        $user->assignRole(['developer', 'coach']);

        $this->activateRole($user, 'coach');

        $this->post(
            route('admin.students.store'),
            $this->payload()
        )->assertForbidden();

        $this->assertDatabaseCount('students', 0);
    }

    public function test_student_search_filters_results(): void
    {
        $this->loginAsRole('owner');

        $this->student(['name' => 'Alpha Student']);
        $this->student(['name' => 'Beta Student']);

        $this->get(route('admin.students.index', [
            'search' => 'Alpha',
        ]))
            ->assertOk()
            ->assertSee('Alpha Student')
            ->assertDontSee('Beta Student');
    }
}
