<?php

namespace Tests\Feature\Authorization;

use App\Models\AcademyCompetition;
use App\Models\AcademyCompetitionRegistration;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademyCompetitionEligibility;
use App\Services\AcademyCompetitionRegistrationService;
use App\Services\AcademyCompetitionService;
use App\Services\OrganizationContext;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class AcademyCompetitionRegistrationTest extends TestCase
{
    private Organization $academy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->beforeRefreshingDatabase();
        if (DB::transactionLevel() !== 0 || DB::connection()->getPdo()->query('PRAGMA database_list')->fetchColumn(2) !== '') {
            throw new \RuntimeException('A fresh in-memory SQLite connection is required.');
        }
        $this->artisan('migrate', ['--database' => 'sqlite', '--no-interaction' => true])->assertExitCode(0);
        Storage::fake('local');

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

        config(['competitions.registration_enabled' => true]);

        config(['competitions.management_enabled' => true]);

        $this->academy->forceFill([
            'timezone' => 'Asia/Kuala_Lumpur',
        ])->saveOrFail();

        $this->atTime('2027-01-01 00:00:00');
    }

    protected function beforeRefreshingDatabase(): void
    {
        if (
            ! $this->app->environment('testing')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || DB::connection()->getDriverName()
                !== 'sqlite'
            || DB::connection()->getDatabaseName()
                !== ':memory:'
        ) {
            throw new \RuntimeException(
                'Grading tests require SQLite memory isolation.'
            );
        }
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

    private function atTime(string $time): void
    {
        $this->travelTo(
            Carbon::parse($time, 'UTC')
        );
    }

    private function gradingRequest(
        string $role = 'owner'
    ): Request {
        $request = app('request');

        $request->setUserResolver(
            fn () => auth()->user()
        );

        $request->setLaravelSession(
            app('session.store')
        );

        $request->attributes->set(
            'organization_id',
            (int) $this->academy->id
        );

        $request->attributes->set(
            'active_role',
            $role
        );

        return $request;
    }

    private function service(): AcademyCompetitionService
    {
        return app(AcademyCompetitionService::class);
    }

    private function eventData(): array
    {
        return [
            'title' => 'GTF Championship',
            'venue' => 'Sungai Long',
            'organizer' => '1MA',
            'competition_date' => '2027-03-21',
            'competition_time' => '09:00',
            'deadline_date' => '2027-03-10',
            'deadline_time' => '23:59',
        ];
    }

    private function divisionData(): array
    {
        return [
            'discipline' => 'sparring',
            'name' => 'Junior Sparring',
            'fee_minor' => 5000,
            'currency' => 'MYR',
        ];
    }

    private function competition(): AcademyCompetition
    {
        $this->loginAs('owner');

        return $this->service()->create(
            $this->gradingRequest(),
            $this->academy->id,
            $this->eventData()
        );
    }

    private function division($competition, array $changes = [])
    {
        return $this->service()->addDivision(
            $this->gradingRequest(),
            $this->academy->id,
            $competition->id,
            array_replace($this->divisionData(), $changes)
        );
    }

    private function published(array $changes = []): array
    {
        $competition = $this->competition();
        $division = $this->division($competition, $changes);

        $competition = $this->service()->publish(
            $this->gradingRequest(),
            $this->academy->id,
            $competition->id
        );

        return [$competition, $division, $this->makeStudent()];
    }

    private function reasons(
        array $fixture,
        ?int $weight = null
    ): array {
        return app(AcademyCompetitionEligibility::class)->reasons(
            $fixture[0],
            $fixture[1],
            $fixture[2],
            $weight
        );
    }

    private function denied(callable $operation, int $status = 403): void
    {
        try {
            $operation();
        } catch (HttpExceptionInterface $e) {
            $this->assertSame($status, $e->getStatusCode());

            return;
        }

        $this->fail('Expected denied operation.');
    }

    private function gradingCoachFixture(): array
    {
        $coach = $this->loginAs('coach');

        $profileId = DB::table(
            'academy_coach_profiles'
        )->insertGetId([
            'organization_id' => $this->academy->id,
            'user_id' => $coach->id,
            'grade' => 'Black Belt',
            'rate_minor' => 5000,
            'currency' => 'MYR',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$coach, $profileId];
    }

    private function participantRequest(
        User $user,
        string $role
    ): Request {
        $request = app('request');

        $request->setUserResolver(
            fn () => $user
        );

        $request->setLaravelSession(
            app('session.store')
        );

        $request->session()->put(
            OrganizationContext::SESSION_KEY,
            [
                'user_id' => $user->id,
                'organization_id' => $this->academy->id,
            ]
        );

        $request->session()->put(
            config('active-role.session_key'),
            [
                'user_id' => $user->id,
                'role' => $role,
            ]
        );

        $request->attributes->set(
            'organization_id',
            (int) $this->academy->id
        );

        $request->attributes->set('active_role', $role);

        return $request;
    }

    private function registrations(): AcademyCompetitionRegistrationService
    {
        return app(AcademyCompetitionRegistrationService::class);
    }

    private function family(array $changes = []): array
    {
        [$event, $division, $student] = $this->published($changes);

        $parent = $this->loginAs('parent');

        $guardian = DB::table('guardians')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->academy->id,
            'user_id' => $parent->id,
            'name' => 'Competition Parent',
            'phone' => '0100000011',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('guardian_student')->insert([
            'organization_id' => $this->academy->id,
            'guardian_id' => $guardian,
            'student_id' => $student->id,
            'relationship' => 'parent',
            'is_primary_contact' => true,
            'is_emergency_contact' => false,
            'portal_access_enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$parent, $student, $event, $division, $guardian];
    }

    private function submitFamily(
        array $family,
        ?int $weight = null
    ): AcademyCompetitionRegistration {
        [$parent, $student, $event, $division] = $family;

        $this->actingAs($parent);

        return $this->registrations()->submit(
            $this->participantRequest($parent, 'parent'),
            $this->academy->id,
            $event->id,
            $division->id,
            $student->id,
            $weight
        );
    }

    private function pending(): array
    {
        $family = $this->family();
        $registration = $this->submitFamily($family);

        return [$family, $registration];
    }

    private function reviewByOwner(
        $registration,
        string $decision = 'approved',
        ?string $reason = null
    ): AcademyCompetitionRegistration {
        $owner = $this->loginAs('owner');

        return $this->registrations()->review(
            $this->participantRequest($owner, 'owner'),
            $this->academy->id,
            $registration->id,
            $decision,
            $reason
        );
    }

    public function test_parent_submits_competition_registration(): void
    {
        [$family, $registration] = $this->pending();

        $this->assertSame('pending', $registration->status);
        $this->assertSame(5000, $registration->fee_minor);
        $this->assertSame('MYR', $registration->currency);
        $this->assertEquals($family[0]->id, $registration->submitted_by);
        $this->assertEquals($family[4], $registration->guardian_id);

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->academy->id,
            'module' => 'competitions',
            'action' => 'registration_submitted',
        ]);
    }

    public function test_duplicate_registration_blocked(): void
    {
        [$family] = $this->pending();

        $this->denied(fn () => $this->submitFamily($family), 409);

        $this->assertDatabaseCount(
            'academy_competition_registrations',
            1
        );
    }

    public function test_unlinked_student_blocked(): void
    {
        $family = $this->family();

        $family[1] = $this->makeStudent();

        $this->denied(fn () => $this->submitFamily($family));
    }

    public function test_other_parent_blocked(): void
    {
        $family = $this->family();

        $family[0] = $this->loginAs('parent');

        $this->denied(fn () => $this->submitFamily($family));
    }

    public function test_revoked_portal_access_blocked(): void
    {
        $family = $this->family();

        DB::table('guardian_student')
            ->where('guardian_id', $family[4])
            ->update(['portal_access_enabled' => false]);

        $this->denied(fn () => $this->submitFamily($family));
    }

    public function test_inactive_guardian_blocked(): void
    {
        $family = $this->family();

        DB::table('guardians')
            ->where('id', $family[4])
            ->update(['is_active' => false]);

        $this->denied(fn () => $this->submitFamily($family));
    }

    public function test_registration_feature_lock(): void
    {
        $family = $this->family();

        config(['competitions.registration_enabled' => false]);

        $this->denied(fn () => $this->submitFamily($family), 404);
    }

    public function test_registration_foreign_organization_blocked(): void
    {
        [$parent, $student, $event, $division] = $this->family();

        $this->denied(fn () => $this->registrations()->submit(
            $this->participantRequest($parent, 'parent'),
            $this->academy->id + 999,
            $event->id,
            $division->id,
            $student->id
        ));
    }

    public function test_expired_registration_rejected(): void
    {
        $family = $this->family();

        $this->atTime('2027-03-15 00:00:00');

        $this->expectException(ValidationException::class);

        $this->submitFamily($family);
    }

    public function test_missing_required_weight_rejected(): void
    {
        $family = $this->family([
            'maximum_weight_g' => 40000,
        ]);

        $this->expectException(ValidationException::class);

        $this->submitFamily($family);
    }

    public function test_weight_snapshot_saved(): void
    {
        $family = $this->family([
            'maximum_weight_g' => 40000,
        ]);

        $registration = $this->submitFamily($family, 35000);

        $this->assertSame(35000, $registration->weight_g);
        $this->assertArrayNotHasKey('weight_g', $registration->toArray());
    }

    public function test_unnecessary_weight_not_stored(): void
    {
        $family = $this->family();

        $registration = $this->submitFamily($family, 35000);

        $this->assertNull($registration->weight_g);
    }

    public function test_team_entry_requires_separate_roster(): void
    {
        $family = $this->family([
            'discipline' => 'team_pattern',
        ]);

        $this->expectException(ValidationException::class);

        $this->submitFamily($family);
    }

    public function test_owner_can_approve_registration(): void
    {
        [, $registration] = $this->pending();

        $approved = $this->reviewByOwner($registration);

        $this->assertSame('approved', $approved->status);
        $this->assertNotNull($approved->reviewed_by);
        $this->assertNotNull($approved->reviewed_at);

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'competitions',
            'action' => 'registration_approved',
            'organization_id' => $this->academy->id,
        ]);
    }

    public function test_owner_can_reject_with_reason(): void
    {
        [, $registration] = $this->pending();

        $rejected = $this->reviewByOwner(
            $registration,
            'rejected',
            'Incorrect category'
        );

        $this->assertSame('rejected', $rejected->status);
        $this->assertSame(
            'Incorrect category',
            $rejected->review_reason
        );
    }

    public function test_rejection_requires_reason(): void
    {
        [, $registration] = $this->pending();

        $this->expectException(ValidationException::class);

        $this->reviewByOwner($registration, 'rejected');
    }

    public function test_duplicate_review_blocked(): void
    {
        [, $registration] = $this->pending();

        $this->reviewByOwner($registration);

        $this->denied(
            fn () => $this->reviewByOwner($registration),
            409
        );
    }

    public function test_unassigned_coach_denied(): void
    {
        [, $registration] = $this->pending();

        [$coach] = $this->gradingCoachFixture();

        $this->denied(fn () => $this->registrations()->review(
            $this->participantRequest($coach, 'coach'),
            $this->academy->id,
            $registration->id,
            'approved'
        ));
    }

    public function test_owner_assigns_and_coach_approves(): void
    {
        [, $registration] = $this->pending();

        [$coach, $profileId] = $this->gradingCoachFixture();

        $owner = $this->loginAs('owner');

        $assigned = $this->registrations()->assign(
            $this->participantRequest($owner, 'owner'),
            $this->academy->id,
            $registration->id,
            $profileId
        );

        $this->assertEquals(
            $profileId,
            $assigned->assigned_coach_profile_id
        );

        $this->actingAs($coach);

        $approved = $this->registrations()->review(
            $this->participantRequest($coach, 'coach'),
            $this->academy->id,
            $registration->id,
            'approved'
        );

        $this->assertSame('approved', $approved->status);
        $this->assertEquals($coach->id, $approved->reviewed_by);
    }

    public function test_coach_cannot_assign_self(): void
    {
        [, $registration] = $this->pending();

        [$coach, $profileId] = $this->gradingCoachFixture();

        $this->denied(fn () => $this->registrations()->assign(
            $this->participantRequest($coach, 'coach'),
            $this->academy->id,
            $registration->id,
            $profileId
        ));
    }

    public function test_parent_cannot_approve(): void
    {
        [$family, $registration] = $this->pending();

        $this->denied(fn () => $this->registrations()->review(
            $this->participantRequest($family[0], 'parent'),
            $this->academy->id,
            $registration->id,
            'approved'
        ));
    }

    public function test_admin_cannot_approve(): void
    {
        [, $registration] = $this->pending();

        $admin = $this->loginAs('admin');

        $this->denied(fn () => $this->registrations()->review(
            $this->participantRequest($admin, 'admin'),
            $this->academy->id,
            $registration->id,
            'approved'
        ));
    }

    public function test_rank_change_blocks_approval(): void
    {
        [$family, $registration] = $this->pending();

        $family[1]->forceFill([
            'belt_rank' => 'yellow',
        ])->saveOrFail();

        $this->expectException(ValidationException::class);

        $this->reviewByOwner($registration);
    }

    public function test_approval_after_competition_start_blocked(): void
    {
        [, $registration] = $this->pending();

        $this->atTime('2027-03-22 00:00:00');

        $this->denied(
            fn () => $this->reviewByOwner($registration),
            409
        );
    }

    public function test_registration_audit_failure_rolls_back(): void
    {
        $family = $this->family();

        config(['audit.modules.competitions.actions' => []]);

        try {
            $this->submitFamily($family);

            $this->fail('Audit failure expected.');
        } catch (\InvalidArgumentException $e) {
            $this->assertDatabaseCount(
                'academy_competition_registrations',
                0
            );
        }
    }
}
