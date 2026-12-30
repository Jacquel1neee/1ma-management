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
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class AcademyCompetitionTeamFinanceTest extends TestCase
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

    public function test_free_mode(): void
    {
        $this->assertSame(
            [],
            $this->calculator()->calculate('free', 0, [1, 2, 3])
        );
    }

    public function test_per_player_mode(): void
    {
        $charges = $this->calculator()->calculate(
            'per_player',
            5000,
            [1, 2, 3]
        );

        $this->assertSame(
            [1 => 5000, 2 => 5000, 3 => 5000],
            $charges
        );

        $this->assertSame(15000, array_sum($charges));
    }

    public function test_split_exact_amount(): void
    {
        $charges = $this->calculator()->calculate(
            'team_split',
            15000,
            [1, 2, 3]
        );

        $this->assertSame(
            [1 => 5000, 2 => 5000, 3 => 5000],
            $charges
        );
    }

    public function test_split_remainder_is_exact(): void
    {
        $charges = $this->calculator()->calculate(
            'team_split',
            10000,
            [3, 1, 2]
        );

        $this->assertSame(
            [1 => 3334, 2 => 3333, 3 => 3333],
            $charges
        );

        $this->assertSame(10000, array_sum($charges));
    }

    public function test_split_is_deterministic(): void
    {
        $this->assertSame(
            $this->calculator()->calculate(
                'team_split',
                10001,
                [1, 2, 3]
            ),
            $this->calculator()->calculate(
                'team_split',
                10001,
                [3, 2, 1]
            )
        );
    }

    public function test_single_payer_mode(): void
    {
        $this->assertSame(
            [2 => 15000],
            $this->calculator()->calculate(
                'team_single',
                15000,
                [1, 2, 3],
                2
            )
        );
    }

    public function test_external_single_payer_rejected(): void
    {
        $this->expectException(
            ValidationException::class
        );

        $this->calculator()->calculate(
            'team_single',
            15000,
            [1, 2, 3],
            99
        );
    }

    public function test_invalid_fee_mode_rejected(): void
    {
        $this->expectException(
            ValidationException::class
        );

        $this->calculator()->calculate(
            'unknown',
            10000,
            [1, 2]
        );
    }

    public function test_negative_team_fee_rejected(): void
    {
        $this->expectException(
            ValidationException::class
        );

        $this->calculator()->calculate(
            'per_player',
            -1,
            [1, 2]
        );
    }

    public function test_duplicate_student_rejected(): void
    {
        $this->expectException(
            ValidationException::class
        );

        $this->calculator()->calculate(
            'team_split',
            10000,
            [1, 1]
        );
    }

    public function test_free_mode_rejects_positive_amount(): void
    {
        $this->expectException(
            ValidationException::class
        );

        $this->calculator()->calculate(
            'free',
            10000,
            [1, 2]
        );
    }

    public function test_free_team_has_no_invoice(): void
    {
        $fixture = $this->billableTeam('free', 0, false);

        $this->assertSame([], $this->issueTeam($fixture));
        $this->assertDatabaseCount('academy_invoices', 0);
    }

    public function test_per_player_creates_independent_invoices(): void
    {
        $fixture = $this->billableTeam('per_player', 5000);

        $invoices = $this->issueTeam($fixture);

        $this->assertCount(2, $invoices);

        $this->assertDatabaseCount(
            'academy_competition_team_charges',
            2
        );

        $this->assertSame(
            10000,
            (int) DB::table('academy_invoices')->sum('total_minor')
        );

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_split_invoices_preserve_total(): void
    {
        $fixture = $this->billableTeam('team_split', 10001);

        $this->issueTeam($fixture);

        $this->assertSame(
            10001,
            (int) DB::table('academy_invoices')->sum('total_minor')
        );

        $this->assertSame(
            10001,
            (int) DB::table(
                'academy_competition_team_charges'
            )->sum('fee_minor')
        );
    }

    public function test_single_payer_creates_one_invoice(): void
    {
        $fixture = $this->billableTeam('team_single', 15000);

        $invoices = $this->issueTeam(
            $fixture,
            $fixture[4][0]
        );

        $this->assertCount(1, $invoices);

        $this->assertDatabaseHas('academy_invoices', [
            'student_id' => $fixture[4][0],
            'total_minor' => 15000,
            'status' => 'issued',
        ]);
    }

    public function test_duplicate_billing_is_idempotent(): void
    {
        $fixture = $this->billableTeam('team_split', 10000);

        $first = $this->issueTeam($fixture);
        $second = $this->issueTeam($fixture);

        $this->assertEqualsCanonicalizing($first, $second);

        $this->assertDatabaseCount('academy_invoices', 2);
        $this->assertDatabaseCount('academy_invoice_items', 2);
    }

    public function test_missing_membership_blocks_billing(): void
    {
        $fixture = $this->billableTeam(
            'team_split',
            10000,
            false
        );

        $this->denied(
            fn () => $this->issueTeam($fixture),
            409
        );

        $this->assertDatabaseCount('academy_invoices', 0);
    }

    public function test_invalid_payer_change_blocked_after_issue(): void
    {
        $fixture = $this->billableTeam('team_single', 15000);

        $this->issueTeam($fixture, $fixture[4][0]);

        $this->denied(
            fn () => $this->issueTeam(
                $fixture,
                $fixture[4][1]
            ),
            409
        );

        $this->assertDatabaseCount('academy_invoices', 1);
    }

    public function test_team_invoice_notification_created(): void
    {
        $fixture = $this->billableTeam('per_player', 5000);

        $this->issueTeam($fixture);

        $this->assertDatabaseHas('academy_notifications', [
            'organization_id' => $this->academy->id,
            'user_id' => $fixture[0][0]->id,
            'event_type' => 'team_invoice_issued',
        ]);
    }

    public function test_unpaid_team_cannot_clear(): void
    {
        $fixture = $this->billableTeam('team_split', 10000);

        $this->issueTeam($fixture);

        $this->denied(
            fn () => DB::transaction(
                fn () => $this->billing()->requireClearance(
                    $this->academy->id,
                    $fixture[1]->id
                )
            ),
            409
        );
    }

    public function test_fake_paid_flag_cannot_clear_team(): void
    {
        $fixture = $this->billableTeam('team_split', 10000);

        $this->issueTeam($fixture);

        DB::table('academy_invoices')->update([
            'status' => 'paid',
        ]);

        $this->denied(
            fn () => DB::transaction(
                fn () => $this->billing()->requireClearance(
                    $this->academy->id,
                    $fixture[1]->id
                )
            ),
            409
        );
    }

    public function test_wrong_parent_cannot_access_invoice(): void
    {
        $fixture = $this->billableTeam('team_split', 10000);

        $ids = $this->issueTeam($fixture);

        $other = $this->loginAs('parent');

        $this->denied(
            fn () => $this->billing()->checkInvoice(
                $this->academy->id,
                $ids[0],
                $other,
                false
            )
        );
    }

    public function test_revoked_parent_cannot_access_invoice(): void
    {
        $fixture = $this->billableTeam('team_split', 10000);

        $ids = $this->issueTeam($fixture);

        DB::table('guardian_student')
            ->where('guardian_id', $fixture[0][4])
            ->update(['portal_access_enabled' => false]);

        $this->denied(
            fn () => $this->billing()->checkInvoice(
                $this->academy->id,
                $ids[0],
                $fixture[0][0],
                false
            )
        );
    }

    public function test_team_invoice_audit_rollback(): void
    {
        $fixture = $this->billableTeam('team_split', 10000);

        config(['audit.modules.competitions.actions' => []]);

        try {
            $this->issueTeam($fixture);

            $this->fail('Audit rejection expected.');
        } catch (\InvalidArgumentException $e) {
            $this->assertDatabaseCount('academy_invoices', 0);
            $this->assertDatabaseCount('academy_invoice_items', 0);
            $this->assertDatabaseCount(
                'academy_competition_team_charges',
                0
            );
        }
    }

    public function test_team_finance_feature_lock(): void
    {
        $fixture = $this->billableTeam('team_split', 10000);

        config(['competitions.team_finance_enabled' => false]);

        $this->denied(
            fn () => $this->issueTeam($fixture),
            404
        );
    }
}
