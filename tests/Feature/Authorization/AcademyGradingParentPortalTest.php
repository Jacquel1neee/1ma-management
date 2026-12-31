<?php

namespace Tests\Feature\Authorization;

use App\Models\AcademyGradingApplication;
use App\Models\AcademyGradingEvent;
use App\Models\AcademyGradingRule;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\ReceivingBankAccount;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademyGradingApplicationService;
use App\Services\AcademyGradingEventService;
use App\Services\AcademyGradingFinance;
use App\Services\AcademyGradingParentPortal;
use App\Services\AcademyGradingResultService;
use App\Services\AcademyGradingReviewService;
use App\Services\AcademyGradingRuleService;
use App\Services\AcademyPaymentPayerAuthorization;
use App\Services\AcademyPaymentReceiptService;
use App\Services\AcademyPaymentSubmissionService;
use App\Services\ManagementNavigationService;
use App\Services\OrganizationContext;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class AcademyGradingParentPortalTest extends TestCase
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

    private function eventService(): AcademyGradingEventService
    {
        return app(
            AcademyGradingEventService::class
        );
    }

    private function ruleService(): AcademyGradingRuleService
    {
        return app(
            AcademyGradingRuleService::class
        );
    }

    private function applicationService(): AcademyGradingApplicationService
    {
        return app(
            AcademyGradingApplicationService::class
        );
    }

    private function reviewService(): AcademyGradingReviewService
    {
        return app(
            AcademyGradingReviewService::class
        );
    }

    private function gradingEvent(
        bool $publish = true,
        array $ruleChanges = []
    ): array {
        $this->atTime('2027-01-15 00:00:00');

        $request = $this->gradingRequest();
        $organizationId = (int) $this->academy->id;

        $event = $this->eventService()->create(
            $request,
            $organizationId,
            [
                'title' => 'January Grading',
                'venue' => 'Sungai Long',
                'starts_at_utc' => '2027-01-30 02:00:00',
                'registration_closes_at_utc' => '2027-01-25 00:00:00',
            ]
        );

        $rule = $this->ruleService()->create(
            $request,
            $organizationId,
            $event->id,
            array_replace([
                'from_belt_rank' => 'white',
                'from_dan' => 0,
                'to_belt_rank' => 'yellow_tips',
                'to_dan' => 0,
                'minimum_attendance' => null,
                'attendance_lookback_days' => null,
                'fee_minor' => 5000,
                'currency' => 'MYR',
            ], $ruleChanges)
        );

        if ($publish) {
            $event = $this->eventService()->publish(
                $request,
                $organizationId,
                $event->id
            );
        }

        return [$event, $rule];
    }

    private function assertDenied(
        int $expectedStatus,
        callable $operation
    ): void {
        try {
            $operation();
        } catch (
            HttpExceptionInterface $e
        ) {
            $this->assertSame(
                $expectedStatus,
                $e->getStatusCode()
            );

            return;
        } catch (
            ModelNotFoundException $e
        ) {
            $this->assertSame(404, $expectedStatus);

            return;
        }

        $this->fail(
            'Expected rejection: '.$expectedStatus
        );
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

    private function createGradingFamily(): array
    {
        $this->loginAs('owner');

        $this->gradingEvent();

        $event = AcademyGradingEvent::query()
            ->firstOrFail();

        $rule = AcademyGradingRule::query()
            ->firstOrFail();

        $student = $this->makeStudent();

        $parent = $this->loginAs('parent');

        $guardianId = DB::table(
            'guardians'
        )->insertGetId([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->academy->id,
            'user_id' => $parent->id,
            'name' => 'Grading Guardian',
            'phone' => '0100000011',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table(
            'guardian_student'
        )->insert([
            'organization_id' => $this->academy->id,
            'guardian_id' => $guardianId,
            'student_id' => $student->id,
            'relationship' => 'parent',
            'is_primary_contact' => true,
            'is_emergency_contact' => false,
            'portal_access_enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            $parent,
            $student,
            $event,
            $rule,
            $guardianId,
        ];
    }

    private function submitParentGrading(
        array $family
    ): AcademyGradingApplication {
        [$parent, $student, $event, $rule] = $family;

        return app(
            AcademyGradingApplicationService::class
        )->submitByParent(
            $this->participantRequest($parent, 'parent'),
            (int) $this->academy->id,
            (int) $event->id,
            (int) $rule->id,
            (int) $student->id
        );
    }

    private function financeFamily(): array
    {
        $family = $this->createGradingFamily();
        $a = $this->submitParentGrading($family);
        $owner = $this->loginAs('owner');
        $request = $this->participantRequest($owner, 'owner');
        $base = ['organization_id' => $a->organization_id, 'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
            'currency' => 'MYR', 'billing_mode' => 'calendar', 'monthly_fee_minor' => 13000, 'registration_fee_minor' => 5000];
        $plan = DB::table('academy_membership_plans')->insertGetId($base + ['name' => 'Grading fixture']);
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
        $a = app(AcademyGradingReviewService::class)->review($request, $org, $a->id, 'approved');
        $bank = new ReceivingBankAccount;
        $bank->forceFill(['organization_id' => $org, 'recipient_user_id' => null, 'bank_name' => 'Test Bank',
            'account_number' => '0000001234', 'account_holder' => 'Example', 'account_last_four' => '1234', 'is_active' => true, 'created_by' => $owner->id])->saveOrFail();
        $grant = app(AcademyPaymentPayerAuthorization::class)->grant($request, $org, $a->invoice_id, $family[0]->id, $bank->id);
        $this->actingAs($family[0]);
        $r = $this->participantRequest($family[0], 'parent');

        return [$family, $a, $owner, $grant, $r, app(AcademyGradingParentPortal::class), $org, $bank];
    }

    private function proofFile()
    {
        return UploadedFile::fake()->createWithContent('proof.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
    }

    public function test_grading_parent_payment_receipt_and_promotion(): void
    {
        [$family,$a,$owner,$grant,$r,$portal,$org] = $this->paymentFixture();
        $day = '2027-01-15';
        $id = $portal->submit($r, $org, $a->id, $grant, 5000, $day, 'TEST-001', $this->proofFile());
        $row = DB::table('academy_payment_submissions')->find($id);
        $this->assertSame('pending', $row->status);
        Storage::disk('local')->assertExists($row->proof_path);
        $this->assertDatabaseMissing('academy_payments', ['submission_id' => $id]);
        $this->assertDenied(409, fn () => DB::transaction(fn () => app(AcademyGradingFinance::class)->requireClearance($a)));
        $receipt = app(AcademyPaymentReceiptService::class);
        $this->assertDenied(403, fn () => $receipt->confirm($r, $org, $id, 5000, $day, 'BANK-001', receiptVerified: true));
        $this->actingAs($owner);
        $o = $this->participantRequest($owner, 'owner');
        $payment = $receipt->confirm($o, $org, $id, 5000, $day, 'BANK-001', receiptVerified: true);
        $this->assertDatabaseHas('academy_payment_allocations', ['payment_id' => $payment, 'invoice_id' => $a->invoice_id, 'amount_minor' => 5000]);
        $this->assertDatabaseHas('academy_invoices', ['id' => $a->invoice_id, 'status' => 'paid']);
        try {
            $receipt->confirm($o, $org, $id, 5000, $day, 'BANK-002', receiptVerified: true);
            $this->fail('Duplicate confirmation allowed');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('already been reviewed', $e->getMessage());
        }
        $this->assertSame(1, DB::table('academy_payments')->where('submission_id', $id)->count());
        $this->atTime('2027-01-30 03:00:00');
        $results = app(AcademyGradingResultService::class);
        $results->record($o, $org, $a->id, 'passed');
        $student = $results->promote($o, $org, $a->id);
        $this->assertSame('yellow_tips', $student->belt_rank);
        $this->actingAs($family[0]);
        $r = $this->participantRequest($family[0], 'parent');
        $messages = $portal->inbox($r, $org)['notifications']->getCollection();
        foreach (['payment_approved', 'belt_promoted', 'result_recorded', 'invoice_issued'] as $type) {
            $this->assertTrue($messages->contains('event_type', $type), $type);
        }
    }

    public function test_grading_parent_portal_rechecks_family_and_generic_submission(): void
    {
        [$family,$a,$owner,$grant,$r,$portal,$org] = $this->paymentFixture();
        DB::table('guardian_student')->where('guardian_id', $family[4])->update(['portal_access_enabled' => false]);
        $this->assertDenied(403, fn () => app(AcademyPaymentSubmissionService::class)->submit(
            $r, $org, $grant, 5000, '2027-01-15', 'TEST-REVOKED', $this->proofFile()));
        $this->assertSame(0, $portal->inbox($r, $org)['unread']);
        $this->assertDatabaseCount('academy_payment_submissions', 0);
    }

    public function test_grading_parent_inbox_read_is_scoped(): void
    {
        [$family,$a,$owner,$grant,$r,$portal,$org] = $this->paymentFixture();
        $list = $portal->inbox($r, $org);
        $this->assertGreaterThan(0, $list['unread']);
        $id = $list['notifications']->first()->id;
        $portal->markRead($r, $org, $id);
        $portal->markRead($r, $org, $id);
        $this->assertSame($list['unread'] - 1, $portal->inbox($r, $org)['unread']);
        $other = DB::table('academy_notifications')->where('user_id', $owner->id)->value('id');
        $this->assertNotNull($other);
        $this->assertDenied(404, fn () => $portal->markRead($r, $org, $other));
        $this->assertDenied(403, fn () => $portal->inbox($r, $org + 1000));
    }

    public function test_grading_parent_grant_cannot_be_reused_after_revocation(): void
    {
        [$family,$a,$owner,$grant,$r,$portal,$org] = $this->paymentFixture();
        $this->actingAs($owner);
        app(AcademyPaymentPayerAuthorization::class)->revoke($this->participantRequest($owner, 'owner'), $org, $grant);
        $this->actingAs($family[0]);
        $r = $this->participantRequest($family[0], 'parent');
        $this->assertDenied(403, fn () => $portal->submit($r, $org, $a->id, $grant, 5000, '2027-01-15', 'TEST-002', $this->proofFile()));
        $this->assertDatabaseCount('academy_payment_submissions', 0);
    }

    public function test_grading_unrelated_payer_grant_is_denied(): void
    {
        [$family,$a,$owner,$grant,$r,$portal,$org,$bank] = $this->paymentFixture();
        $other = $this->loginAs('parent');
        $this->actingAs($owner);
        $o = $this->participantRequest($owner, 'owner');
        $this->assertDenied(403, fn () => app(AcademyPaymentPayerAuthorization::class)
            ->grant($o, $org, $a->invoice_id, $other->id, $bank->id));
    }

    public function test_grading_partial_payment_cannot_clear_exam(): void
    {
        [$family,$a,$owner,$grant,$r,$portal,$org] = $this->paymentFixture();
        $id = $portal->submit($r, $org, $a->id, $grant, 2000, '2027-01-15', 'TEST-003', $this->proofFile());
        $this->actingAs($owner);
        $o = $this->participantRequest($owner, 'owner');
        app(AcademyPaymentReceiptService::class)->confirm($o, $org, $id, 2000, '2027-01-15', 'BANK-003', receiptVerified: true);
        $this->assertDatabaseHas('academy_invoices', ['id' => $a->invoice_id, 'status' => 'partial']);
        $this->atTime('2027-01-30 03:00:00');
        $this->assertDenied(409, fn () => app(AcademyGradingResultService::class)->record($o, $org, $a->id, 'passed'));
        $this->assertNull($a->fresh()->result);
    }

    public function test_grading_payment_form_visible_over_http(): void
    {
        [$family, $application, $owner, $grant] =
            $this->paymentFixture();

        config(['grading.parent_enabled' => true]);

        $this->actingAs($family[0]);

        $this->get(
            route('academy.grading.parent')
        )->assertOk()
            ->assertSee('name="proof"', false)
            ->assertSee('name="authorization_id"', false)
            ->assertSee('multipart/form-data', false)
            ->assertDontSee('0000001234');
    }

    public function test_grading_parent_uploads_payment_over_http(): void
    {
        [$family, $application, $owner, $grant] =
            $this->paymentFixture();

        config(['grading.parent_enabled' => true]);

        $this->actingAs($family[0]);

        $this->post(
            route(
                'academy.grading.parent.payment',
                $application->id
            ),
            [
                'organization_id' => $this->academy->id,
                'authorization_id' => $grant,
                'amount' => '50.00',
                'transferred_on' => '2027-01-15',
                'reference' => 'HTTP-GRADING-001',
                'proof' => $this->proofFile(),
            ]
        )->assertRedirect(
            route('academy.grading.parent')
        )->assertSessionHasNoErrors();

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'organization_id' => $this->academy->id,
                'invoice_id' => $application->invoice_id,
                'submitted_by' => $family[0]->id,
                'amount_minor' => 5000,
                'status' => 'pending',
            ]
        );

        $this->assertDatabaseCount(
            'academy_payments',
            0
        );
    }

    public function test_grading_payment_http_rejects_invalid_file(): void
    {
        [$family, $application, $owner, $grant] =
            $this->paymentFixture();

        config(['grading.parent_enabled' => true]);

        $this->actingAs($family[0]);

        $this->post(
            route(
                'academy.grading.parent.payment',
                $application->id
            ),
            [
                'organization_id' => $this->academy->id,
                'authorization_id' => $grant,
                'amount' => '50.00',
                'transferred_on' => '2027-01-15',
                'reference' => 'HTTP-GRADING-INVALID',
                'proof' => UploadedFile::fake()
                    ->createWithContent(
                        'receipt.txt',
                        'Invalid receipt'
                    ),
            ]
        )->assertSessionHasErrors('proof');

        $this->assertDatabaseCount(
            'academy_payment_submissions',
            0
        );
    }

    public function test_grading_payment_http_rejects_external_org(): void
    {
        [$family, $application, $owner, $grant] =
            $this->paymentFixture();

        config(['grading.parent_enabled' => true]);

        $this->actingAs($family[0]);

        $this->post(
            route(
                'academy.grading.parent.payment',
                $application->id
            ),
            [
                'organization_id' => $this->academy->id + 999,
                'authorization_id' => $grant,
                'amount' => '50.00',
                'transferred_on' => '2027-01-15',
                'reference' => 'HTTP-GRADING-EXTERNAL',
                'proof' => $this->proofFile(),
            ]
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_payment_submissions',
            0
        );
    }

    public function test_grading_payment_http_rejects_revoked_family(): void
    {
        [$family, $application, $owner, $grant] =
            $this->paymentFixture();

        config(['grading.parent_enabled' => true]);

        DB::table('guardian_student')
            ->where('guardian_id', $family[4])
            ->update([
                'portal_access_enabled' => false,
            ]);

        $this->actingAs($family[0]);

        $this->post(
            route(
                'academy.grading.parent.payment',
                $application->id
            ),
            [
                'organization_id' => $this->academy->id,
                'authorization_id' => $grant,
                'amount' => '50.00',
                'transferred_on' => '2027-01-15',
                'reference' => 'HTTP-GRADING-REVOKED',
                'proof' => $this->proofFile(),
            ]
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_payment_submissions',
            0
        );
    }

    public function test_grading_parent_can_read_notice_over_http(): void
    {
        [$family] = $this->paymentFixture();

        config(['grading.parent_enabled' => true]);

        $this->actingAs($family[0]);

        $notice = DB::table('academy_notifications')
            ->where('organization_id', $this->academy->id)
            ->where('user_id', $family[0]->id)
            ->where('module', 'grading')
            ->first();

        $this->assertNotNull($notice);

        $this->post(
            route(
                'academy.grading.parent.notice.read',
                $notice->id
            ),
            [
                'organization_id' => $this->academy->id,
            ]
        )->assertRedirect(
            route('academy.grading.parent')
        );

        $this->assertNotNull(
            DB::table('academy_notifications')
                ->where('id', $notice->id)
                ->value('read_at')
        );
    }

    public function test_grading_parent_cannot_read_owner_notice(): void
    {
        [$family, $application, $owner] =
            $this->paymentFixture();

        config(['grading.parent_enabled' => true]);

        $this->actingAs($family[0]);

        $notice = DB::table('academy_notifications')
            ->where('organization_id', $this->academy->id)
            ->where('user_id', $owner->id)
            ->where('module', 'grading')
            ->first();

        $this->assertNotNull($notice);

        $this->post(
            route(
                'academy.grading.parent.notice.read',
                $notice->id
            ),
            [
                'organization_id' => $this->academy->id,
            ]
        )->assertNotFound();

        $this->assertNull(
            DB::table('academy_notifications')
                ->where('id', $notice->id)
                ->value('read_at')
        );
    }

    public function test_grading_payment_http_remains_feature_locked(): void
    {
        [$family, $application] = $this->paymentFixture();

        config(['grading.parent_enabled' => false]);

        $this->actingAs($family[0]);

        $this->post(
            route(
                'academy.grading.parent.payment',
                $application->id
            ),
            [
                'organization_id' => $this->academy->id,
            ]
        )->assertNotFound();
    }

    public function test_grading_payment_http_rejects_excess_amount(): void
    {
        [$family, $application, $owner, $grant] =
            $this->paymentFixture();

        config(['grading.parent_enabled' => true]);

        $this->actingAs($family[0]);

        $this->post(
            route(
                'academy.grading.parent.payment',
                $application->id
            ),
            [
                'organization_id' => $this->academy->id,
                'authorization_id' => $grant,
                'amount' => '500.00',
                'transferred_on' => '2027-01-15',
                'reference' => 'HTTP-GRADING-EXCESS',
                'proof' => $this->proofFile(),
            ]
        )->assertSessionHasErrors('proof');

        $this->assertDatabaseCount(
            'academy_payment_submissions',
            0
        );
    }

    public function test_grading_bank_details_require_password_form(): void
    {
        [$family] = $this->paymentFixture();

        config(['grading.parent_enabled' => true]);

        $this->actingAs($family[0]);

        $this->get(route('academy.grading.parent'))
            ->assertOk()
            ->assertSee(
                route('academy.payer.bank-details'),
                false
            )
            ->assertSee('name="password"', false)
            ->assertDontSee('0000001234');
    }

    public function test_parent_grading_dashboard_navigation(): void
    {
        [$family] = $this->paymentFixture();

        config(['grading.parent_enabled' => true]);

        $this->actingAs($family[0]);

        $this->get(route('member.dashboard'))
            ->assertOk()
            ->assertSee(
                route('academy.grading.parent'),
                false
            );
    }

    public function test_parent_grading_navigation_is_feature_locked(): void
    {
        [$family] = $this->paymentFixture();

        config(['grading.parent_enabled' => false]);

        $this->actingAs($family[0]);

        $this->get(route('member.dashboard'))
            ->assertOk()
            ->assertDontSee(
                route('academy.grading.parent'),
                false
            );
    }

    public function test_owner_navigation_resolves_grading_management(): void
    {
        $owner = $this->loginAs('owner');

        $request = $this->participantRequest(
            $owner,
            'owner'
        );

        config(['grading.management_enabled' => true]);

        $items = app(
            ManagementNavigationService::class
        )->items(
            $request,
            config('management.navigation')
        );

        $grading = collect($items)
            ->firstWhere('permission', 'grading.view');

        $this->assertNotNull($grading);

        $this->assertSame(
            'academy.grading.index',
            $grading['route']
        );

        $this->assertTrue($grading['available']);
    }

    public function test_admin_navigation_resolves_grading_management(): void
    {
        $admin = $this->loginAs('admin');

        $request = $this->participantRequest(
            $admin,
            'admin'
        );

        config(['grading.management_enabled' => true]);

        $items = app(
            ManagementNavigationService::class
        )->items(
            $request,
            config('management.navigation')
        );

        $grading = collect($items)
            ->firstWhere('permission', 'grading.view');

        $this->assertNotNull($grading);

        $this->assertSame(
            'academy.grading.index',
            $grading['route']
        );

        $this->assertTrue($grading['available']);
    }

    public function test_coach_navigation_resolves_grading_review(): void
    {
        $coach = $this->loginAs('coach');

        $request = $this->participantRequest(
            $coach,
            'coach'
        );

        DB::table('academy_coach_profiles')->insert([
            'organization_id' => $this->academy->id,
            'user_id' => $coach->id,
            'grade' => 'Black Belt',
            'rate_minor' => 5000,
            'currency' => 'MYR',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        config(['grading.workflow_enabled' => true]);

        $items = app(
            ManagementNavigationService::class
        )->items(
            $request,
            config('management.navigation')
        );

        $grading = collect($items)
            ->firstWhere('permission', 'grading.view');

        $this->assertNotNull($grading);

        $this->assertSame(
            'academy.grading.review',
            $grading['route']
        );

        $this->assertTrue($grading['available']);
    }

    public function test_grading_wrong_proof_displays_correction_form(): void
    {
        [$family, $application, $owner, $grant, $request, $portal, $org] =
            $this->paymentFixture();

        $submission = $portal->submit(
            $request,
            $org,
            $application->id,
            $grant,
            5000,
            '2027-01-15',
            'GRADE-CORRECTION-001',
            $this->proofFile()
        );

        $this->actingAs($owner);

        app(AcademyPaymentReceiptService::class)->reportIssue(
            $this->participantRequest($owner, 'owner'),
            $org,
            $submission,
            'wrong_proof',
            'Incorrect proof supplied.',
            0
        );

        config(['grading.parent_enabled' => true]);

        $this->actingAs($family[0]);

        $this->participantRequest(
            $family[0],
            'parent'
        );

        $this->get(route('academy.grading.parent'))
            ->assertOk()
            ->assertSee('name="previous_submission_id"', false)
            ->assertSee('GRADE-CORRECTION-001')
            ->assertDontSee('0000001234');
    }

    public function test_grading_wrong_amount_blocks_correction_form(): void
    {
        [$family, $application, $owner, $grant, $request, $portal, $org] =
            $this->paymentFixture();

        $submission = $portal->submit(
            $request,
            $org,
            $application->id,
            $grant,
            5000,
            '2027-01-15',
            'GRADE-AMOUNT-001',
            $this->proofFile()
        );

        $this->actingAs($owner);

        app(AcademyPaymentReceiptService::class)->reportIssue(
            $this->participantRequest($owner, 'owner'),
            $org,
            $submission,
            'wrong_amount',
            'Actual receipt requires reconciliation.',
            2500
        );

        config(['grading.parent_enabled' => true]);

        $this->actingAs($family[0]);

        $this->participantRequest(
            $family[0],
            'parent'
        );

        $this->get(route('academy.grading.parent'))
            ->assertOk()
            ->assertDontSee('name="previous_submission_id"', false)
            ->assertDontSee('name="proof"', false);
    }

    public function test_grading_corrected_proof_keeps_payment_history(): void
    {
        [$family, $application, $owner, $grant, $request, $portal, $org] =
            $this->paymentFixture();

        $submission = $portal->submit(
            $request,
            $org,
            $application->id,
            $grant,
            5000,
            '2027-01-15',
            'GRADE-REPLACE-001',
            $this->proofFile()
        );

        $this->actingAs($owner);

        app(AcademyPaymentReceiptService::class)->reportIssue(
            $this->participantRequest($owner, 'owner'),
            $org,
            $submission,
            'wrong_proof',
            'Incorrect receipt.',
            0
        );

        $this->actingAs($family[0]);

        $parentRequest = $this->participantRequest(
            $family[0],
            'parent'
        );

        $replacement = $portal->submit(
            $parentRequest,
            $org,
            $application->id,
            $grant,
            5000,
            '2027-01-15',
            'GRADE-REPLACE-001',
            $this->proofFile(),
            $submission
        );

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $submission,
                'status' => 'disputed',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $replacement,
                'previous_submission_id' => $submission,
                'status' => 'pending',
            ]
        );

        $this->assertDatabaseCount(
            'academy_payment_submissions',
            2
        );

        $this->assertDatabaseCount(
            'academy_payments',
            0
        );
    }

    private function gradingCalendarPayload(): array
    {
        return [
            'organization_id' => $this->academy->id,
            'title' => 'Calendar Grading Examination',
            'venue' => 'Sungai Long',
            'examination_date' => '2027-02-21',
            'examination_time' => '10:30',
            'registration_deadline_date' => '2027-02-14',
            'registration_deadline_time' => '23:59',
        ];
    }

    public function test_grading_calendar_inputs_are_rendered(): void
    {
        config(['grading.management_enabled' => true]);

        $this->loginAs('owner');

        $this->get(route('academy.grading.index'))
            ->assertOk()
            ->assertSee('name="examination_date"', false)
            ->assertSee('name="examination_time"', false)
            ->assertSee('name="registration_deadline_date"', false)
            ->assertSee('name="registration_deadline_time"', false)
            ->assertDontSee('name="starts_at"', false)
            ->assertDontSee('name="registration_closes_at"', false);
    }

    public function test_grading_calendar_stores_academy_local_time_as_utc(): void
    {
        config(['grading.management_enabled' => true]);

        $this->atTime('2027-01-01 00:00:00');

        $this->academy->forceFill([
            'timezone' => 'Asia/Kuala_Lumpur',
        ])->saveOrFail();

        $this->loginAs('owner');

        $this->post(
            route('academy.grading.events.store'),
            $this->gradingCalendarPayload()
        )
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('academy.grading.index'));

        $event = AcademyGradingEvent::query()
            ->where('organization_id', $this->academy->id)
            ->where('title', 'Calendar Grading Examination')
            ->firstOrFail();

        $this->assertSame(
            '2027-02-21 02:30:00',
            $event->getRawOriginal('starts_at_utc')
        );

        $this->assertSame(
            '2027-02-14 15:59:00',
            $event->getRawOriginal('registration_closes_at_utc')
        );

        $this->assertSame('draft', $event->status);
    }

    public function test_grading_calendar_rejects_invalid_date(): void
    {
        config(['grading.management_enabled' => true]);

        $this->atTime('2027-01-01 00:00:00');

        $this->loginAs('owner');

        $payload = $this->gradingCalendarPayload();
        $payload['examination_date'] = '2027-02-30';

        $this->post(
            route('academy.grading.events.store'),
            $payload
        )->assertSessionHasErrors('examination_date');

        $this->assertSame(
            0,
            AcademyGradingEvent::query()->count()
        );
    }

    public function test_grading_calendar_rejects_invalid_time(): void
    {
        config(['grading.management_enabled' => true]);

        $this->atTime('2027-01-01 00:00:00');

        $this->loginAs('owner');

        $payload = $this->gradingCalendarPayload();
        $payload['examination_time'] = '25:90';

        $this->post(
            route('academy.grading.events.store'),
            $payload
        )->assertSessionHasErrors('examination_time');

        $this->assertSame(
            0,
            AcademyGradingEvent::query()->count()
        );
    }

    public function test_grading_calendar_requires_examination_time(): void
    {
        config(['grading.management_enabled' => true]);

        $this->atTime('2027-01-01 00:00:00');

        $this->loginAs('owner');

        $payload = $this->gradingCalendarPayload();

        unset($payload['examination_time']);

        $this->post(
            route('academy.grading.events.store'),
            $payload
        )->assertSessionHasErrors('examination_time');

        $this->assertSame(
            0,
            AcademyGradingEvent::query()->count()
        );
    }

    public function test_grading_calendar_rejects_late_registration_deadline(): void
    {
        config(['grading.management_enabled' => true]);

        $this->atTime('2027-01-01 00:00:00');

        $this->loginAs('owner');

        $payload = $this->gradingCalendarPayload();

        $payload['registration_deadline_date'] = '2027-02-22';

        $this->post(
            route('academy.grading.events.store'),
            $payload
        )->assertSessionHasErrors('registration_deadline_date');

        $this->assertSame(
            0,
            AcademyGradingEvent::query()->count()
        );
    }

    public function test_grading_calendar_rejects_conflicting_schedule(): void
    {
        config(['grading.management_enabled' => true]);

        $this->atTime('2027-01-01 00:00:00');

        $this->loginAs('owner');

        $payload = $this->gradingCalendarPayload();

        $payload['starts_at'] = '2027-03-01T10:00';

        $this->post(
            route('academy.grading.events.store'),
            $payload
        )->assertSessionHasErrors('examination_date');

        $this->assertSame(
            0,
            AcademyGradingEvent::query()->count()
        );
    }

    public function test_grading_calendar_rejects_foreign_organization(): void
    {
        config(['grading.management_enabled' => true]);

        $this->atTime('2027-01-01 00:00:00');

        $this->loginAs('owner');

        $payload = $this->gradingCalendarPayload();

        $payload['organization_id'] = $this->academy->id + 999;

        $this->post(
            route('academy.grading.events.store'),
            $payload
        )->assertForbidden();

        $this->assertSame(
            0,
            AcademyGradingEvent::query()->count()
        );
    }

    public function test_grading_calendar_blocks_parent_creation(): void
    {
        config(['grading.management_enabled' => true]);

        $this->atTime('2027-01-01 00:00:00');

        $this->loginAs('parent');

        $this->post(
            route('academy.grading.events.store'),
            $this->gradingCalendarPayload()
        )->assertForbidden();

        $this->assertSame(
            0,
            AcademyGradingEvent::query()->count()
        );
    }

    private function prepareGradingFilters(): void
    {
        config(['grading.management_enabled' => true]);

        $this->atTime('2027-01-01 00:00:00');

        $this->academy->forceFill([
            'timezone' => 'Asia/Kuala_Lumpur',
        ])->saveOrFail();

        $this->loginAs('owner');

        foreach ([
            ['Alpha Examination', '2027-02-21', '00:15'],
            ['Beta Examination', '2027-02-22', '10:30'],
        ] as [$title, $date, $time]) {
            $payload = array_replace(
                $this->gradingCalendarPayload(),
                [
                    'title' => $title,
                    'examination_date' => $date,
                    'examination_time' => $time,
                ]
            );

            $this->post(
                route('academy.grading.events.store'),
                $payload
            )->assertSessionHasNoErrors()
                ->assertRedirect(route('academy.grading.index'));
        }
    }

    public function test_grading_filter_search_by_title(): void
    {
        $this->prepareGradingFilters();

        $this->get(route('academy.grading.index', [
            'search' => 'Alpha',
        ]))->assertOk()
            ->assertSee('Alpha Examination')
            ->assertDontSee('Beta Examination');
    }

    public function test_grading_filter_uses_local_calendar_day(): void
    {
        $this->prepareGradingFilters();

        $this->get(route('academy.grading.index', [
            'exam_date' => '2027-02-21',
        ]))->assertOk()
            ->assertSee('Alpha Examination')
            ->assertDontSee('Beta Examination');
    }

    public function test_grading_filter_excludes_previous_local_day(): void
    {
        $this->prepareGradingFilters();

        $this->get(route('academy.grading.index', [
            'exam_date' => '2027-02-20',
        ]))->assertOk()
            ->assertDontSee('Alpha Examination')
            ->assertDontSee('Beta Examination');
    }

    public function test_grading_filter_draft_status(): void
    {
        $this->prepareGradingFilters();

        $this->get(route('academy.grading.index', [
            'exam_status' => 'draft',
        ]))->assertOk()
            ->assertSee('Alpha Examination')
            ->assertSee('Beta Examination');
    }

    public function test_grading_filter_published_excludes_drafts(): void
    {
        $this->prepareGradingFilters();

        $this->get(route('academy.grading.index', [
            'exam_status' => 'published',
        ]))->assertOk()
            ->assertDontSee('Alpha Examination')
            ->assertDontSee('Beta Examination');
    }

    public function test_grading_filter_combines_conditions(): void
    {
        $this->prepareGradingFilters();

        $this->get(route('academy.grading.index', [
            'search' => 'Beta',
            'exam_status' => 'draft',
            'exam_date' => '2027-02-22',
        ]))->assertOk()
            ->assertSee('Beta Examination')
            ->assertDontSee('Alpha Examination');
    }

    public function test_grading_filter_rejects_unknown_status(): void
    {
        config(['grading.management_enabled' => true]);

        $this->loginAs('owner');

        $this->get(route('academy.grading.index', [
            'exam_status' => 'unknown',
        ]))->assertSessionHasErrors('exam_status');
    }

    public function test_grading_filter_rejects_invalid_calendar_date(): void
    {
        config(['grading.management_enabled' => true]);

        $this->loginAs('owner');

        $this->get(route('academy.grading.index', [
            'exam_date' => '2027-02-30',
        ]))->assertSessionHasErrors('exam_date');
    }

    public function test_grading_filter_rejects_oversized_search(): void
    {
        config(['grading.management_enabled' => true]);

        $this->loginAs('owner');

        $this->get(route('academy.grading.index', [
            'search' => str_repeat('A', 101),
        ]))->assertSessionHasErrors('search');
    }

    public function test_grading_filter_percent_is_literal(): void
    {
        $this->prepareGradingFilters();

        $this->get(route('academy.grading.index', [
            'search' => '%',
        ]))->assertOk()
            ->assertDontSee('Alpha Examination')
            ->assertDontSee('Beta Examination');
    }

    public function test_grading_filter_parent_access_denied(): void
    {
        config(['grading.management_enabled' => true]);

        $this->loginAs('parent');

        $this->get(route('academy.grading.index', [
            'search' => 'Alpha',
        ]))->assertForbidden();
    }

    public function test_grading_filter_cannot_override_organization(): void
    {
        $this->prepareGradingFilters();

        $this->get(route('academy.grading.index', [
            'organization_id' => $this->academy->id + 999,
            'search' => 'Alpha',
        ]))->assertOk()
            ->assertSee('Alpha Examination')
            ->assertViewHas(
                'organization',
                fn ($organization) => $organization->id === $this->academy->id
            );
    }

    private function prepareReviewFilters(): array
    {
        config([
            'grading.workflow_enabled' => true,
            'grading.management_enabled' => true,
        ]);

        $family = $this->createGradingFamily();

        $application = $this->submitParentGrading($family);

        $this->loginAs('owner');

        return [$family, $application];
    }

    public function test_grading_review_filters_event(): void
    {
        [$family] = $this->prepareReviewFilters();

        $this->get(route('academy.grading.review', [
            'event_id' => $family[2]->id,
        ]))->assertOk()
            ->assertSee($family[1]->name)
            ->assertViewHas(
                'applications',
                fn ($items) => $items->total() === 1
            );
    }

    public function test_grading_review_filters_student(): void
    {
        [$family] = $this->prepareReviewFilters();

        $this->get(route('academy.grading.review', [
            'student_search' => 'Attendance',
        ]))->assertOk()
            ->assertSee($family[1]->name);
    }

    public function test_grading_review_filters_unknown_student(): void
    {
        [$family] = $this->prepareReviewFilters();

        $this->get(route('academy.grading.review', [
            'student_search' => 'MissingStudentXYZ',
        ]))->assertOk()
            ->assertDontSee($family[1]->name)
            ->assertViewHas(
                'applications',
                fn ($items) => $items->total() === 0
            );
    }

    public function test_grading_review_filters_pending(): void
    {
        [$family] = $this->prepareReviewFilters();

        $this->get(route('academy.grading.review', [
            'application_status' => 'pending',
        ]))->assertOk()
            ->assertSee($family[1]->name)
            ->assertViewHas(
                'reviewSummary',
                fn ($summary) => (int) $summary->get('pending') === 1
            );
    }

    public function test_grading_review_filters_approved(): void
    {
        [$family] = $this->prepareReviewFilters();

        $this->get(route('academy.grading.review', [
            'application_status' => 'approved',
        ]))->assertOk()
            ->assertDontSee($family[1]->name);
    }

    public function test_grading_review_filters_rejected(): void
    {
        [$family] = $this->prepareReviewFilters();

        $this->get(route('academy.grading.review', [
            'application_status' => 'rejected',
        ]))->assertOk()
            ->assertDontSee($family[1]->name);
    }

    public function test_grading_review_filters_missing_event(): void
    {
        [$family] = $this->prepareReviewFilters();

        $this->get(route('academy.grading.review', [
            'event_id' => $family[2]->id + 99999,
        ]))->assertNotFound();
    }

    public function test_grading_review_filters_invalid_status(): void
    {
        $this->prepareReviewFilters();

        $this->get(route('academy.grading.review', [
            'application_status' => 'invalid',
        ]))->assertSessionHasErrors('application_status');
    }

    public function test_grading_review_filters_invalid_event(): void
    {
        $this->prepareReviewFilters();

        $this->get(route('academy.grading.review', [
            'event_id' => -1,
        ]))->assertSessionHasErrors('event_id');
    }

    public function test_grading_review_filters_long_search(): void
    {
        $this->prepareReviewFilters();

        $this->get(route('academy.grading.review', [
            'student_search' => str_repeat('X', 101),
        ]))->assertSessionHasErrors('student_search');
    }

    public function test_grading_review_filters_literal_wildcard(): void
    {
        [$family] = $this->prepareReviewFilters();

        $this->get(route('academy.grading.review', [
            'student_search' => '%',
        ]))->assertOk()
            ->assertDontSee($family[1]->name);
    }

    public function test_grading_review_filters_parent_denied(): void
    {
        config(['grading.workflow_enabled' => true]);

        $this->loginAs('parent');

        $this->get(route('academy.grading.review', [
            'student_search' => 'Attendance',
        ]))->assertForbidden();
    }

    public function test_grading_review_filters_admin_denied(): void
    {
        config(['grading.workflow_enabled' => true]);

        $this->loginAs('admin');

        $this->get(route('academy.grading.review'))
            ->assertForbidden();
    }

    public function test_grading_review_filters_event_link(): void
    {
        [$family] = $this->prepareReviewFilters();

        $this->get(route('academy.grading.index'))
            ->assertOk()
            ->assertSee(
                route('academy.grading.review', [
                    'event_id' => $family[2]->id,
                ]),
                false
            );
    }
}
