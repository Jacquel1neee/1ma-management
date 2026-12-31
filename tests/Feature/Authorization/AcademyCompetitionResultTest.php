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
use App\Services\AcademyPaymentPayerAuthorization;
use App\Services\AcademyPaymentReceiptService;
use App\Services\OrganizationContext;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class AcademyCompetitionResultTest extends TestCase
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

    private function proofFile()
    {
        return UploadedFile::fake()->createWithContent('proof.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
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

    public function test_owner_records_gold_medal(): void
    {
        $fixture = $this->resultFixture();

        $result = $this->recordFixture($fixture);

        $this->assertSame('gold', $result->result);
        $this->assertTrue($result->isMedal());

        $this->assertEquals(
            $fixture[0][1]->id,
            $result->student_id
        );

        $this->assertSame(
            '2027-03-21',
            $result->competition_date->toDateString()
        );

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->academy->id,
            'module' => 'competitions',
            'action' => 'result_recorded',
        ]);
    }

    public function test_silver_medal(): void
    {
        $result = $this->recordFixture(
            $this->resultFixture(),
            'silver'
        );

        $this->assertTrue($result->isMedal());
        $this->assertSame('silver', $result->result);
    }

    public function test_bronze_medal(): void
    {
        $result = $this->recordFixture(
            $this->resultFixture(),
            'bronze'
        );

        $this->assertTrue($result->isMedal());
    }

    public function test_participation_is_not_medal(): void
    {
        $result = $this->recordFixture(
            $this->resultFixture(),
            'participation'
        );

        $this->assertFalse($result->isMedal());
    }

    public function test_withdrawn_is_not_medal(): void
    {
        $result = $this->recordFixture(
            $this->resultFixture(),
            'withdrawn'
        );

        $this->assertFalse($result->isMedal());
    }

    public function test_absent_is_not_medal(): void
    {
        $result = $this->recordFixture(
            $this->resultFixture(),
            'absent'
        );

        $this->assertFalse($result->isMedal());
    }

    public function test_disqualified_is_not_medal(): void
    {
        $result = $this->recordFixture(
            $this->resultFixture(),
            'disqualified'
        );

        $this->assertFalse($result->isMedal());
    }

    public function test_unknown_result_rejected(): void
    {
        $fixture = $this->resultFixture();

        $this->expectException(ValidationException::class);

        $this->recordFixture($fixture, 'invalid');
    }

    public function test_duplicate_result_blocked(): void
    {
        $fixture = $this->resultFixture();

        $this->recordFixture($fixture);

        $this->denied(
            fn () => $this->recordFixture($fixture, 'silver'),
            409
        );

        $this->assertDatabaseCount(
            'academy_competition_results',
            1
        );
    }

    public function test_result_before_competition_blocked(): void
    {
        $fixture = $this->resultFixture();

        $this->atTime('2027-03-20 00:00:00');

        $this->denied(
            fn () => $this->recordFixture($fixture),
            409
        );
    }

    public function test_pending_registration_cannot_receive_medal(): void
    {
        [, $registration] = $this->pending();

        $owner = $this->loginAs('owner');

        $this->atTime('2027-03-21 03:00:00');

        $this->denied(
            fn () => $this->registrations()->recordResult(
                $this->participantRequest($owner, 'owner'),
                $this->academy->id,
                $registration->id,
                'gold'
            ),
            409
        );
    }

    public function test_parent_cannot_record_result(): void
    {
        [$family, $registration] = $this->resultFixture();

        $parent = $family[0];

        $this->actingAs($parent);

        $this->denied(
            fn () => $this->registrations()->recordResult(
                $this->participantRequest($parent, 'parent'),
                $this->academy->id,
                $registration->id,
                'gold'
            )
        );
    }

    public function test_admin_cannot_record_result(): void
    {
        [, $registration] = $this->resultFixture();

        $admin = $this->loginAs('admin');

        $this->denied(
            fn () => $this->registrations()->recordResult(
                $this->participantRequest($admin, 'admin'),
                $this->academy->id,
                $registration->id,
                'gold'
            )
        );
    }

    public function test_unassigned_coach_cannot_record_result(): void
    {
        [, $registration] = $this->resultFixture();

        [$coach] = $this->gradingCoachFixture();

        $this->denied(
            fn () => $this->registrations()->recordResult(
                $this->participantRequest($coach, 'coach'),
                $this->academy->id,
                $registration->id,
                'gold'
            )
        );
    }

    public function test_assigned_coach_can_record_result(): void
    {
        $family = $this->family(['fee_minor' => 0]);

        $registration = $this->submitFamily($family);

        [$coach, $profileId] = $this->gradingCoachFixture();

        $owner = $this->loginAs('owner');
        $request = $this->participantRequest($owner, 'owner');

        $this->registrations()->assign(
            $request,
            $this->academy->id,
            $registration->id,
            $profileId
        );

        $this->registrations()->review(
            $request,
            $this->academy->id,
            $registration->id,
            'approved'
        );

        $this->atTime('2027-03-21 03:00:00');

        $this->actingAs($coach);

        $result = $this->registrations()->recordResult(
            $this->participantRequest($coach, 'coach'),
            $this->academy->id,
            $registration->id,
            'bronze'
        );

        $this->assertEquals($coach->id, $result->recorded_by);
        $this->assertSame('bronze', $result->result);
    }

    public function test_unpaid_registration_cannot_receive_medal(): void
    {
        [, $a, $owner] = $this->paymentFixture();

        $this->actingAs($owner);

        $this->atTime('2027-03-21 03:00:00');

        $this->denied(
            fn () => $this->registrations()->recordResult(
                $this->participantRequest($owner, 'owner'),
                $this->academy->id,
                $a->id,
                'gold'
            ),
            409
        );
    }

    public function test_confirmed_payment_allows_medal(): void
    {
        [, $a, $owner, $grant, $r, $portal, $org] =
            $this->paymentFixture();

        $day = now('Asia/Kuala_Lumpur')->toDateString();

        $id = $portal->submit(
            $r,
            $org,
            $a->id,
            $grant,
            5000,
            $day,
            'COMP-RESULT-001',
            $this->proofFile()
        );

        $this->actingAs($owner);

        $request = $this->participantRequest($owner, 'owner');

        app(AcademyPaymentReceiptService::class)->confirm(
            $request,
            $org,
            $id,
            5000,
            $day,
            'BANK-RESULT-001',
            receiptVerified: true
        );

        $this->atTime('2027-03-21 03:00:00');

        $result = $this->registrations()->recordResult(
            $request,
            $org,
            $a->id,
            'gold'
        );

        $this->assertSame('gold', $result->result);
    }

    public function test_result_does_not_promote_belt(): void
    {
        $fixture = $this->resultFixture();

        $student = $fixture[0][1];

        $before = $student->belt_rank;

        $this->recordFixture($fixture);

        $this->assertSame(
            $before,
            $student->fresh()->belt_rank
        );

        $this->assertDatabaseCount('academy_belt_promotions', 0);
    }

    public function test_parent_receives_result_notification(): void
    {
        $fixture = $this->resultFixture();

        $this->recordFixture($fixture);

        $this->assertDatabaseHas('academy_notifications', [
            'organization_id' => $this->academy->id,
            'module' => 'competitions',
            'event_type' => 'result_recorded',
            'user_id' => $fixture[0][0]->id,
        ]);
    }

    public function test_parent_can_view_child_medal_history(): void
    {
        $fixture = $this->resultFixture();

        $this->recordFixture($fixture);

        $parent = $fixture[0][0];
        $student = $fixture[0][1];

        $this->actingAs($parent);

        $history = $this->registrations()->studentResultHistory(
            $this->participantRequest($parent, 'parent'),
            $this->academy->id,
            $student->id
        );

        $this->assertSame(1, $history['gold']);
        $this->assertSame(1, $history['total_medals']);
        $this->assertCount(1, $history['history']);

        $this->assertFalse(
            property_exists($history['history']->first(), 'fee_minor')
        );
    }

    public function test_other_parent_cannot_view_history(): void
    {
        $fixture = $this->resultFixture();

        $this->recordFixture($fixture);

        $other = $this->loginAs('parent');

        $this->denied(
            fn () => $this->registrations()->studentResultHistory(
                $this->participantRequest($other, 'parent'),
                $this->academy->id,
                $fixture[0][1]->id
            )
        );
    }

    public function test_revoked_parent_cannot_view_history(): void
    {
        $fixture = $this->resultFixture();

        $this->recordFixture($fixture);

        DB::table('guardian_student')
            ->where('guardian_id', $fixture[0][4])
            ->update(['portal_access_enabled' => false]);

        $parent = $fixture[0][0];

        $this->actingAs($parent);

        $this->denied(
            fn () => $this->registrations()->studentResultHistory(
                $this->participantRequest($parent, 'parent'),
                $this->academy->id,
                $fixture[0][1]->id
            )
        );
    }

    public function test_result_foreign_organization_blocked(): void
    {
        $fixture = $this->resultFixture();

        $this->denied(
            fn () => $this->registrations()->recordResult(
                $fixture[3],
                $this->academy->id + 999,
                $fixture[1]->id,
                'gold'
            )
        );
    }

    public function test_result_feature_lock(): void
    {
        $fixture = $this->resultFixture();

        config(['competitions.results_enabled' => false]);

        $this->denied(
            fn () => $this->recordFixture($fixture),
            404
        );
    }

    public function test_result_audit_failure_rolls_back(): void
    {
        $fixture = $this->resultFixture();

        config(['audit.modules.competitions.actions' => []]);

        try {
            $this->recordFixture($fixture);

            $this->fail('Expected audit failure.');
        } catch (\InvalidArgumentException $e) {
            $this->assertDatabaseCount(
                'academy_competition_results',
                0
            );
        }
    }
}
