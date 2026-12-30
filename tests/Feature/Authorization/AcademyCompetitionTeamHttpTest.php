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
use App\Services\AcademyCompetitionTeamFeeCalculator;
use App\Services\AcademyCompetitionTeamFinance;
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

class AcademyCompetitionTeamHttpTest extends TestCase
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

        config(['competitions.team_finance_enabled' => true]);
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

    private function calculator(): AcademyCompetitionTeamFeeCalculator
    {
        return app(AcademyCompetitionTeamFeeCalculator::class);
    }

    private function billing(): AcademyCompetitionTeamFinance
    {
        return app(AcademyCompetitionTeamFinance::class);
    }

    private function billableTeam(
        string $mode,
        int $amount,
        bool $membership = true
    ): array {
        $fixture = $this->completeTeamFixture();

        $team = $this->teams()->lockRoster(
            $fixture[3],
            $this->academy->id,
            $fixture[1]->id
        );

        DB::table('academy_competition_divisions')
            ->where('organization_id', $this->academy->id)
            ->where('id', $team->division_id)
            ->update([
                'fee_minor' => $amount,
                'team_fee_mode' => $mode,
            ]);

        $students = DB::table('academy_competition_team_members')
            ->where('organization_id', $this->academy->id)
            ->where('team_id', $team->id)
            ->orderBy('student_id')
            ->pluck('student_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($membership) {
            $base = [
                'organization_id' => $this->academy->id,
                'created_by' => $fixture[2]->id,
                'created_at' => now(),
                'updated_at' => now(),
                'currency' => 'MYR',
                'billing_mode' => 'calendar',
                'monthly_fee_minor' => 13000,
                'registration_fee_minor' => 5000,
            ];

            $plan = DB::table('academy_membership_plans')
                ->insertGetId($base + [
                    'name' => 'Team finance fixture',
                ]);

            foreach ($students as $student) {
                DB::table('academy_student_memberships')->insert(
                    $base + [
                        'student_id' => $student,
                        'plan_id' => $plan,
                        'starts_on' => '2026-12-01',
                        'billing_anchor_on' => '2026-12-01',
                        'next_billing_on' => '2027-01-01',
                        'status' => 'active',
                    ]
                );
            }
        }

        $fixture[4] = $students;

        return $fixture;
    }

    private function issueTeam(
        array $fixture,
        ?int $payerStudent = null
    ): array {
        return $this->billing()->issue(
            $fixture[3],
            $this->academy->id,
            $fixture[1]->id,
            $payerStudent
        );
    }

    private function teamActor($user, string $role): void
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

    private function teamPayload(array $extra = []): array
    {
        return array_merge([
            'organization_id' => $this->academy->id,
        ], $extra);
    }

    public function test_guest_cannot_access_teams(): void
    {
        $this->get('/academy/competitions/teams')
            ->assertRedirect();
    }

    public function test_owner_can_open_team_management(): void
    {
        $fixture = $this->teamFixture();

        $this->get(route('academy.competitions.teams.index'))
            ->assertOk()
            ->assertSeeText($fixture[1]->name)
            ->assertViewHas(
                'teams',
                fn ($teams) => $teams->total() === 1
            );
    }

    public function test_owner_creates_team_pattern(): void
    {
        $fixture = $this->teamFixture('team_pattern');

        $this->post(
            route('academy.competitions.teams.store'),
            $this->teamPayload([
                'division_id' => $fixture[0][3]->id,
                'name' => 'Pattern Team B',
                'minimum' => 2,
                'maximum' => 5,
            ])
        )
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('academy.competitions.teams.index'));

        $this->assertDatabaseHas('academy_competition_teams', [
            'organization_id' => $this->academy->id,
            'name' => 'Pattern Team B',
            'minimum_members' => 2,
            'maximum_members' => 5,
        ]);
    }

    public function test_invalid_team_size_rejected(): void
    {
        $fixture = $this->teamFixture();

        $this->post(
            route('academy.competitions.teams.store'),
            $this->teamPayload([
                'division_id' => $fixture[0][3]->id,
                'name' => 'Invalid Team',
                'minimum' => 5,
                'maximum' => 2,
            ])
        )->assertSessionHasErrors('maximum');
    }

    public function test_admin_cannot_manage_teams(): void
    {
        $this->loginAs('admin');

        $this->get(route('academy.competitions.teams.index'))
            ->assertForbidden();
    }

    public function test_coach_cannot_manage_teams(): void
    {
        $this->loginAs('coach');

        $this->get(route('academy.competitions.teams.index'))
            ->assertForbidden();
    }

    public function test_parent_cannot_manage_teams(): void
    {
        $this->loginAs('parent');

        $this->get(route('academy.competitions.teams.index'))
            ->assertForbidden();
    }

    public function test_owner_invites_student(): void
    {
        $f = $this->teamFixture();

        $this->post(
            route('academy.competitions.teams.invite', $f[1]->id),
            $this->teamPayload([
                'student_id' => $f[0][1]->id,
            ])
        )->assertRedirect(route('academy.competitions.teams.index'));

        $this->assertDatabaseHas('academy_competition_team_members', [
            'team_id' => $f[1]->id,
            'student_id' => $f[0][1]->id,
            'status' => 'invited',
        ]);
    }

    public function test_parent_can_see_own_invitation(): void
    {
        $f = $this->teamFixture();

        $this->inviteFixture($f);

        $this->teamActor($f[0][0], 'parent');

        $this->get(route('academy.competitions.teams.parent'))
            ->assertOk()
            ->assertSeeText($f[1]->name)
            ->assertSeeText($f[0][1]->name);
    }

    public function test_other_parent_cannot_see_invitation(): void
    {
        $f = $this->teamFixture();

        $this->inviteFixture($f);

        $this->loginAs('parent');

        $this->get(route('academy.competitions.teams.parent'))
            ->assertOk()
            ->assertViewHas(
                'teams',
                fn ($teams) => $teams->total() === 0
            );
    }

    public function test_parent_accepts_team_invitation(): void
    {
        $f = $this->teamFixture();

        $this->inviteFixture($f);

        $this->teamActor($f[0][0], 'parent');

        $this->post(
            route('academy.competitions.teams.respond', $f[1]->id),
            $this->teamPayload([
                'student_id' => $f[0][1]->id,
                'decision' => 'accept',
            ])
        )->assertRedirect(route('academy.competitions.teams.parent'));

        $this->assertDatabaseHas('academy_competition_team_members', [
            'team_id' => $f[1]->id,
            'student_id' => $f[0][1]->id,
            'status' => 'confirmed',
        ]);
    }

    public function test_parent_declines_team_invitation(): void
    {
        $f = $this->teamFixture();

        $this->inviteFixture($f);

        $this->teamActor($f[0][0], 'parent');

        $this->post(
            route('academy.competitions.teams.respond', $f[1]->id),
            $this->teamPayload([
                'student_id' => $f[0][1]->id,
                'decision' => 'decline',
            ])
        )->assertRedirect(route('academy.competitions.teams.parent'));

        $this->assertDatabaseMissing('academy_competition_team_members', [
            'team_id' => $f[1]->id,
            'student_id' => $f[0][1]->id,
        ]);
    }

    public function test_owner_removes_team_member(): void
    {
        $f = $this->teamFixture();

        $this->inviteFixture($f);

        $this->post(
            route('academy.competitions.teams.remove', $f[1]->id),
            $this->teamPayload([
                'student_id' => $f[0][1]->id,
            ])
        )->assertRedirect(route('academy.competitions.teams.index'));

        $this->assertDatabaseMissing('academy_competition_team_members', [
            'team_id' => $f[1]->id,
            'student_id' => $f[0][1]->id,
        ]);
    }

    public function test_owner_locks_confirmed_roster(): void
    {
        $f = $this->completeTeamFixture();

        $this->post(
            route('academy.competitions.teams.lock', $f[1]->id),
            $this->teamPayload()
        )->assertRedirect(route('academy.competitions.teams.index'));

        $this->assertDatabaseHas('academy_competition_teams', [
            'id' => $f[1]->id,
            'status' => 'locked',
        ]);
    }

    public function test_forged_team_organization_blocked(): void
    {
        $f = $this->teamFixture();

        $this->post(
            route('academy.competitions.teams.invite', $f[1]->id),
            $this->teamPayload([
                'organization_id' => $this->academy->id + 9999,
                'student_id' => $f[0][1]->id,
            ])
        )->assertForbidden();
    }

    public function test_team_split_invoices_created_through_http(): void
    {
        $f = $this->billableTeam('team_split', 5001);

        $this->post(
            route('academy.competitions.teams.issue', $f[1]->id),
            $this->teamPayload()
        )->assertRedirect(route('academy.competitions.teams.index'));

        $charges = DB::table('academy_competition_team_charges')
            ->where('organization_id', $this->academy->id)
            ->where('team_id', $f[1]->id);

        $this->assertSame(2, (clone $charges)->count());
        $this->assertSame(5001, (int) $charges->sum('fee_minor'));
    }

    public function test_single_payer_invoice_created_through_http(): void
    {
        $f = $this->billableTeam('team_single', 7500);

        $this->post(
            route('academy.competitions.teams.issue', $f[1]->id),
            $this->teamPayload([
                'payer_student_id' => $f[4][0],
            ])
        )->assertRedirect(route('academy.competitions.teams.index'));

        $this->assertDatabaseHas('academy_competition_team_charges', [
            'team_id' => $f[1]->id,
            'student_id' => $f[4][0],
            'fee_minor' => 7500,
        ]);
    }

    public function test_owner_records_free_team_gold(): void
    {
        $f = $this->billableTeam('free', 0);

        $this->atTime('2027-03-21 03:00:00');

        $this->post(
            route('academy.competitions.teams.result', $f[1]->id),
            $this->teamPayload([
                'result' => 'gold',
                'students' => $f[4],
            ])
        )->assertRedirect(route('academy.competitions.teams.index'));

        $this->assertDatabaseHas('academy_competition_team_results', [
            'team_id' => $f[1]->id,
            'result' => 'gold',
        ]);

        $this->teamActor($f[0][0], 'parent');

        $this->get(route('academy.competitions.teams.parent'))
            ->assertOk()
            ->assertViewHas(
                'results',
                fn ($results) => $results->count() === 2
                    && $results->every(
                        fn ($result) => $result === 'gold'
                    )
            );
    }

    public function test_unpaid_team_cannot_record_medal(): void
    {
        $f = $this->billableTeam('team_split', 5000);

        $this->atTime('2027-03-21 03:00:00');

        $this->post(
            route('academy.competitions.teams.result', $f[1]->id),
            $this->teamPayload([
                'result' => 'gold',
                'students' => $f[4],
            ])
        )->assertStatus(409);

        $this->assertDatabaseCount(
            'academy_competition_team_results',
            0
        );
    }

    public function test_duplicate_participant_rejected(): void
    {
        $f = $this->billableTeam('free', 0);

        $this->atTime('2027-03-21 03:00:00');

        $this->post(
            route('academy.competitions.teams.result', $f[1]->id),
            $this->teamPayload([
                'result' => 'gold',
                'students' => [$f[4][0], $f[4][0]],
            ])
        )->assertSessionHasErrors('students.0');
    }

    public function test_team_feature_lock(): void
    {
        $this->loginAs('owner');

        config(['competitions.teams_enabled' => false]);

        $this->get(route('academy.competitions.teams.index'))
            ->assertNotFound();

        $this->get(route('academy.competitions.teams.parent'))
            ->assertNotFound();
    }

    public function test_team_finance_feature_lock(): void
    {
        $f = $this->billableTeam('team_split', 5000);

        config(['competitions.team_finance_enabled' => false]);

        $this->post(
            route('academy.competitions.teams.issue', $f[1]->id),
            $this->teamPayload()
        )->assertNotFound();
    }

    public function test_team_result_feature_lock(): void
    {
        $f = $this->billableTeam('free', 0);

        config(['competitions.results_enabled' => false]);

        $this->post(
            route('academy.competitions.teams.result', $f[1]->id),
            $this->teamPayload([
                'result' => 'gold',
                'students' => $f[4],
            ])
        )->assertNotFound();
    }
}
