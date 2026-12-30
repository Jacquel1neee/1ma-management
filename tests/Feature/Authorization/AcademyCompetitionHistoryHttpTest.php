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
use App\Services\AcademyCompetitionTeamService;
use App\Services\OrganizationContext;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class AcademyCompetitionHistoryHttpTest extends TestCase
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

    private function resultFixture(): array
    {
        $family = $this->family(['fee_minor' => 0]);

        $registration = $this->submitFamily($family);

        $owner = $this->loginAs('owner');

        $request = $this->participantRequest($owner, 'owner');

        $approved = $this->registrations()->review(
            $request,
            $this->academy->id,
            $registration->id,
            'approved'
        );

        $this->atTime('2027-03-21 03:00:00');

        return [$family, $approved, $owner, $request];
    }

    private function recordFixture(
        array $fixture,
        string $result = 'gold'
    ) {
        return $this->registrations()->recordResult(
            $fixture[3],
            $this->academy->id,
            $fixture[1]->id,
            $result
        );
    }

    private function historyActor($user, string $role): void
    {
        $this->actingAs($user);

        $this->withSession([
            OrganizationContext::SESSION_KEY => [
                'user_id' => $user->id,
                'organization_id' => $this->academy->id,
            ],
            config('active-role.session_key') => [
                'user_id' => $user->id,
                'role' => $role,
            ],
        ]);
    }

    private function historyUrl(array $filters = []): string
    {
        return route('academy.competitions.history', $filters);
    }

    public function test_guest_cannot_view_medals(): void
    {
        $this->get($this->historyUrl())->assertRedirect();
    }

    public function test_owner_can_open_empty_dashboard(): void
    {
        $this->loginAs('owner');

        $this->get($this->historyUrl())
            ->assertOk()
            ->assertViewHas(
                'summary',
                fn ($summary) => $summary['total_medals'] === 0
            );
    }

    public function test_owner_individual_gold_count(): void
    {
        $fixture = $this->resultFixture();

        $this->recordFixture($fixture, 'gold');

        $this->get($this->historyUrl())
            ->assertOk()
            ->assertViewHas(
                'summary',
                fn ($summary) => $summary['gold']['individual'] === 1
                    && $summary['gold']['team'] === 0
                    && $summary['total_medals'] === 1
            );
    }

    public function test_team_gold_counts_once_per_academy(): void
    {
        $fixture = $this->lockedFixture();

        $this->recordTeam($fixture);

        $this->get($this->historyUrl())
            ->assertOk()
            ->assertViewHas(
                'summary',
                fn ($summary) => $summary['gold']['team'] === 1
                    && $summary['gold']['individual'] === 0
                    && $summary['total_medals'] === 1
            );
    }

    public function test_competition_filter_returns_team_medal(): void
    {
        $fixture = $this->lockedFixture();

        $this->recordTeam($fixture, 'silver');

        $this->get($this->historyUrl([
            'competition_id' => $fixture[0][2]->id,
        ]))
            ->assertOk()
            ->assertViewHas(
                'summary',
                fn ($summary) => $summary['silver']['team'] === 1
                    && $summary['total_medals'] === 1
            );
    }

    public function test_participation_is_not_counted_as_medal(): void
    {
        $fixture = $this->resultFixture();

        $this->recordFixture($fixture, 'participation');

        $this->get($this->historyUrl())
            ->assertOk()
            ->assertViewHas(
                'summary',
                fn ($summary) => $summary['total_medals'] === 0
            );
    }

    public function test_team_disqualified_is_not_medal(): void
    {
        $fixture = $this->lockedFixture();

        $this->recordTeam($fixture, 'disqualified');

        $this->get($this->historyUrl())
            ->assertOk()
            ->assertViewHas(
                'summary',
                fn ($summary) => $summary['total_medals'] === 0
            );
    }

    public function test_owner_can_view_student_history(): void
    {
        $fixture = $this->resultFixture();

        $this->recordFixture($fixture, 'bronze');

        $this->get($this->historyUrl([
            'student_id' => $fixture[0][1]->id,
        ]))
            ->assertOk()
            ->assertViewHas(
                'history',
                fn ($history) => $history['bronze'] === 1
                    && $history['total_medals'] === 1
                    && $history['history']->count() === 1
            );
    }

    public function test_parent_can_view_child_gold(): void
    {
        $fixture = $this->resultFixture();

        $this->recordFixture($fixture);

        $this->historyActor($fixture[0][0], 'parent');

        $this->get($this->historyUrl([
            'student_id' => $fixture[0][1]->id,
        ]))
            ->assertOk()
            ->assertViewHas(
                'history',
                fn ($history) => $history['gold'] === 1
            )
            ->assertViewHas(
                'summary',
                fn ($summary) => $summary === null
            );
    }

    public function test_parent_team_result_history(): void
    {
        $fixture = $this->lockedFixture();

        $this->recordTeam($fixture, 'silver');

        $this->historyActor($fixture[0][0], 'parent');

        foreach ($fixture[4] as $studentId) {
            $this->get($this->historyUrl([
                'student_id' => $studentId,
            ]))
                ->assertOk()
                ->assertViewHas(
                    'history',
                    fn ($history) => $history['silver'] === 1
                        && $history['history']->first()->entry_type === 'team'
                );
        }
    }

    public function test_other_parent_cannot_view_history(): void
    {
        $fixture = $this->resultFixture();

        $this->recordFixture($fixture);

        $this->loginAs('parent');

        $this->get($this->historyUrl([
            'student_id' => $fixture[0][1]->id,
        ]))->assertForbidden();
    }

    public function test_revoked_parent_cannot_view_history(): void
    {
        $fixture = $this->resultFixture();

        $this->recordFixture($fixture);

        DB::table('guardian_student')
            ->where('guardian_id', $fixture[0][4])
            ->update(['portal_access_enabled' => false]);

        $this->historyActor($fixture[0][0], 'parent');

        $this->get($this->historyUrl([
            'student_id' => $fixture[0][1]->id,
        ]))->assertForbidden();
    }

    public function test_parent_cannot_request_academy_medals(): void
    {
        $family = $this->family();

        $this->historyActor($family[0], 'parent');

        $this->get($this->historyUrl([
            'competition_id' => $family[2]->id,
        ]))->assertForbidden();
    }

    public function test_admin_cannot_view_medal_dashboard(): void
    {
        $this->loginAs('admin');

        $this->get($this->historyUrl())->assertForbidden();
    }

    public function test_coach_cannot_view_unrestricted_history(): void
    {
        $this->loginAs('coach');

        $this->get($this->historyUrl())->assertForbidden();
    }

    public function test_unknown_competition_returns_not_found(): void
    {
        $this->loginAs('owner');

        $this->get($this->historyUrl([
            'competition_id' => 999999,
        ]))->assertNotFound();
    }

    public function test_results_feature_lock(): void
    {
        $this->loginAs('owner');

        config(['competitions.results_enabled' => false]);

        $this->get($this->historyUrl())->assertNotFound();
    }

    public function test_team_results_hidden_when_team_feature_disabled(): void
    {
        $fixture = $this->lockedFixture();

        $this->recordTeam($fixture);

        config(['competitions.teams_enabled' => false]);

        $this->get($this->historyUrl())
            ->assertOk()
            ->assertViewHas(
                'summary',
                fn ($summary) => $summary['total_medals'] === 0
            );
    }

    private function d4eCompleteTeamFixture(string $discipline): array
    {
        $fixture = $this->teamFixture($discipline);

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

    private function d4eLockedFixture(string $discipline): array
    {
        $fixture = $this->d4eCompleteTeamFixture($discipline);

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

    public function test_d4e_individual_gold_medal(): void
    {
        $f = $this->resultFixture();

        $this->recordFixture($f, 'gold');

        $this->historyActor($f[0][0], 'parent');

        $data = $this->get('/member?child='.$f[0][1]->id)
            ->assertOk()
            ->viewData('memberDashboard')['achievements'];

        $this->assertSame(1, $data['medals']['gold']);
        $this->assertSame(1, $data['medals']['total']);
        $this->assertSame('gold', $data['results'][0]['medal']);
        $this->assertFalse($data['results'][0]['team']);
    }

    public function test_d4e_participation_is_not_medal(): void
    {
        $f = $this->resultFixture();

        $this->recordFixture($f, 'participation');

        $this->historyActor($f[0][0], 'parent');

        $data = $this->get('/member?child='.$f[0][1]->id)
            ->assertOk()
            ->viewData('memberDashboard')['achievements'];

        $this->assertSame(0, $data['medals']['total']);
        $this->assertNull($data['results'][0]['medal']);
        $this->assertCount(1, $data['results']);
    }

    public function test_d4e_team_sparring_silver(): void
    {
        $f = $this->d4eLockedFixture('team_sparring');

        $this->recordTeam($f, 'silver');

        $this->historyActor($f[0][0], 'parent');

        $this->assertCount(2, $f[4]);

        foreach ($f[4] as $studentId) {
            $data = $this->get('/member?child='.$studentId)
                ->assertOk()
                ->viewData('memberDashboard')['achievements'];

            $this->assertSame(1, $data['medals']['silver']);
            $this->assertSame(1, $data['medals']['total']);
            $this->assertTrue($data['results'][0]['team']);

            $this->assertSame(
                'Team Sparring',
                $data['results'][0]['discipline']['en']
            );
        }
    }

    public function test_d4e_team_pattern_bronze(): void
    {
        $f = $this->d4eLockedFixture('team_pattern');

        $this->recordTeam($f, 'bronze');

        $this->historyActor($f[0][0], 'parent');

        foreach ($f[4] as $studentId) {
            $data = $this->get('/member?child='.$studentId)
                ->assertOk()
                ->viewData('memberDashboard')['achievements'];

            $this->assertSame(1, $data['medals']['bronze']);
            $this->assertSame(1, $data['medals']['total']);
            $this->assertTrue($data['results'][0]['team']);

            $this->assertSame(
                'Team Pattern',
                $data['results'][0]['discipline']['en']
            );
        }
    }

    public function test_d4e_team_disqualified_has_no_medal(): void
    {
        $f = $this->lockedFixture();

        $this->recordTeam($f, 'disqualified');

        $this->historyActor($f[0][0], 'parent');

        $data = $this->get('/member?child='.$f[4][0])
            ->assertOk()
            ->viewData('memberDashboard')['achievements'];

        $this->assertSame(0, $data['medals']['total']);
        $this->assertNull($data['results'][0]['medal']);
        $this->assertTrue($data['results'][0]['team']);
    }

    public function test_d4e_team_feature_disabled(): void
    {
        $f = $this->lockedFixture();

        $this->recordTeam($f, 'gold');

        $this->historyActor($f[0][0], 'parent');

        config(['competitions.teams_enabled' => false]);

        $data = $this->get('/member?child='.$f[4][0])
            ->assertOk()
            ->viewData('memberDashboard')['achievements'];

        $this->assertSame(0, $data['medals']['total']);
        $this->assertSame([], $data['results']);
    }

    public function test_d4e_competition_notification_count(): void
    {
        $f = $this->resultFixture();

        $this->historyActor($f[0][0], 'parent');

        $url = '/member?child='.$f[0][1]->id;

        $before = $this->get($url)
            ->assertOk()
            ->viewData('memberDashboard')['member_notices']['competitions'];

        $id = DB::table('academy_notifications')
            ->insertGetId([
                'organization_id' => $this->academy->id,
                'user_id' => $f[0][0]->id,
                'module' => 'competitions',
                'event_type' => 'd4e_result',
                'event_key' => 'competition:'.$f[1]->id.':d4e_result',
                'title' => 'D4E private competition alert',
                'message' => 'Internal fixture content',
                'read_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        $after = $this->get($url)
            ->assertOk()
            ->assertDontSee('D4E private competition alert')
            ->viewData('memberDashboard')['member_notices']['competitions'];

        $this->assertSame($before + 1, $after);

        DB::table('academy_notifications')
            ->where('id', $id)
            ->update(['read_at' => now()]);

        $final = $this->get($url)
            ->assertOk()
            ->viewData('memberDashboard')['member_notices']['competitions'];

        $this->assertSame($before, $final);
    }

    private function d4gTeamDashboard(array $fixture, int $studentId)
    {
        $this->historyActor($fixture[0][0], 'parent');

        return $this->get('/member?child='.$studentId)
            ->assertOk();
    }

    private function d4gTeamCount(array $fixture, int $studentId): int
    {
        $response = $this->d4gTeamDashboard(
            $fixture,
            $studentId
        );

        $notices = $response->viewData(
            'memberDashboard'
        )['member_notices'];

        $this->assertArrayHasKey('teams', $notices);

        return $notices['teams'];
    }

    public function test_d4g_team_invitation_notification(): void
    {
        $f = $this->teamFixture();

        $this->inviteFixture($f);

        $studentId = (int) $f[0][1]->id;

        $this->assertSame(
            1,
            $this->d4gTeamCount($f, $studentId)
        );

        $this->d4gTeamDashboard($f, $studentId)
            ->assertSee('data-member-notice="teams"', false)
            ->assertSee('Team competitions')
            ->assertSee('团体比赛通知');
    }

    public function test_d4g_team_locked_roster_notification(): void
    {
        $f = $this->lockedFixture();

        foreach ($f[4] as $studentId) {
            $this->assertSame(
                1,
                $this->d4gTeamCount($f, $studentId)
            );
        }
    }

    public function test_d4g_team_sparring_result_notification(): void
    {
        $f = $this->d4eLockedFixture('team_sparring');

        $this->recordTeam($f, 'gold');

        foreach ($f[4] as $studentId) {
            $this->assertSame(
                2,
                $this->d4gTeamCount($f, $studentId)
            );
        }
    }

    public function test_d4g_team_pattern_result_notification(): void
    {
        $f = $this->d4eLockedFixture('team_pattern');

        $this->recordTeam($f, 'silver');

        foreach ($f[4] as $studentId) {
            $this->assertSame(
                2,
                $this->d4gTeamCount($f, $studentId)
            );
        }
    }

    public function test_d4g_team_sibling_read_isolation(): void
    {
        $f = $this->lockedFixture();

        $this->assertCount(2, $f[4]);

        [$first, $second] = $f[4];

        $this->assertSame(1, $this->d4gTeamCount($f, $first));
        $this->assertSame(1, $this->d4gTeamCount($f, $second));

        $member = DB::table('academy_competition_team_members')
            ->where('organization_id', $this->academy->id)
            ->where('team_id', $f[1]->id)
            ->where('student_id', $first)
            ->value('id');

        $this->assertNotNull($member);

        $updated = DB::table('academy_notifications')
            ->where('organization_id', $this->academy->id)
            ->where('user_id', $f[0][0]->id)
            ->where('event_key', 'competition-team:'.$member.':team_locked')
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        $this->assertSame(1, $updated);

        $this->assertSame(0, $this->d4gTeamCount($f, $first));
        $this->assertSame(1, $this->d4gTeamCount($f, $second));
    }

    public function test_d4g_team_notification_feature_lock(): void
    {
        $f = $this->lockedFixture();

        $this->assertSame(
            1,
            $this->d4gTeamCount($f, $f[4][0])
        );

        config(['competitions.teams_enabled' => false]);

        $response = $this->d4gTeamDashboard($f, $f[4][0]);

        $response->assertDontSee(
            'data-member-notice="teams"',
            false
        );

        $this->assertArrayNotHasKey(
            'teams',
            $response->viewData('memberDashboard')['member_notices']
        );
    }

    public function test_d4g_team_result_feature_lock(): void
    {
        $f = $this->lockedFixture();

        $this->recordTeam($f, 'bronze');

        $this->assertSame(
            2,
            $this->d4gTeamCount($f, $f[4][0])
        );

        config(['competitions.results_enabled' => false]);

        $this->assertSame(
            1,
            $this->d4gTeamCount($f, $f[4][0])
        );
    }

    public function test_d4g_team_revoked_guardian(): void
    {
        $f = $this->lockedFixture();

        $this->assertSame(
            1,
            $this->d4gTeamCount($f, $f[4][0])
        );

        DB::table('guardian_student')
            ->where('organization_id', $this->academy->id)
            ->where('guardian_id', $f[0][4])
            ->where('student_id', $f[4][0])
            ->update(['portal_access_enabled' => false]);

        $this->historyActor($f[0][0], 'parent');

        $this->get('/member?child='.$f[4][0])
            ->assertNotFound();

        $this->assertSame(
            1,
            $this->d4gTeamCount($f, $f[4][1])
        );
    }

    public function test_d4g_dashboard_does_not_mark_team_notices_read(): void
    {
        $f = $this->lockedFixture();

        $before = DB::table('academy_notifications')
            ->where('organization_id', $this->academy->id)
            ->where('user_id', $f[0][0]->id)
            ->where('event_type', 'team_locked')
            ->whereNull('read_at')
            ->count();

        $this->assertSame(2, $before);

        $this->d4gTeamDashboard($f, $f[4][0]);

        $after = DB::table('academy_notifications')
            ->where('organization_id', $this->academy->id)
            ->where('user_id', $f[0][0]->id)
            ->where('event_type', 'team_locked')
            ->whereNull('read_at')
            ->count();

        $this->assertSame($before, $after);
    }

    public function test_d4g_team_registration_feature_lock(): void
    {
        $f = $this->lockedFixture();

        config(['competitions.registration_enabled' => false]);

        $response = $this->d4gTeamDashboard($f, $f[4][0]);

        $notices = $response->viewData(
            'memberDashboard'
        )['member_notices'];

        $this->assertArrayNotHasKey('teams', $notices);
        $this->assertArrayNotHasKey('competitions', $notices);
    }
}
