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
use App\Services\AcademyCompetitionFinance;
use App\Services\AcademyCompetitionParentPortal;
use App\Services\AcademyCompetitionRegistrationService;
use App\Services\AcademyCompetitionService;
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

class AcademyCompetitionFinanceTest extends TestCase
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

    public function test_competition_pending_has_no_invoice(): void
    {
        [, $registration] = $this->pending();

        $this->assertNull($registration->invoice_id);

        $this->assertDatabaseCount('academy_invoices', 0);
    }

    public function test_competition_submission_notification(): void
    {
        [$family, $registration] = $this->pending();

        $this->assertDatabaseHas('academy_notifications', [
            'organization_id' => $this->academy->id,
            'user_id' => $family[0]->id,
            'module' => 'competitions',
            'event_type' => 'registration_submitted',
            'event_key' => 'competition:'.$registration->id
                .':registration_submitted',
        ]);
    }

    public function test_competition_free_approval_has_no_invoice(): void
    {
        $family = $this->family(['fee_minor' => 0]);

        $registration = $this->submitFamily($family);

        $approved = $this->reviewByOwner($registration);

        $this->assertNull($approved->invoice_id);

        $this->assertDatabaseCount('academy_invoices', 0);

        DB::transaction(
            fn () => app(AcademyCompetitionFinance::class)
                ->requireClearance($approved)
        );

        $this->assertSame('approved', $approved->status);
    }

    public function test_competition_rejection_has_no_invoice(): void
    {
        [$family, $registration] = $this->pending();

        $rejected = $this->reviewByOwner(
            $registration,
            'rejected',
            'Incorrect division'
        );

        $this->assertNull($rejected->invoice_id);

        $this->assertDatabaseMissing('academy_invoices', [
            'billing_key' => 'competition:'.$registration->id,
        ]);

        $this->assertDatabaseHas('academy_notifications', [
            'user_id' => $family[0]->id,
            'module' => 'competitions',
            'event_type' => 'registration_rejected',
        ]);
    }

    public function test_competition_missing_membership_defers_billing(): void
    {
        [, $registration] = $this->pending();

        $approved = $this->reviewByOwner($registration);

        $this->assertSame('approved', $approved->status);
        $this->assertNull($approved->invoice_id);

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->academy->id,
            'module' => 'competitions',
            'action' => 'invoice_deferred',
        ]);
    }

    public function test_competition_approved_invoice(): void
    {
        [$family, $registration, $owner, $request] =
            $this->financeFamily();

        $approved = $this->registrations()->review(
            $request,
            $this->academy->id,
            $registration->id,
            'approved'
        );

        $this->assertNotNull($approved->invoice_id);

        $this->assertDatabaseHas('academy_invoices', [
            'id' => $approved->invoice_id,
            'organization_id' => $this->academy->id,
            'student_id' => $family[1]->id,
            'billing_key' => 'competition:'.$approved->id,
            'status' => 'issued',
            'total_minor' => 5000,
            'currency' => 'MYR',
        ]);

        $this->assertDatabaseHas('academy_invoice_items', [
            'invoice_id' => $approved->invoice_id,
            'item_type' => 'competition',
            'amount_minor' => 5000,
        ]);

        $this->assertDatabaseCount('academy_payments', 0);

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'competitions',
            'action' => 'invoice_issued',
        ]);
    }

    public function test_competition_invoice_retry_is_idempotent(): void
    {
        [, $a, $owner, $request] = $this->financeFamily();

        $approved = $this->registrations()->review(
            $request,
            $this->academy->id,
            $a->id,
            'approved'
        );

        $id = app(AcademyCompetitionFinance::class)->retry(
            $request,
            $this->academy->id,
            $approved->id
        );

        $this->assertEquals($approved->invoice_id, $id);
        $this->assertDatabaseCount('academy_invoices', 1);
        $this->assertDatabaseCount('academy_invoice_items', 1);
    }

    public function test_competition_invoice_notification(): void
    {
        [$family, $a] = $this->paymentFixture();

        $this->assertDatabaseHas('academy_notifications', [
            'organization_id' => $this->academy->id,
            'user_id' => $family[0]->id,
            'module' => 'competitions',
            'event_type' => 'invoice_issued',
        ]);

        $this->assertDatabaseHas('academy_notifications', [
            'user_id' => $family[0]->id,
            'event_type' => 'registration_approved',
        ]);
    }

    public function test_competition_payment_proof_stays_pending(): void
    {
        [$family, $a, $owner, $grant, $r, $portal, $org] =
            $this->paymentFixture();

        $id = $portal->submit(
            $r,
            $org,
            $a->id,
            $grant,
            5000,
            now('Asia/Kuala_Lumpur')->toDateString(),
            'COMP-001',
            $this->proofFile()
        );

        $submission = DB::table('academy_payment_submissions')
            ->find($id);

        $this->assertSame('pending', $submission->status);

        Storage::disk('local')->assertExists($submission->proof_path);

        $this->assertDatabaseMissing('academy_payments', [
            'submission_id' => $id,
        ]);

        $this->denied(
            fn () => DB::transaction(
                fn () => app(AcademyCompetitionFinance::class)
                    ->requireClearance($a)
            ),
            409
        );
    }

    public function test_competition_only_recipient_confirms_receipt(): void
    {
        [$family, $a, $owner, $grant, $r, $portal, $org] =
            $this->paymentFixture();

        $day = now('Asia/Kuala_Lumpur')->toDateString();

        $id = $portal->submit(
            $r,
            $org,
            $a->id,
            $grant,
            5000,
            $day,
            'COMP-002',
            $this->proofFile()
        );

        $receipt = app(AcademyPaymentReceiptService::class);

        $this->denied(
            fn () => $receipt->confirm(
                $r,
                $org,
                $id,
                5000,
                $day,
                'BANK-COMP-002',
                receiptVerified: true
            )
        );

        $this->actingAs($owner);

        $ownerRequest = $this->participantRequest($owner, 'owner');

        $payment = $receipt->confirm(
            $ownerRequest,
            $org,
            $id,
            5000,
            $day,
            'BANK-COMP-002',
            receiptVerified: true
        );

        $this->assertDatabaseHas('academy_payments', [
            'id' => $payment,
            'submission_id' => $id,
            'amount_minor' => 5000,
        ]);

        $this->assertDatabaseHas('academy_invoices', [
            'id' => $a->invoice_id,
            'status' => 'paid',
        ]);

        DB::transaction(
            fn () => app(AcademyCompetitionFinance::class)
                ->requireClearance($a)
        );

        $this->assertDatabaseCount('academy_payments', 1);
    }

    public function test_competition_revoked_guardian_cannot_pay(): void
    {
        [$family, $a, $owner, $grant, $r, $portal, $org] =
            $this->paymentFixture();

        DB::table('guardian_student')
            ->where('guardian_id', $family[4])
            ->update(['portal_access_enabled' => false]);

        $this->denied(fn () => $portal->submit(
            $r,
            $org,
            $a->id,
            $grant,
            5000,
            now('Asia/Kuala_Lumpur')->toDateString(),
            'COMP-REVOKED',
            $this->proofFile()
        ));

        $this->assertDatabaseCount('academy_payment_submissions', 0);
        $this->assertSame(0, $portal->inbox($r, $org)['unread']);
    }

    public function test_competition_revocation_blocks_generic_submission(): void
    {
        [$family, $a, $owner, $grant, $r, $portal, $org] =
            $this->paymentFixture();

        DB::table('guardian_student')
            ->where('guardian_id', $family[4])
            ->update(['portal_access_enabled' => false]);

        $this->denied(
            fn () => app(AcademyPaymentSubmissionService::class)
                ->submit(
                    $r,
                    $org,
                    $grant,
                    5000,
                    now('Asia/Kuala_Lumpur')->toDateString(),
                    'COMP-DENIED',
                    $this->proofFile()
                )
        );

        $this->assertDatabaseCount('academy_payment_submissions', 0);
    }

    public function test_competition_invoice_tampering_blocked(): void
    {
        [$family, $a, $owner, $grant, $r, $portal, $org] =
            $this->paymentFixture();

        DB::table('academy_invoices')
            ->where('id', $a->invoice_id)
            ->update(['total_minor' => 1]);

        $this->denied(
            fn () => app(AcademyPaymentPayerAuthorization::class)
                ->resolve($org, $grant, $family[0])
        );
    }

    public function test_competition_fake_paid_flag_does_not_clear(): void
    {
        [, $a] = $this->paymentFixture();

        DB::table('academy_invoices')
            ->where('id', $a->invoice_id)
            ->update(['status' => 'paid']);

        $this->denied(
            fn () => DB::transaction(
                fn () => app(AcademyCompetitionFinance::class)
                    ->requireClearance($a)
            ),
            409
        );
    }

    public function test_competition_notification_read_is_scoped(): void
    {
        [$family, $a, $owner, $grant, $r, $portal, $org] =
            $this->paymentFixture();

        $inbox = $portal->inbox($r, $org);

        $this->assertGreaterThan(0, $inbox['unread']);

        $id = $inbox['notifications']->first()->id;

        $portal->markRead($r, $org, $id);
        $portal->markRead($r, $org, $id);

        $this->assertSame(
            $inbox['unread'] - 1,
            $portal->inbox($r, $org)['unread']
        );

        $other = DB::table('academy_notifications')
            ->where('user_id', $owner->id)
            ->value('id');

        $this->assertNotNull($other);

        $this->denied(
            fn () => $portal->markRead($r, $org, $other),
            404
        );

        $this->denied(
            fn () => $portal->inbox($r, $org + 999)
        );
    }

    public function test_competition_notifications_are_idempotent(): void
    {
        [$family, $a] = $this->pending();

        DB::transaction(function () use ($a) {
            $finance = app(AcademyCompetitionFinance::class);

            $finance->notify($a, 'registration_submitted');
            $finance->notify($a, 'registration_submitted');
        });

        $this->assertSame(
            1,
            DB::table('academy_notifications')
                ->where('organization_id', $this->academy->id)
                ->where('user_id', $family[0]->id)
                ->where(
                    'event_key',
                    'competition:'.$a->id.':registration_submitted'
                )->count()
        );
    }
}
