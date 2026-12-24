<?php

namespace Tests\Feature\Management;

use App\Models\Student;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\InteractsWithActiveRoles;
use Tests\TestCase;

class StudentCodeTest extends TestCase
{
    use InteractsWithActiveRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $owner = User::factory()->create();
        $owner->assignRole('owner');

        $this->activateRole($owner, 'owner');
    }

    private function payload(
        string $date,
        string $name = 'Test Student'
    ): array {
        return [
            'name' => $name,
            'belt_rank' => 'white',
            'joined_at' => $date,
        ];
    }

    private function createStudent(string $date): Student
    {
        $this->post(
            route('admin.students.store'),
            $this->payload($date)
        )->assertRedirect(route('admin.students.index'));

        return Student::latest('id')->firstOrFail();
    }

    public function test_first_student_receives_0001(): void
    {
        $student = $this->createStudent('2025-12-01');

        $this->assertSame(
            '1MA-2025120001',
            $student->student_code
        );
    }

    public function test_same_month_increments_sequence(): void
    {
        $first = $this->createStudent('2025-12-01');
        $second = $this->createStudent('2025-12-20');

        $this->assertSame('1MA-2025120001', $first->student_code);
        $this->assertSame('1MA-2025120002', $second->student_code);
    }

    public function test_new_month_resets_sequence(): void
    {
        $this->createStudent('2025-11-01');

        $student = $this->createStudent('2025-12-01');

        $this->assertSame(
            '1MA-2025120001',
            $student->student_code
        );
    }

    public function test_new_year_resets_sequence(): void
    {
        $this->createStudent('2024-12-01');

        $student = $this->createStudent('2025-01-01');

        $this->assertSame(
            '1MA-2025010001',
            $student->student_code
        );
    }

    public function test_backdated_student_uses_joining_month(): void
    {
        $student = $this->createStudent('2023-06-15');

        $this->assertSame(
            '1MA-2023060001',
            $student->student_code
        );
    }

    public function test_withdrawn_student_number_is_not_reused(): void
    {
        $first = $this->createStudent('2025-12-01');

        $this->patch(
            route('admin.students.status', $first),
            ['status' => 'withdrawn']
        )->assertRedirect(route('admin.students.index'));

        $second = $this->createStudent('2025-12-02');

        $this->assertSame(
            '1MA-2025120002',
            $second->student_code
        );
    }

    public function test_deleted_student_number_is_not_reused(): void
    {
        $first = $this->createStudent('2025-12-01');

        $first->delete();

        $second = $this->createStudent('2025-12-02');

        $this->assertSame(
            '1MA-2025120002',
            $second->student_code
        );
    }

    public function test_editing_joining_date_preserves_student_id(): void
    {
        $student = $this->createStudent('2025-12-01');

        $this->patch(
            route('admin.students.update', $student),
            $this->payload('2025-11-01')
        )->assertRedirect(route('admin.students.index'));

        $this->assertSame(
            '1MA-2025120001',
            $student->fresh()->student_code
        );
    }

    public function test_client_cannot_override_student_id(): void
    {
        $payload = $this->payload('2025-12-01');
        $payload['student_code'] = 'FAKE-ID';

        $this->post(
            route('admin.students.store'),
            $payload
        )->assertRedirect(route('admin.students.index'));

        $this->assertSame(
            '1MA-2025120001',
            Student::firstOrFail()->student_code
        );
    }
}
