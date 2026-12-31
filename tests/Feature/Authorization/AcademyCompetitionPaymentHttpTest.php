<?php

namespace Tests\Feature\Authorization;

use App\Models\AcademyCompetition;
use App\Models\AcademyCompetitionRegistration;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\ReceivingBankAccount;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademyCompetitionEligibility;
use App\Services\AcademyCompetitionParentPortal;
use App\Services\AcademyCompetitionRegistrationService;
use App\Services\AcademyCompetitionService;
use App\Services\AcademyCompetitionTeamFeeCalculator;
use App\Services\AcademyCompetitionTeamFinance;
use App\Services\AcademyCompetitionTeamService;
use App\Services\AcademyPaymentPayerAuthorization;
use App\Services\AcademyPaymentReceiptService;
use App\Services\AcademyPaymentSubmissionService;
use App\Services\OrganizationContext;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class AcademyCompetitionPaymentHttpTest extends TestCase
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

    private function lifecycleProof(): UploadedFile
    {
        return UploadedFile::fake()
            ->createWithContent(
                'team-transfer.png',
                base64_decode(
                    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
                    true
                )
            );
    }

    private function lifecycleActor($user, string $role)
    {
        $this->actingAs($user);

        return $this->participantRequest($user, $role);
    }

    private function lifecycleFixture(
        string $mode = 'team_single',
        int $amount = 5000
    ): array {
        Storage::fake('local');

        $fixture = $this->billableTeam($mode, $amount);

        [$family, $team, $owner, $ownerRequest, $students] = $fixture;

        $org = (int) $this->academy->id;

        $this->lifecycleActor($owner, 'owner');

        $ids = $this->issueTeam(
            $fixture,
            $mode === 'team_single'
                ? (int) array_values($students)[0]
                : null
        );

        $charges = DB::table(
            'academy_competition_team_charges'
        )
            ->where('organization_id', $org)
            ->where('team_id', $team->id)
            ->orderBy('student_id')
            ->get();

        $this->assertNotEmpty($ids);

        $this->assertCount(
            $mode === 'team_single' ? 1 : count($students),
            $charges
        );

        $bank = new ReceivingBankAccount;

        $bank->forceFill([
            'organization_id' => $org,
            'recipient_user_id' => null,
            'bank_name' => 'UAT Team Bank',
            'account_number' => '0000001234',
            'account_holder' => 'Competition Academy',
            'account_last_four' => '1234',
            'is_active' => true,
            'created_by' => $owner->id,
        ])->saveOrFail();

        $grants = [];

        foreach ($charges as $charge) {
            $this->assertSame(
                (int) $family[0]->id,
                (int) $charge->payer_user_id
            );

            $request = $this->lifecycleActor($owner, 'owner');

            $grants[] = app(
                AcademyPaymentPayerAuthorization::class
            )->grant(
                $request,
                $org,
                (int) $charge->invoice_id,
                (int) $charge->payer_user_id,
                (int) $bank->id
            );
        }

        return [
            'fixture' => $fixture,
            'family' => $family,
            'team' => $team,
            'owner' => $owner,
            'parent' => $family[0],
            'org' => $org,
            'charges' => $charges,
            'grants' => $grants,
            'bank' => $bank,
            'students' => $students,
        ];
    }

    private function lifecycleSubmit(
        array $data,
        int $index = 0,
        ?int $amount = null
    ): int {
        $request = $this->lifecycleActor(
            $data['parent'],
            'parent'
        );

        $charge = $data['charges']->get($index);

        return app(
            AcademyPaymentSubmissionService::class
        )->submit(
            $request,
            $data['org'],
            $data['grants'][$index],
            $amount ?? (int) $charge->fee_minor,
            now()->toDateString(),
            'TEAM-TRANSFER-'.$charge->invoice_id.'-'.$index,
            $this->lifecycleProof()
        );
    }

    private function lifecycleConfirm(
        array $data,
        int $submissionId,
        int $index = 0,
        ?int $amount = null
    ): int {
        $request = $this->lifecycleActor(
            $data['owner'],
            'owner'
        );

        $charge = $data['charges']->get($index);

        return app(
            AcademyPaymentReceiptService::class
        )->confirm(
            $request,
            $data['org'],
            $submissionId,
            $amount ?? (int) $charge->fee_minor,
            now()->toDateString(),
            'TEAM-BANK-'.$submissionId,
            receiptVerified: true
        );
    }

    private function lifecycleClearance(array $data): void
    {
        DB::transaction(
            fn () => $this->billing()->requireClearance(
                $data['org'],
                (int) $data['team']->id
            )
        );
    }

    private function lifecycleUnpaid(array $data): void
    {
        $this->denied(
            fn () => $this->lifecycleClearance($data),
            409
        );
    }

    private function financeFamily(): array
    {
        $family = $this->family();
        $a = $this->submitFamily($family);
        $owner = $this->loginAs('owner');
        $request = $this->participantRequest($owner, 'owner');
        $base = ['organization_id' => $a->organization_id, 'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
            'currency' => 'MYR', 'billing_mode' => 'calendar', 'monthly_fee_minor' => 13000, 'registration_fee_minor' => 5000];
        $plan = DB::table('academy_membership_plans')->insertGetId($base + ['name' => 'Competition fixture']);
        $day = now()->startOfMonth()->toDateString();
        $membership = DB::table('academy_student_memberships')->insertGetId($base + [
            'student_id' => $a->student_id, 'plan_id' => $plan, 'starts_on' => $day, 'billing_anchor_on' => $day,
            'next_billing_on' => $day, 'status' => 'active',
        ]);

        return [$family, $a, $owner, $request, $membership, $day];
    }

    private function paymentFixture(): array
    {
        [$family,$a,$owner,$request] = $this->financeFamily();
        $org = (int) $this->academy->id;
        $a = $this->registrations()->review($request, $org, $a->id, 'approved');
        $bank = new ReceivingBankAccount;
        $bank->forceFill(['organization_id' => $org, 'recipient_user_id' => null, 'bank_name' => 'Test Bank',
            'account_number' => '0000001234', 'account_holder' => 'Example', 'account_last_four' => '1234', 'is_active' => true, 'created_by' => $owner->id])->saveOrFail();
        $grant = app(AcademyPaymentPayerAuthorization::class)->grant($request, $org, $a->invoice_id, $family[0]->id, $bank->id);
        $this->actingAs($family[0]);
        $r = $this->participantRequest($family[0], 'parent');

        return [$family, $a, $owner, $grant, $r, app(AcademyCompetitionParentPortal::class), $org, $bank];
    }

    private function paymentActor($user, string $role = 'parent'): void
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

    private function centerUrl(): string
    {
        return route('academy.competitions.payments.index');
    }

    private function proofData(
        int $grant,
        string $kind = 'individual'
    ): array {
        return [
            'organization_id' => $this->academy->id,
            'kind' => $kind,
            'authorization_id' => $grant,
            'amount' => '50.00',
            'transferred_on' => now()->toDateString(),
            'reference' => 'COMPETITION-HTTP-001',
            'proof' => $this->lifecycleProof(),
        ];
    }

    public function test_guest_payment_center_is_protected(): void
    {
        $this->get($this->centerUrl())->assertRedirect();
    }

    public function test_owner_cannot_enter_parent_payment_center(): void
    {
        $this->loginAs('owner');

        $this->get($this->centerUrl())->assertForbidden();
    }

    public function test_parent_can_view_individual_invoice(): void
    {
        [$family, $registration] = $this->paymentFixture();

        $this->paymentActor($family[0]);

        $this->get($this->centerUrl())
            ->assertOk()
            ->assertViewHas(
                'individualBills',
                fn ($bills) => $bills->total() === 1
            )
            ->assertViewHas(
                'states',
                fn ($states) => $states[$registration->invoice_id]['status'] === 'unpaid'
            )
            ->assertSee('name="proof"', false)
            ->assertDontSee('0000001234');
    }

    public function test_other_parent_cannot_view_individual_bill(): void
    {
        $this->paymentFixture();

        $this->loginAs('parent');

        $this->get($this->centerUrl())
            ->assertOk()
            ->assertViewHas(
                'individualBills',
                fn ($bills) => $bills->total() === 0
            );
    }

    public function test_parent_can_upload_individual_payment_proof(): void
    {
        [$family, $registration, $owner, $grant] = $this->paymentFixture();

        $this->paymentActor($family[0]);

        $this->post(
            route(
                'academy.competitions.payments.submit',
                $registration->invoice_id
            ),
            $this->proofData($grant)
        )
            ->assertSessionHasNoErrors()
            ->assertRedirect($this->centerUrl());

        $this->assertDatabaseHas('academy_payment_submissions', [
            'organization_id' => $this->academy->id,
            'invoice_id' => $registration->invoice_id,
            'submitted_by' => $family[0]->id,
            'status' => 'pending',
            'amount_minor' => 5000,
        ]);

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_parent_can_view_team_invoice(): void
    {
        $data = $this->lifecycleFixture();

        $this->paymentActor($data['parent']);

        $this->get($this->centerUrl())
            ->assertOk()
            ->assertViewHas(
                'teamBills',
                fn ($bills) => $bills->total() === 1
            )
            ->assertSeeText($data['team']->name)
            ->assertDontSee('0000001234');
    }

    public function test_parent_can_submit_team_proof(): void
    {
        $data = $this->lifecycleFixture();

        $this->paymentActor($data['parent']);

        $invoice = $data['charges']->first()->invoice_id;

        $this->post(
            route('academy.competitions.payments.submit', $invoice),
            $this->proofData($data['grants'][0], 'team')
        )
            ->assertSessionHasNoErrors()
            ->assertRedirect($this->centerUrl());

        $this->assertDatabaseHas('academy_payment_submissions', [
            'invoice_id' => $invoice,
            'status' => 'pending',
            'amount_minor' => 5000,
        ]);

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_pending_team_payment_is_displayed(): void
    {
        $data = $this->lifecycleFixture();

        $this->lifecycleSubmit($data);

        $this->paymentActor($data['parent']);

        $invoice = $data['charges']->first()->invoice_id;

        $this->get($this->centerUrl())
            ->assertOk()
            ->assertViewHas(
                'states',
                fn ($states) => $states[$invoice]['status'] === 'pending'
                    && $states[$invoice]['authorization_id'] === null
            );
    }

    public function test_confirmed_team_payment_is_displayed(): void
    {
        $data = $this->lifecycleFixture();

        $submission = $this->lifecycleSubmit($data);

        $this->lifecycleConfirm($data, $submission);

        $this->paymentActor($data['parent']);

        $invoice = $data['charges']->first()->invoice_id;

        $this->get($this->centerUrl())
            ->assertOk()
            ->assertViewHas(
                'states',
                fn ($states) => $states[$invoice]['status'] === 'paid'
                    && $states[$invoice]['remaining'] === 0
            );
    }

    public function test_split_team_invoices_are_visible(): void
    {
        $data = $this->lifecycleFixture('team_split', 5001);

        $this->paymentActor($data['parent']);

        $this->get($this->centerUrl())
            ->assertOk()
            ->assertViewHas(
                'teamBills',
                fn ($bills) => $bills->total() === 2
                    && (int) $bills->getCollection()->sum('fee_minor') === 5001
            );
    }

    public function test_team_overpayment_is_rejected(): void
    {
        $data = $this->lifecycleFixture();

        $this->paymentActor($data['parent']);

        $payload = $this->proofData($data['grants'][0], 'team');
        $payload['amount'] = '50.01';

        $this->post(
            route(
                'academy.competitions.payments.submit',
                $data['charges']->first()->invoice_id
            ),
            $payload
        )->assertSessionHasErrors('amount');

        $this->assertDatabaseCount('academy_payment_submissions', 0);
    }

    public function test_forged_payment_organization_is_blocked(): void
    {
        $data = $this->lifecycleFixture();

        $this->paymentActor($data['parent']);

        $payload = $this->proofData($data['grants'][0], 'team');
        $payload['organization_id'] = $this->academy->id + 9999;

        $this->post(
            route(
                'academy.competitions.payments.submit',
                $data['charges']->first()->invoice_id
            ),
            $payload
        )->assertForbidden();
    }

    public function test_other_parent_cannot_submit_team_payment(): void
    {
        $data = $this->lifecycleFixture();

        $this->loginAs('parent');

        $this->post(
            route(
                'academy.competitions.payments.submit',
                $data['charges']->first()->invoice_id
            ),
            $this->proofData($data['grants'][0], 'team')
        )->assertForbidden();

        $this->assertDatabaseCount('academy_payment_submissions', 0);
    }

    public function test_revoked_family_cannot_view_team_invoice(): void
    {
        $data = $this->lifecycleFixture();

        DB::table('guardian_student')
            ->where('guardian_id', $data['family'][4])
            ->update(['portal_access_enabled' => false]);

        $this->paymentActor($data['parent']);

        $this->get($this->centerUrl())
            ->assertOk()
            ->assertViewHas(
                'teamBills',
                fn ($bills) => $bills->total() === 0
            )
            ->assertViewHas(
                'billingInbox',
                fn ($inbox) => $inbox['unread'] === 0
            );
    }

    public function test_team_billing_notice_can_be_marked_read(): void
    {
        $data = $this->lifecycleFixture();

        $this->paymentActor($data['parent']);

        $notice = DB::table('academy_notifications')
            ->where('organization_id', $this->academy->id)
            ->where('user_id', $data['parent']->id)
            ->where('event_type', 'team_invoice_issued')
            ->first();

        $this->assertNotNull($notice);

        $this->post(
            route('academy.competitions.payments.read', [
                'billing',
                $notice->id,
            ]),
            ['organization_id' => $this->academy->id]
        )->assertRedirect($this->centerUrl());

        $this->assertNotNull(
            DB::table('academy_notifications')
                ->where('id', $notice->id)
                ->value('read_at')
        );
    }

    public function test_other_parent_cannot_mark_notice_read(): void
    {
        $data = $this->lifecycleFixture();

        $notice = DB::table('academy_notifications')
            ->where('organization_id', $this->academy->id)
            ->where('user_id', $data['parent']->id)
            ->where('event_type', 'team_invoice_issued')
            ->first();

        $this->assertNotNull($notice);

        $this->loginAs('parent');

        $this->post(
            route('academy.competitions.payments.read', [
                'billing',
                $notice->id,
            ]),
            ['organization_id' => $this->academy->id]
        )->assertNotFound();

        $this->assertNull(
            DB::table('academy_notifications')
                ->where('id', $notice->id)
                ->value('read_at')
        );
    }

    public function test_payment_proof_is_required(): void
    {
        $data = $this->lifecycleFixture();

        $this->paymentActor($data['parent']);

        $payload = $this->proofData($data['grants'][0], 'team');

        unset($payload['proof']);

        $this->post(
            route(
                'academy.competitions.payments.submit',
                $data['charges']->first()->invoice_id
            ),
            $payload
        )->assertSessionHasErrors('proof');
    }

    public function test_payment_registration_feature_lock(): void
    {
        $this->loginAs('parent');

        config(['competitions.registration_enabled' => false]);

        $this->get($this->centerUrl())
            ->assertNotFound();
    }
}
