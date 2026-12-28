<?php

namespace Tests\Feature\Authorization;

use App\Models\AcademyClassSession;
use App\Models\AcademyCoachProfile;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\Student;
use App\Models\User;
use App\Services\OrganizationContext;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AcademyStudentAttendanceHttpTest extends TestCase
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

    private function makeCoach(
        ?Organization $academy = null
    ): User {
        $coach = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $this->assign(
            $coach,
            $academy ?? $this->academy,
            'coach'
        );

        return $coach;
    }

    private function asCoach(User $coach): void
    {
        $this->flushSession();

        $this->actingAs($coach)->withSession([
            OrganizationContext::SESSION_KEY => [
                'user_id' => $coach->id,
                'organization_id' => $this->academy->id,
            ],
            config('active-role.session_key') => [
                'user_id' => $coach->id,
                'role' => 'coach',
            ],
        ]);
    }

    private function coachData(
        User $coach,
        string $rate = '50.00'
    ): array {
        return [
            'organization_id' => $this->academy->id,
            'user_id' => $coach->id,
            'grade' => 'Black Belt',
            'rate' => $rate,
            'is_active' => 1,
        ];
    }

    private function createProfile(
        User $coach,
        string $rate = '50.00'
    ): AcademyCoachProfile {
        $this->post(
            route('academy.coaching.coaches.save'),
            $this->coachData($coach, $rate)
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        return AcademyCoachProfile::query()
            ->where('organization_id', $this->academy->id)
            ->where('user_id', $coach->id)
            ->firstOrFail();
    }

    private function scheduleData(
        AcademyCoachProfile $profile,
        string $title = 'Taekwondo Class'
    ): array {
        return [
            'organization_id' => $this->academy->id,
            'coach_profile_id' => $profile->id,
            'title' => $title,
            'starts_at' => '2027-01-10T10:00',
            'ends_at' => '2027-01-10T11:00',
        ];
    }

    private function createSession(
        AcademyCoachProfile $profile,
        string $title = 'Taekwondo Class'
    ): AcademyClassSession {
        $this->post(
            route('academy.coaching.sessions.create'),
            $this->scheduleData($profile, $title)
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        return AcademyClassSession::query()
            ->where('organization_id', $this->academy->id)
            ->where('coach_profile_id', $profile->id)
            ->latest('id')
            ->firstOrFail();
    }

    private function makeStudent(
        ?Organization $academy = null
    ): Student {
        $student = new Student;

        $student->forceFill([
            'organization_id' => ($academy ?? $this->academy)->id,
            'student_code' => 'ATT-'.Str::upper(Str::random(12)),
            'name' => 'Attendance Student',
            'belt_rank' => 'white',
            'status' => 'active',
            'joined_at' => '2026-12-01',
        ])->saveOrFail();

        return $student;
    }

    private function setupAttendance(): array
    {
        $owner = $this->loginAs();

        $coach = $this->makeCoach();

        $profile = $this->createProfile($coach);

        $session = $this->createSession($profile);

        return [$owner, $coach, $session];
    }

    private function atTime(string $time): void
    {
        $this->travelTo(
            Carbon::parse($time, 'UTC')
        );
    }

    private function mark(
        AcademyClassSession $session,
        array $studentIds,
        string $status = 'present',
        ?string $reason = null
    ) {
        return $this->postJson(
            route('academy.attendance.save', $session->id),
            [
                'organization_id' => $this->academy->id,
                'student_ids' => $studentIds,
                'status' => $status,
                'reason' => $reason,
            ]
        );
    }

    public function test_coach_can_mark_multiple_local_students(): void
    {
        [, $coach, $session] = $this->setupAttendance();

        $first = $this->makeStudent();
        $second = $this->makeStudent();

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->mark(
            $session,
            [$first->id, $second->id]
        )->assertRedirect();

        $this->assertDatabaseCount(
            'academy_student_attendance',
            2
        );

        $this->assertDatabaseHas(
            'academy_student_attendance',
            [
                'student_id' => $first->id,
                'status' => 'present',
                'recorded_by' => $coach->id,
                'organization_id' => $this->academy->id,
            ]
        );
    }

    public function test_roster_does_not_expose_external_students(): void
    {
        [, $coach, $session] = $this->setupAttendance();

        $local = $this->makeStudent();

        $external = $this->makeStudent(
            $this->externalAcademy()
        );

        $this->asCoach($coach);

        $this->get(
            route('academy.attendance.roster', $session->id)
        )->assertOk()
            ->assertSee($local->student_code)
            ->assertDontSee($external->student_code);
    }

    public function test_cross_tenant_student_batch_is_atomic(): void
    {
        [, $coach, $session] = $this->setupAttendance();

        $local = $this->makeStudent();

        $external = $this->makeStudent(
            $this->externalAcademy()
        );

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->mark(
            $session,
            [$local->id, $external->id]
        )->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_student_attendance',
            0
        );
    }

    public function test_unassigned_coach_cannot_mark_attendance(): void
    {
        [, , $session] = $this->setupAttendance();

        $student = $this->makeStudent();

        $this->asCoach($this->makeCoach());
        $this->atTime('2027-01-10 02:30:00');

        $this->mark(
            $session,
            [$student->id]
        )->assertForbidden();
    }

    public function test_future_class_cannot_be_marked(): void
    {
        [, $coach, $session] = $this->setupAttendance();

        $student = $this->makeStudent();

        $this->asCoach($coach);
        $this->atTime('2027-01-10 01:30:00');

        $this->mark(
            $session,
            [$student->id]
        )->assertStatus(409);
    }

    public function test_duplicate_attendance_is_idempotent(): void
    {
        [, $coach, $session] = $this->setupAttendance();

        $student = $this->makeStudent();

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->mark($session, [$student->id])
            ->assertRedirect();

        $this->mark($session, [$student->id])
            ->assertRedirect();

        $this->assertDatabaseCount(
            'academy_student_attendance',
            1
        );

        $this->assertSame(
            1,
            DB::table('audit_logs')
                ->where('module', 'student_attendance')
                ->where('action', 'recorded')
                ->count()
        );
    }

    public function test_attendance_correction_requires_reason(): void
    {
        [, $coach, $session] = $this->setupAttendance();

        $student = $this->makeStudent();

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->mark($session, [$student->id])
            ->assertRedirect();

        $this->mark(
            $session,
            [$student->id],
            'absent'
        )->assertUnprocessable();

        $this->mark(
            $session,
            [$student->id],
            'absent',
            'Selected wrong student'
        )->assertRedirect();

        $this->assertDatabaseHas(
            'academy_student_attendance',
            [
                'student_id' => $student->id,
                'status' => 'absent',
            ]
        );

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'student_attendance',
            'action' => 'corrected',
            'actor_id' => $coach->id,
        ]);
    }

    public function test_late_missing_attendance_requires_reason(): void
    {
        [, $coach, $session] = $this->setupAttendance();

        $student = $this->makeStudent();

        $this->asCoach($coach);
        $this->atTime('2027-01-12 02:30:00');

        $this->mark($session, [$student->id])
            ->assertUnprocessable();

        $this->mark(
            $session,
            [$student->id],
            'present',
            'Forgot attendance'
        )->assertRedirect();
    }

    public function test_owner_can_override_expired_window(): void
    {
        [, $coach, $session] = $this->setupAttendance();

        $student = $this->makeStudent();

        $this->asCoach($coach);
        $this->atTime('2027-01-20 02:30:00');

        $this->mark(
            $session,
            [$student->id],
            'present',
            'Late correction'
        )->assertForbidden();

        $this->loginAs();

        $this->mark(
            $session,
            [$student->id],
            'present'
        )->assertUnprocessable();

        $this->mark(
            $session,
            [$student->id],
            'present',
            'Owner verified attendance'
        )->assertRedirect();
    }

    public function test_owner_can_configure_attendance_window(): void
    {
        [, $coach, $session] = $this->setupAttendance();

        $student = $this->makeStudent();

        $this->post(
            route('academy.attendance.policy'),
            [
                'organization_id' => $this->academy->id,
                'correction_days' => 2,
            ]
        )->assertRedirect();

        $this->assertDatabaseHas(
            'academy_attendance_policies',
            [
                'organization_id' => $this->academy->id,
                'correction_days' => 2,
            ]
        );

        $this->asCoach($coach);
        $this->atTime('2027-01-13 02:30:00');

        $this->mark(
            $session,
            [$student->id],
            'present',
            'Late correction'
        )->assertForbidden();
    }

    public function test_admin_cannot_change_correction_policy(): void
    {
        $this->loginAs('admin');

        $this->postJson(
            route('academy.attendance.policy'),
            [
                'organization_id' => $this->academy->id,
                'correction_days' => 90,
            ]
        )->assertForbidden();
    }

    public function test_admin_can_record_attendance(): void
    {
        [, , $session] = $this->setupAttendance();

        $student = $this->makeStudent();

        $this->loginAs('admin');
        $this->atTime('2027-01-10 02:30:00');

        $this->mark(
            $session,
            [$student->id]
        )->assertRedirect();
    }

    public function test_void_preserves_attendance_history(): void
    {
        [, $coach, $session] = $this->setupAttendance();

        $student = $this->makeStudent();

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->mark($session, [$student->id])
            ->assertRedirect();

        $this->mark(
            $session,
            [$student->id],
            'void',
            'Student was not in this class.'
        )->assertRedirect();

        $this->assertDatabaseCount(
            'academy_student_attendance',
            1
        );

        $this->assertDatabaseHas(
            'academy_student_attendance',
            [
                'student_id' => $student->id,
                'status' => 'void',
            ]
        );
    }

    public function test_withdrawn_student_cannot_receive_new_attendance(): void
    {
        [, $coach, $session] = $this->setupAttendance();

        $student = $this->makeStudent();

        $student->forceFill([
            'status' => 'withdrawn',
        ])->saveOrFail();

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->mark(
            $session,
            [$student->id]
        )->assertUnprocessable();
    }

    public function test_class_with_student_attendance_cannot_be_cancelled(): void
    {
        [, $coach, $session] = $this->setupAttendance();

        $student = $this->makeStudent();

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->mark($session, [$student->id])
            ->assertRedirect();

        $this->loginAs('admin');

        $this->postJson(
            route(
                'academy.coaching.sessions.cancel',
                $session->id
            ),
            [
                'organization_id' => $this->academy->id,
                'reason' => 'Public Holiday',
            ]
        )->assertStatus(409);

        $this->assertSame(
            'scheduled',
            $session->fresh()->status
        );
    }

    public function test_student_attendance_remains_feature_locked(): void
    {
        $this->loginAs();

        config([
            'organization.authorization_enabled' => false,
        ]);

        $this->get(
            route('academy.attendance.index')
        )->assertNotFound();
    }
}
