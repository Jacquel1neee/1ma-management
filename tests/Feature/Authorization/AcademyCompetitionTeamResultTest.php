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
use App\Services\AcademyCompetitionTeamPortal;
use App\Services\AcademyCompetitionTeamService;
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

class AcademyCompetitionTeamResultTest extends TestCase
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

        config(['competitions.results_enabled' => true]);

        config(['competitions.teams_enabled' => true]);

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

    private function teams(): AcademyCompetitionTeamService
    {
        return app(AcademyCompetitionTeamService::class);
    }

    private function teamFixture(
        string $discipline = 'team_sparring'
    ): array {
        $family = $this->family([
            'discipline' => $discipline,
            'name' => 'Junior Team',
            'fee_minor' => 0,
        ]);

        $owner = $this->loginAs('owner');

        $request = $this->participantRequest($owner, 'owner');

        $team = $this->teams()->create(
            $request,
            $this->academy->id,
            $family[2]->id,
            $family[3]->id,
            'Team Alpha',
            2,
            3
        );

        return [$family, $team, $owner, $request];
    }

    private function inviteFixture(array $fixture)
    {
        return $this->teams()->invite(
            $fixture[3],
            $this->academy->id,
            $fixture[1]->id,
            $fixture[0][1]->id
        );
    }

    private function confirmFixture(array $fixture): void
    {
        $parent = $fixture[0][0];

        $this->actingAs($parent);

        $this->teams()->respond(
            $this->participantRequest($parent, 'parent'),
            $this->academy->id,
            $fixture[1]->id,
            $fixture[0][1]->id,
            true
        );
    }

    private function completeTeamFixture(): array
    {
        $fixture = $this->teamFixture();

        $this->inviteFixture($fixture);

        $student = $this->makeStudent();

        DB::table('guardian_student')->insert([
            'organization_id' => $this->academy->id,
            'guardian_id' => $fixture[0][4],
            'student_id' => $student->id,
            'relationship' => 'parent',
            'is_primary_contact' => true,
            'is_emergency_contact' => false,
            'portal_access_enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->teams()->invite(
            $fixture[3],
            $this->academy->id,
            $fixture[1]->id,
            $student->id
        );

        $this->confirmFixture($fixture);

        $parent = $fixture[0][0];

        $this->teams()->respond(
            $this->participantRequest($parent, 'parent'),
            $this->academy->id,
            $fixture[1]->id,
            $student->id,
            true
        );

        $this->actingAs($fixture[2]);

        $fixture[3] = $this->participantRequest(
            $fixture[2],
            'owner'
        );

        return $fixture;
    }

    private function lockedFixture(): array
    {
        $fixture = $this->completeTeamFixture();

        $this->teams()->lockRoster(
            $fixture[3],
            $this->academy->id,
            $fixture[1]->id
        );

        $this->atTime('2027-03-21 03:00:00');

        $fixture[4] = DB::table('academy_competition_team_members')
            ->where('organization_id', $this->academy->id)
            ->where('team_id', $fixture[1]->id)
            ->orderBy('student_id')
            ->pluck('student_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return $fixture;
    }

    private function recordTeam(
        array $fixture,
        string $result = 'gold',
        ?array $students = null
    ) {
        return $this->teams()->recordTeamResult(
            $fixture[3],
            $this->academy->id,
            $fixture[1]->id,
            $result,
            $students ?? $fixture[4]
        );
    }

    public function test_team_gold_medal_recorded_once(): void
    {
        $fixture = $this->lockedFixture();

        $record = $this->recordTeam($fixture);

        $this->assertSame('gold', $record->result);
        $this->assertTrue($record->isMedal());
        $this->assertSame(2, $record->participant_count);

        $this->assertDatabaseCount(
            'academy_competition_team_results',
            1
        );

        $this->assertDatabaseCount(
            'academy_competition_team_result_members',
            2
        );
    }

    public function test_team_silver_medal(): void
    {
        $record = $this->recordTeam(
            $this->lockedFixture(),
            'silver'
        );

        $this->assertTrue($record->isMedal());
    }

    public function test_team_bronze_medal(): void
    {
        $record = $this->recordTeam(
            $this->lockedFixture(),
            'bronze'
        );

        $this->assertTrue($record->isMedal());
    }

    public function test_team_participation_not_medal(): void
    {
        $record = $this->recordTeam(
            $this->lockedFixture(),
            'participation'
        );

        $this->assertFalse($record->isMedal());
    }

    public function test_team_disqualified_not_medal(): void
    {
        $record = $this->recordTeam(
            $this->lockedFixture(),
            'disqualified'
        );

        $this->assertFalse($record->isMedal());
    }

    public function test_academy_counts_one_team_medal(): void
    {
        $fixture = $this->lockedFixture();

        $this->recordTeam($fixture);

        $summary = $this->teams()->medalSummary(
            $fixture[3],
            $this->academy->id,
            $fixture[0][2]->id
        );

        $this->assertSame(1, $summary['gold']['team']);
        $this->assertSame(0, $summary['gold']['individual']);
        $this->assertSame(1, $summary['total_medals']);
    }

    public function test_each_participant_gets_medal_history(): void
    {
        $fixture = $this->lockedFixture();

        $this->recordTeam($fixture);

        foreach ($fixture[4] as $studentId) {
            $history = $this->registrations()->studentResultHistory(
                $fixture[3],
                $this->academy->id,
                $studentId
            );

            $this->assertSame(1, $history['gold']);
            $this->assertSame(1, $history['total_medals']);
            $this->assertSame(
                'team',
                $history['history']->first()->entry_type
            );
        }
    }

    public function test_duplicate_team_result_blocked(): void
    {
        $fixture = $this->lockedFixture();

        $this->recordTeam($fixture);

        $this->denied(
            fn () => $this->recordTeam($fixture, 'silver'),
            409
        );
    }

    public function test_future_team_result_blocked(): void
    {
        $fixture = $this->lockedFixture();

        $this->atTime('2027-03-20 00:00:00');

        $this->denied(
            fn () => $this->recordTeam($fixture),
            409
        );
    }

    public function test_unlocked_team_result_blocked(): void
    {
        $fixture = $this->completeTeamFixture();

        $this->atTime('2027-03-21 03:00:00');

        $this->denied(
            fn () => $this->recordTeam(
                $fixture,
                'gold',
                [1, 2]
            ),
            409
        );
    }

    public function test_invalid_team_result_blocked(): void
    {
        $fixture = $this->lockedFixture();

        $this->expectException(
            ValidationException::class
        );

        $this->recordTeam($fixture, 'unknown');
    }

    public function test_duplicate_participant_blocked(): void
    {
        $fixture = $this->lockedFixture();

        $id = $fixture[4][0];

        $this->expectException(
            ValidationException::class
        );

        $this->recordTeam($fixture, 'gold', [$id, $id]);
    }

    public function test_non_team_student_blocked(): void
    {
        $fixture = $this->lockedFixture();

        $other = $this->makeStudent();

        $this->denied(
            fn () => $this->recordTeam(
                $fixture,
                'gold',
                [$fixture[4][0], (int) $other->id]
            ),
            409
        );
    }

    public function test_parent_cannot_record_team_medal(): void
    {
        $fixture = $this->lockedFixture();

        $parent = $fixture[0][0];

        $this->actingAs($parent);

        $fixture[3] = $this->participantRequest(
            $parent,
            'parent'
        );

        $this->denied(fn () => $this->recordTeam($fixture));
    }

    public function test_coach_cannot_record_unassigned_team_result(): void
    {
        $fixture = $this->lockedFixture();

        $coach = $this->loginAs('coach');

        $fixture[3] = $this->participantRequest(
            $coach,
            'coach'
        );

        $this->denied(fn () => $this->recordTeam($fixture));
    }

    public function test_foreign_organization_team_result_blocked(): void
    {
        $fixture = $this->lockedFixture();

        $this->denied(fn () => $this->teams()->recordTeamResult(
            $fixture[3],
            $this->academy->id + 999,
            $fixture[1]->id,
            'gold',
            $fixture[4]
        ));
    }

    public function test_team_result_requires_financial_clearance(): void
    {
        $fixture = $this->lockedFixture();

        DB::table('academy_competition_divisions')
            ->where('id', $fixture[0][3]->id)
            ->update(['fee_minor' => 5000]);

        $this->denied(
            fn () => $this->recordTeam($fixture),
            409
        );
    }

    public function test_team_result_parent_notification(): void
    {
        $fixture = $this->lockedFixture();

        $this->recordTeam($fixture);

        $this->assertDatabaseHas('academy_notifications', [
            'organization_id' => $this->academy->id,
            'user_id' => $fixture[0][0]->id,
            'event_type' => 'team_result_recorded',
        ]);

        $parent = $fixture[0][0];

        $this->actingAs($parent);

        $portal = app(
            AcademyCompetitionTeamPortal::class
        );

        $inbox = $portal->inbox(
            $this->participantRequest($parent, 'parent'),
            $this->academy->id
        );

        $this->assertTrue(
            $inbox['notifications']
                ->getCollection()
                ->contains('event_type', 'team_result_recorded')
        );
    }

    public function test_team_result_feature_lock(): void
    {
        $fixture = $this->lockedFixture();

        config(['competitions.results_enabled' => false]);

        $this->denied(
            fn () => $this->recordTeam($fixture),
            404
        );
    }

    public function test_team_result_audit_rollback(): void
    {
        $fixture = $this->lockedFixture();

        config(['audit.modules.competitions.actions' => []]);

        try {
            $this->recordTeam($fixture);

            $this->fail('Expected audit rejection.');
        } catch (\InvalidArgumentException $e) {
            $this->assertDatabaseCount(
                'academy_competition_team_results',
                0
            );

            $this->assertDatabaseCount(
                'academy_competition_team_result_members',
                0
            );

            $this->assertDatabaseMissing('academy_notifications', [
                'event_type' => 'team_result_recorded',
            ]);
        }
    }
}
