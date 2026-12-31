<?php

namespace Tests\Feature\Authorization;

use App\Http\Middleware\EnsureAcademySettingsEnabled;
use App\Models\AcademyClassSession;
use App\Models\AcademyCoachProfile;
use App\Models\AcademyPaymentSubmission;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\ReceivingBankAccount;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademyMembershipLifecycleService;
use App\Services\AcademyPaymentProofStorage;
use App\Services\AcademyPaymentReceiptService;
use App\Services\OrganizationContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AcademyOperationsHttpTest extends TestCase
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

    private function setupTeaching(): array
    {
        $owner = $this->loginAs();

        $coach = $this->makeCoach();

        $profile = $this->createProfile(
            $coach,
            '50.00'
        );

        $session = $this->createSession($profile);

        return [$owner, $coach, $session];
    }

    private function atTime(string $time): void
    {
        $this->travelTo(
            Carbon::parse($time, 'UTC')
        );
    }

    private function submitTeaching(
        AcademyClassSession $session,
        ?string $reason = null
    ) {
        return $this->postJson(
            route('academy.teaching.submit', $session->id),
            [
                'organization_id' => $this->academy->id,
                'reason' => $reason,
            ]
        );
    }

    private function reviewTeaching(
        AcademyClassSession $session,
        string $decision = 'approved',
        ?string $reason = null
    ) {
        return $this->postJson(
            route('academy.teaching.review', $session->id),
            [
                'organization_id' => $this->academy->id,
                'decision' => $decision,
                'reason' => $reason,
            ]
        );
    }

    public function test_admin_can_generate_weekly_classes(): void
    {
        $this->loginAs();

        $profile = $this->createProfile(
            $this->makeCoach()
        );

        $this->loginAs('admin');

        $this->atTime('2027-01-09 02:00:00');

        $this->postJson(
            route('academy.operations.repeat'),
            array_merge(
                $this->scheduleData($profile),
                ['weeks' => 4]
            )
        )->assertRedirect();

        $this->assertDatabaseCount(
            'academy_class_sessions',
            4
        );

        $this->assertDatabaseHas(
            'academy_class_sessions',
            [
                'organization_id' => $this->academy->id,
                'starts_at_utc' => '2027-01-31 02:00:00',
            ]
        );
    }

    public function test_recurring_batch_rolls_back_on_conflict(): void
    {
        $this->loginAs();

        $profile = $this->createProfile(
            $this->makeCoach()
        );

        $this->atTime('2027-01-09 02:00:00');

        $existing = $this->scheduleData($profile);
        $existing['starts_at'] = '2027-01-17T10:00';
        $existing['ends_at'] = '2027-01-17T11:00';

        $this->postJson(
            route('academy.coaching.sessions.create'),
            $existing
        )->assertRedirect();

        $this->postJson(
            route('academy.operations.repeat'),
            array_merge(
                $this->scheduleData($profile),
                ['weeks' => 4]
            )
        )->assertStatus(409);

        $this->assertDatabaseCount(
            'academy_class_sessions',
            1
        );
    }

    public function test_admin_holiday_cancels_all_future_classes(): void
    {
        $this->loginAs();

        $first = $this->createProfile($this->makeCoach());
        $second = $this->createProfile($this->makeCoach());

        $this->createSession($first);
        $this->createSession($second);

        $this->loginAs('admin');
        $this->atTime('2027-01-09 02:00:00');

        $this->postJson(
            route('academy.operations.close'),
            [
                'organization_id' => $this->academy->id,
                'date' => '2027-01-10',
                'reason' => 'Public Holiday',
            ]
        )->assertRedirect();

        $this->assertSame(
            2,
            AcademyClassSession::query()
                ->where('status', 'cancelled')
                ->count()
        );

        $this->assertDatabaseHas(
            'academy_closures',
            [
                'organization_id' => $this->academy->id,
                'closure_date' => '2027-01-10',
                'is_active' => true,
            ]
        );
    }

    public function test_holiday_blocks_scheduling_until_reopened(): void
    {
        $this->loginAs();

        $profile = $this->createProfile($this->makeCoach());

        $this->atTime('2027-01-09 02:00:00');

        $this->postJson(
            route('academy.operations.close'),
            [
                'organization_id' => $this->academy->id,
                'date' => '2027-01-10',
                'reason' => 'Public Holiday',
            ]
        )->assertRedirect();

        $this->postJson(
            route('academy.coaching.sessions.create'),
            $this->scheduleData($profile)
        )->assertStatus(409);

        $closure = DB::table(
            'academy_closures'
        )->first();

        $this->postJson(
            route('academy.operations.reopen', $closure->id),
            ['organization_id' => $this->academy->id]
        )->assertRedirect();

        $this->createSession($profile);
    }

    public function test_holiday_cannot_cancel_started_classes(): void
    {
        $this->setupTeaching();

        $this->atTime('2027-01-10 02:30:00');

        $this->postJson(
            route('academy.operations.close'),
            [
                'organization_id' => $this->academy->id,
                'date' => '2027-01-10',
                'reason' => 'Late closure request',
            ]
        )->assertStatus(409);

        $this->assertDatabaseCount(
            'academy_closures',
            0
        );
    }

    public function test_admin_reschedule_preserves_original_class(): void
    {
        [, , $original] = $this->setupTeaching();

        $this->loginAs('admin');
        $this->atTime('2027-01-09 02:00:00');

        $profile = AcademyCoachProfile::query()
            ->findOrFail($original->coach_profile_id);

        $data = $this->scheduleData($profile);

        $data['session_id'] = $original->id;
        $data['starts_at'] = '2027-01-11T10:00';
        $data['ends_at'] = '2027-01-11T11:00';
        $data['reason'] = 'Replacement class';

        $this->postJson(
            route('academy.operations.reschedule'),
            $data
        )->assertRedirect();

        $this->assertSame(
            'cancelled',
            $original->fresh()->status
        );

        $this->assertDatabaseCount(
            'academy_class_reschedules',
            1
        );

        $this->assertDatabaseCount(
            'academy_class_sessions',
            2
        );
    }

    public function test_failed_rescheduling_preserves_original_schedule(): void
    {
        [, , $original] = $this->setupTeaching();

        $this->atTime('2027-01-09 02:00:00');

        $profile = AcademyCoachProfile::query()
            ->findOrFail($original->coach_profile_id);

        $other = $this->scheduleData($profile);
        $other['starts_at'] = '2027-01-11T10:00';
        $other['ends_at'] = '2027-01-11T11:00';

        $this->postJson(
            route('academy.coaching.sessions.create'),
            $other
        )->assertRedirect();

        $this->postJson(
            route('academy.operations.reschedule'),
            array_merge($other, [
                'session_id' => $original->id,
                'reason' => 'Conflicting class',
            ])
        )->assertStatus(409);

        $this->assertSame(
            'scheduled',
            $original->fresh()->status
        );
    }

    public function test_coach_cannot_manage_closures(): void
    {
        [, $coach] = $this->setupTeaching();

        $this->asCoach($coach);

        $this->postJson(
            route('academy.operations.close'),
            [
                'organization_id' => $this->academy->id,
                'date' => '2027-01-10',
                'reason' => 'Unauthorized',
            ]
        )->assertForbidden();
    }

    private function paymentData(
        AcademyClassSession $session
    ): array {
        return [
            'organization_id' => $this->academy->id,
            'coach_profile_id' => $session->coach_profile_id,
            'month' => '2027-01',
            'currency' => $session->currency,
            'paid_on' => '2027-01-10',
            'payment_reference' => 'TEST-TRANSFER-1',
        ];
    }

    private function approveTeaching(): array
    {
        [, $coach, $session] = $this->setupTeaching();

        $this->asCoach($coach);

        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)
            ->assertRedirect();

        $this->loginAs();

        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)
            ->assertRedirect();

        return [$coach, $session];
    }

    public function test_owner_can_generate_approved_payroll_obligation(): void
    {
        [$coach, $session] = $this->approveTeaching();

        $this->postJson(
            route('academy.operations.settle'),
            $this->paymentData($session)
        )->assertRedirect();

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'organization_id' => $this->academy->id,
                'recipient_user_id' => $coach->id,
                'category' => 'payroll',
                'currency' => $session->currency,
                'total_minor' => 5000,
                'status' => 'issued',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payroll_obligation_items',
            [
                'organization_id' => $this->academy->id,
                'class_session_id' => $session->id,
                'amount_minor' => 5000,
            ]
        );

        $this->assertDatabaseCount(
            'academy_payroll_settlements', 0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );

        $this->get(
            route('academy.operations.payroll', [
                'month' => '2027-01',
            ])
        )->assertOk()
            ->assertViewHas(
                'unpaid',
                fn ($items) => $items->isEmpty()
            );
    }

    public function test_duplicate_payroll_obligation_is_rejected(): void
    {
        [, $session] = $this->approveTeaching();

        $data = $this->paymentData($session);

        $this->postJson(
            route('academy.operations.settle'),
            $data
        )->assertRedirect();

        $this->postJson(
            route('academy.operations.settle'),
            $data
        )->assertStatus(409);

        $this->assertDatabaseCount(
            'academy_payroll_obligation_items', 1
        );

        $this->assertDatabaseCount(
            'academy_outgoing_obligations', 1
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );
    }

    public function test_unapproved_teaching_cannot_be_paid(): void
    {
        [, , $session] = $this->setupTeaching();

        $this->atTime('2027-01-10 03:30:00');

        $this->postJson(
            route('academy.operations.settle'),
            $this->paymentData($session)
        )->assertStatus(409);
    }

    public function test_admin_cannot_read_or_settle_payroll(): void
    {
        [, $session] = $this->approveTeaching();

        $this->loginAs('admin');

        $this->getJson(
            route('academy.operations.payroll')
        )->assertForbidden();

        $this->postJson(
            route('academy.operations.settle'),
            $this->paymentData($session)
        )->assertForbidden();
    }

    public function test_coach_payment_history_is_private(): void
    {
        [$coach, $session] = $this->approveTeaching();

        $this->seedLegacyPayrollSettlement($session);

        $this->asCoach($coach);

        $this->get(
            route('academy.operations.payroll', [
                'month' => '2027-01',
            ])
        )->assertOk()
            ->assertViewHas(
                'history',
                fn ($history) => $history->total() === 1
            );

        $this->asCoach($this->makeCoach());

        $this->get(
            route('academy.operations.payroll', [
                'month' => '2027-01',
            ])
        )->assertOk()
            ->assertViewHas(
                'history',
                fn ($history) => $history->total() === 0
            );
    }

    public function test_student_history_is_tenant_scoped(): void
    {
        $this->loginAs();

        $external = $this->externalAcademy();

        $student = new Student;

        $student->forceFill([
            'organization_id' => $external->id,
            'student_code' => 'EXT-HISTORY-001',
            'name' => 'External Student',
            'belt_rank' => 'white',
            'status' => 'active',
            'joined_at' => '2026-12-01',
        ])->saveOrFail();

        $this->get(
            route('academy.operations.history', $student->id)
        )->assertNotFound();
    }

    public function test_admin_can_keep_selected_class_on_closure_date(): void
    {
        $this->loginAs();

        $first = $this->createProfile($this->makeCoach());
        $second = $this->createProfile($this->makeCoach());

        $retained = $this->createSession($first);
        $cancelled = $this->createSession($second);

        $this->loginAs('admin');
        $this->atTime('2027-01-09 02:00:00');

        $this->postJson(
            route('academy.operations.close'),
            [
                'organization_id' => $this->academy->id,
                'date' => '2027-01-10',
                'reason' => 'Partial public holiday closure',
                'keep_session_ids' => [$retained->id],
            ]
        )->assertRedirect();

        $this->assertSame(
            'scheduled',
            $retained->fresh()->status
        );

        $this->assertSame(
            'cancelled',
            $cancelled->fresh()->status
        );

        $this->assertDatabaseHas('academy_closures', [
            'organization_id' => $this->academy->id,
            'closure_date' => '2027-01-10',
            'is_active' => true,
        ]);
    }

    public function test_admin_can_add_class_during_active_closure(): void
    {
        $this->loginAs();

        $profile = $this->createProfile($this->makeCoach());

        $this->loginAs('admin');
        $this->atTime('2027-01-09 02:00:00');

        $this->postJson(
            route('academy.operations.close'),
            [
                'organization_id' => $this->academy->id,
                'date' => '2027-01-10',
                'reason' => 'Public Holiday',
            ]
        )->assertRedirect();

        $data = $this->scheduleData($profile);

        $this->postJson(
            route('academy.coaching.sessions.create'),
            $data
        )->assertStatus(409);

        $this->postJson(
            route('academy.operations.exception'),
            array_merge($data, [
                'exception_reason' => 'Special holiday training',
            ])
        )->assertRedirect();

        $this->assertDatabaseHas('academy_class_sessions', [
            'organization_id' => $this->academy->id,
            'coach_profile_id' => $profile->id,
            'status' => 'scheduled',
        ]);

        $this->assertDatabaseHas('academy_closures', [
            'organization_id' => $this->academy->id,
            'closure_date' => '2027-01-10',
            'is_active' => true,
        ]);
    }

    public function test_exception_requires_reason(): void
    {
        $this->loginAs();

        $profile = $this->createProfile($this->makeCoach());

        $this->postJson(
            route('academy.operations.exception'),
            $this->scheduleData($profile)
        )->assertUnprocessable();

        $this->assertDatabaseCount('academy_class_sessions', 0);
    }

    public function test_exception_cannot_be_used_on_normal_open_date(): void
    {
        $this->loginAs();

        $profile = $this->createProfile($this->makeCoach());

        $this->atTime('2027-01-09 02:00:00');

        $this->postJson(
            route('academy.operations.exception'),
            array_merge($this->scheduleData($profile), [
                'exception_reason' => 'Not a closure date',
            ])
        )->assertUnprocessable();

        $this->assertDatabaseCount('academy_class_sessions', 0);
    }

    public function test_coach_cannot_create_holiday_exception(): void
    {
        $this->loginAs();

        $coach = $this->makeCoach();
        $profile = $this->createProfile($coach);

        $this->atTime('2027-01-09 02:00:00');

        $this->postJson(
            route('academy.operations.close'),
            [
                'organization_id' => $this->academy->id,
                'date' => '2027-01-10',
                'reason' => 'Public Holiday',
            ]
        )->assertRedirect();

        $this->asCoach($coach);

        $this->postJson(
            route('academy.operations.exception'),
            array_merge($this->scheduleData($profile), [
                'exception_reason' => 'Unauthorized exception',
            ])
        )->assertForbidden();
    }

    public function test_invalid_retained_class_rolls_back_closure(): void
    {
        $this->loginAs();

        $profile = $this->createProfile($this->makeCoach());
        $session = $this->createSession($profile);

        $this->atTime('2027-01-09 02:00:00');

        $this->postJson(
            route('academy.operations.close'),
            [
                'organization_id' => $this->academy->id,
                'date' => '2027-01-10',
                'reason' => 'Public Holiday',
                'keep_session_ids' => [999999999],
            ]
        )->assertUnprocessable();

        $this->assertSame(
            'scheduled',
            $session->fresh()->status
        );

        $this->assertDatabaseCount('academy_closures', 0);
    }

    public function test_holiday_exception_cannot_use_external_context(): void
    {
        $this->loginAs();

        $profile = $this->createProfile($this->makeCoach());
        $external = $this->externalAcademy();

        $this->loginAs('admin');

        $this->postJson(
            route('academy.operations.exception'),
            array_merge($this->scheduleData($profile), [
                'organization_id' => $external->id,
                'exception_reason' => 'Forged organization',
            ])
        )->assertForbidden();

        $this->assertDatabaseCount('academy_class_sessions', 0);
    }

    public function test_holiday_exception_remains_feature_locked(): void
    {
        $this->loginAs();

        $profile = $this->createProfile($this->makeCoach());

        config(['organization.authorization_enabled' => false]);

        $this->postJson(
            route('academy.operations.exception'),
            array_merge($this->scheduleData($profile), [
                'exception_reason' => 'Disabled feature',
            ])
        )->assertNotFound();
    }

    public function test_dashboard_counts_only_local_active_students(): void
    {
        $this->loginAs();

        $external = $this->externalAcademy();

        foreach ([
            [$this->academy, 'LOCAL-DASH-1', 'active'],
            [$this->academy, 'LOCAL-DASH-2', 'withdrawn'],
            [$external, 'EXT-DASH-1', 'active'],
        ] as [$academy, $code, $status]) {

            $student = new Student;

            $student->forceFill([
                'organization_id' => $academy->id,
                'student_code' => $code,
                'name' => $code,
                'belt_rank' => 'white',
                'status' => $status,
                'joined_at' => now()->toDateString(),
            ])->saveOrFail();
        }

        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertViewHas(
                'dashboardMetrics',
                fn ($metrics) => $metrics['students'] === 1
                    && $metrics['earnings'] === null
            );
    }

    public function test_admin_dashboard_does_not_display_earnings(): void
    {
        $this->approveTeaching();

        $this->loginAs('admin');

        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertViewHas(
                'dashboardMetrics',
                fn ($metrics) => $metrics['role'] === 'admin'
                    && $metrics['earnings'] === null
            )
            ->assertDontSee('My Monthly Earnings');
    }

    public function test_coach_dashboard_shows_only_own_approved_earnings(): void
    {
        [$coach, $session] = $this->approveTeaching();

        $this->asCoach($coach);

        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertViewHas(
                'dashboardMetrics',
                fn ($metrics) => $metrics['role'] === 'coach'
                    && $metrics['earnings'] === 'MYR 50.00'
            );

        $other = $this->makeCoach();

        $this->asCoach($other);

        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertViewHas(
                'dashboardMetrics',
                fn ($metrics) => $metrics['earnings'] === 'MYR 0.00'
            );
    }

    public function test_academy_modules_reuse_management_layout(): void
    {
        $this->loginAs();

        foreach ([
            'academy.coaching.index',
            'academy.attendance.index',
            'academy.teaching.index',
            'academy.operations.schedule',
            'academy.operations.payroll',
        ] as $route) {

            $this->get(route($route))
                ->assertOk()
                ->assertSee('management-shell', false)
                ->assertSee('management-sidebar', false);
        }
    }

    public function test_operations_remain_feature_locked(): void
    {
        $this->loginAs();

        config([
            'organization.authorization_enabled' => false,
        ]);

        $this->get(
            route('academy.operations.schedule')
        )->assertNotFound();
    }

    public function test_bank_account_scope_and_password(): void
    {
        $actor = $this->loginAs('coach');
        $data = ['organization_id' => $this->academy->id, 'operation' => 'create', 'bank_name' => 'Test Bank', 'account_holder' => 'Synthetic Holder', 'account_number' => '000123456789', 'password' => 'password'];
        $this->post(route('bank.accounts.change', 'academy'), $data)->assertForbidden();
        $this->post(route('bank.accounts.change', 'personal'), array_replace($data, ['password' => 'incorrect']))->assertForbidden();
        $this->post(route('bank.accounts.change', 'personal'), $data)->assertRedirect(route('bank.accounts.show', 'personal'));
        $account = ReceivingBankAccount::query()->sole();
        $this->assertEquals($actor->id, $account->recipient_user_id);
        $this->assertEquals('000123456789', $account->account_number);
        $this->assertNotEquals('000123456789', $account->getRawOriginal('account_number'));
        $this->get(route('bank.accounts.show', 'personal'))->assertOk()->assertDontSee('000123456789');
        $this->loginAs('coach');
        $this->post(route('bank.accounts.change', 'personal'), ['organization_id' => $this->academy->id, 'operation' => 'disable', 'account_id' => $account->id, 'password' => 'password'])->assertNotFound();
        $this->assertTrue($account->fresh()->is_active);
    }

    private function membershipPlanPayload(array $overrides = []): array
    {
        return array_merge([
            'organization_id' => $this->academy->id,
            'operation' => 'create_plan',
            'name' => 'HTTP Membership Plan',
            'billing_mode' => 'calendar',
            'monthly_fee' => '130.00',
            'registration_fee' => '50.00',
        ], $overrides);
    }

    private function membershipFinanceStudent(
        ?Organization $academy = null
    ): int {
        $academy ??= $this->academy;

        $student = new Student;

        $student->forceFill([
            'organization_id' => $academy->id,
            'student_code' => 'FIN-'.Str::upper(Str::random(12)),
            'name' => 'Membership HTTP Student',
            'belt_rank' => 'white',
            'status' => 'active',
            'joined_at' => '2026-12-28',
        ])->saveOrFail();

        return (int) $student->id;
    }

    public function test_owner_can_open_membership_workspace(): void
    {
        $this->loginAs('owner');

        $response = $this->get(
            route('academy.memberships.index')
        );

        $response->assertOk()
            ->assertSee('Membership Plans')
            ->assertSee('Enroll Student')
            ->assertSee('Student Memberships')
            ->assertSee('Invoices')
            ->assertSee('No memberships yet.');

        $this->assertStringContainsString(
            'no-store',
            (string) $response->headers->get('Cache-Control')
        );
    }

    public function test_owner_can_create_membership_plan_with_audit(): void
    {
        $actor = $this->loginAs('owner');

        $this->post(
            route('academy.memberships.change'),
            $this->membershipPlanPayload()
        )->assertRedirect(
            route('academy.memberships.index')
        )->assertSessionHasNoErrors();

        $this->assertDatabaseHas(
            'academy_membership_plans',
            [
                'organization_id' => $this->academy->id,
                'name' => 'HTTP Membership Plan',
                'monthly_fee_minor' => 13000,
                'registration_fee_minor' => 5000,
                'created_by' => $actor->id,
            ]
        );

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->academy->id,
            'actor_id' => $actor->id,
            'module' => 'membership_finance',
            'action' => 'plan_created',
        ]);
    }

    public function test_admin_cannot_access_membership_finance(): void
    {
        $this->loginAs('admin');

        $this->get(
            route('academy.memberships.index')
        )->assertForbidden();

        $this->post(
            route('academy.memberships.change'),
            $this->membershipPlanPayload()
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_membership_plans',
            0
        );
    }

    public function test_coach_cannot_access_membership_finance(): void
    {
        $this->loginAs('coach');

        $this->get(
            route('academy.memberships.index')
        )->assertForbidden();

        $this->post(
            route('academy.memberships.change'),
            $this->membershipPlanPayload()
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_membership_plans',
            0
        );
    }

    public function test_membership_finance_rejects_external_context(): void
    {
        $this->loginAs('owner');

        $external = $this->externalAcademy();

        $this->post(
            route('academy.memberships.change'),
            $this->membershipPlanPayload([
                'organization_id' => $external->id,
            ])
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_membership_plans',
            0
        );
    }

    public function test_membership_page_does_not_expose_external_plans(): void
    {
        $actor = $this->loginAs('owner');

        $external = $this->externalAcademy();

        app(AcademyMembershipLifecycleService::class)
            ->createPlan(
                $external->id,
                $actor->id,
                'PRIVATE-EXTERNAL-FINANCE-PLAN',
                'calendar',
                '900.00',
                '500.00'
            );

        $this->get(
            route('academy.memberships.index')
        )->assertOk()
            ->assertDontSee('PRIVATE-EXTERNAL-FINANCE-PLAN');
    }

    public function test_owner_cannot_disable_external_membership_plan(): void
    {
        $actor = $this->loginAs('owner');

        $external = $this->externalAcademy();

        $planId = app(
            AcademyMembershipLifecycleService::class
        )->createPlan(
            $external->id,
            $actor->id,
            'External Plan',
            'rolling',
            '130.00',
            '50.00'
        );

        $this->post(
            route('academy.memberships.change'),
            [
                'organization_id' => $this->academy->id,
                'operation' => 'disable_plan',
                'plan_id' => $planId,
            ]
        )->assertNotFound();

        $this->assertDatabaseHas(
            'academy_membership_plans',
            [
                'id' => $planId,
                'organization_id' => $external->id,
                'is_active' => true,
            ]
        );
    }

    public function test_invalid_membership_amount_creates_no_plan_or_audit(): void
    {
        $this->loginAs('owner');

        $this->post(
            route('academy.memberships.change'),
            $this->membershipPlanPayload([
                'monthly_fee' => '-130.00',
            ])
        )->assertSessionHasErrors('monthly_fee');

        $this->assertDatabaseCount(
            'academy_membership_plans',
            0
        );

        $this->assertDatabaseMissing('audit_logs', [
            'module' => 'membership_finance',
            'action' => 'plan_created',
        ]);
    }

    public function test_owner_can_enroll_pause_and_resume_with_audit(): void
    {
        $actor = $this->loginAs('owner');

        $this->travelTo(
            Carbon::parse(
                '2026-12-28 12:00:00',
                'Asia/Kuala_Lumpur'
            )
        );

        try {
            $studentId = $this->membershipFinanceStudent();

            $this->post(
                route('academy.memberships.change'),
                $this->membershipPlanPayload()
            )->assertSessionHasNoErrors();

            $planId = DB::table('academy_membership_plans')
                ->where('organization_id', $this->academy->id)
                ->value('id');

            $this->post(
                route('academy.memberships.change'),
                [
                    'organization_id' => $this->academy->id,
                    'operation' => 'enroll',
                    'student_id' => $studentId,
                    'plan_id' => $planId,
                    'due_days' => 7,
                ]
            )->assertSessionHasNoErrors();

            $membershipId = DB::table(
                'academy_student_memberships'
            )->where(
                'organization_id',
                $this->academy->id
            )->where('student_id', $studentId)->value('id');

            $this->assertNotNull($membershipId);

            $this->assertDatabaseHas('academy_invoices', [
                'organization_id' => $this->academy->id,
                'membership_id' => $membershipId,
                'total_minor' => 5000,
            ]);

            $this->post(
                route('academy.memberships.change'),
                [
                    'organization_id' => $this->academy->id,
                    'operation' => 'pause',
                    'membership_id' => $membershipId,
                ]
            )->assertSessionHasNoErrors();

            $this->assertDatabaseHas(
                'academy_student_memberships',
                [
                    'id' => $membershipId,
                    'status' => 'paused',
                    'next_billing_on' => null,
                ]
            );

            $this->travelTo(
                Carbon::parse(
                    '2027-02-15 12:00:00',
                    'Asia/Kuala_Lumpur'
                )
            );

            $this->post(
                route('academy.memberships.change'),
                [
                    'organization_id' => $this->academy->id,
                    'operation' => 'resume',
                    'membership_id' => $membershipId,
                    'due_days' => 7,
                ]
            )->assertSessionHasNoErrors();

            $this->assertDatabaseHas(
                'academy_student_memberships',
                [
                    'id' => $membershipId,
                    'status' => 'active',
                    'next_billing_on' => '2027-03-01',
                ]
            );

            $this->assertDatabaseHas('academy_invoices', [
                'organization_id' => $this->academy->id,
                'membership_id' => $membershipId,
                'total_minor' => 13000,
                'period_start' => '2027-02-15',
            ]);

            foreach (['enrolled', 'paused', 'resumed'] as $action) {
                $this->assertDatabaseHas('audit_logs', [
                    'organization_id' => $this->academy->id,
                    'actor_id' => $actor->id,
                    'module' => 'membership_finance',
                    'action' => $action,
                ]);
            }

            $this->get(
                route('academy.memberships.index')
            )->assertOk()
                ->assertSee('Membership HTTP Student')
                ->assertSee('180.00')
                ->assertSee('50.00');
        } finally {
            $this->travelBack();
        }
    }

    public function test_membership_routes_remain_feature_locked(): void
    {
        $this->loginAs('owner');

        config([
            'organization.authorization_enabled' => false,
        ]);

        $response = $this->get(
            route('academy.memberships.index')
        );

        $this->assertContains(
            $response->getStatusCode(),
            [403, 404]
        );
    }

    public function test_membership_write_rolls_back_when_audit_fails(): void
    {
        $this->loginAs('owner');

        config([
            'audit.modules.membership_finance.actions' => [],
        ]);

        $this->post(
            route('academy.memberships.change'),
            $this->membershipPlanPayload()
        )->assertSessionHasErrors('membership');

        $this->assertDatabaseCount(
            'academy_membership_plans',
            0
        );

        $this->assertDatabaseMissing('audit_logs', [
            'module' => 'membership_finance',
            'action' => 'plan_created',
        ]);
    }

    public function test_membership_enrollment_rolls_back_when_audit_fails(): void
    {
        $actor = $this->loginAs('owner');

        $studentId = $this->membershipFinanceStudent();

        $planId = app(
            AcademyMembershipLifecycleService::class
        )->createPlan(
            $this->academy->id,
            $actor->id,
            'Audit Rollback Plan',
            'calendar',
            '130.00',
            '50.00'
        );

        config([
            'audit.modules.membership_finance.actions' => [],
        ]);

        $this->post(
            route('academy.memberships.change'),
            [
                'organization_id' => $this->academy->id,
                'operation' => 'enroll',
                'student_id' => $studentId,
                'plan_id' => $planId,
                'due_days' => 7,
            ]
        )->assertSessionHasErrors('membership');

        $this->assertDatabaseCount(
            'academy_student_memberships',
            0
        );

        $this->assertDatabaseCount(
            'academy_invoices',
            0
        );

        $this->assertDatabaseCount(
            'academy_invoice_items',
            0
        );
    }

    private function receiptFixture(
        int $amount = 2000,
        bool $selfPayment = false
    ): array {
        $owner = $this->loginAs('owner');

        $payer = $selfPayment
            ? $owner
            : User::factory()->create();

        $studentId = $this->membershipFinanceStudent();

        $lifecycle = app(
            AcademyMembershipLifecycleService::class
        );

        $planId = $lifecycle->createPlan(
            $this->academy->id,
            $owner->id,
            'Receipt Acceptance Plan',
            'rolling',
            '130.00',
            '50.00'
        );

        $today = CarbonImmutable::now(
            $this->academy->timezone
        )->toDateString();

        $membershipId = $lifecycle->enroll(
            $this->academy->id,
            $studentId,
            $planId,
            $owner->id,
            $today,
            7
        );

        $invoiceId = DB::table('academy_invoices')
            ->where('organization_id', $this->academy->id)
            ->where('membership_id', $membershipId)
            ->value('id');

        $bank = new ReceivingBankAccount;

        $bank->forceFill([
            'organization_id' => $this->academy->id,
            'recipient_user_id' => null,
            'bank_name' => 'Testing Bank',
            'account_holder' => 'Testing Academy',
            'account_number' => '123456789012',
            'account_last_four' => '9012',
            'created_by' => $owner->id,
            'is_active' => true,
            'is_default' => true,
        ])->saveOrFail();

        Storage::fake('local');

        $storedProof = app(
            AcademyPaymentProofStorage::class
        )->store(
            (int) $this->academy->id,
            UploadedFile::fake()->image(
                'operations-receipt.png'
            )
        );

        $this->assertArrayHasKey(
            'proof_path',
            $storedProof
        );

        $this->assertArrayHasKey(
            'proof_sha256',
            $storedProof
        );

        $disk = Storage::disk('local');

        $this->assertTrue(
            $disk->exists($storedProof['proof_path'])
        );

        $this->assertSame(
            $storedProof['proof_sha256'],
            hash(
                'sha256',
                $disk->get($storedProof['proof_path'])
            )
        );

        app(
            AcademyPaymentProofStorage::class
        )->verify(
            (int) $this->academy->id,
            $storedProof['proof_path'],
            $storedProof['proof_sha256']
        );

        $submission = new AcademyPaymentSubmission;

        $submission->forceFill([
            'organization_id' => $this->academy->id,
            'invoice_id' => $invoiceId,
            'amount_minor' => $amount,
            'currency' => $this->academy->currency,
            'transferred_on' => $today,
            'transfer_reference' => 'TEST-'.Str::random(16),
            'proof_path' => $storedProof['proof_path'],
            'proof_sha256' => $storedProof['proof_sha256'],
            'status' => 'pending',
            'submitted_by' => $payer->id,
            'recipient_user_id' => $owner->id,
            'receiving_bank_account_id' => $bank->id,
            'bank_account_snapshot' => [
                'bank_name' => 'Testing Bank',
                'account_holder' => 'Testing Academy',
                'account_number' => '123456789012',
            ],
        ])->saveOrFail();

        return [
            $owner,
            $payer,
            $studentId,
            (int) $invoiceId,
            (int) $submission->id,
            $today,
        ];
    }

    private function registerReceiptAcceptanceRoutes(): void
    {
        Route::middleware([
            'web',
            'auth',
            EnsureAcademySettingsEnabled::class,
        ])->post(
            '/__tests/payment-receipt/confirm',
            function (Request $request) {
                try {
                    $paymentId = app(
                        AcademyPaymentReceiptService::class
                    )->confirm(
                        $request,
                        (int) $request->input('organization_id'),
                        (int) $request->input('submission_id'),
                        (int) $request->input('actual_amount'),
                        $request->input('received_on'),
                        $request->input('bank_reference'),
                        receiptVerified: $request->boolean('receipt_verified')
                    );

                    return response()->json([
                        'payment_id' => $paymentId,
                    ]);
                } catch (\DomainException|\InvalidArgumentException $e) {
                    return response()->json([
                        'message' => $e->getMessage(),
                    ], 422);
                }
            }
        );

        Route::middleware([
            'web',
            'auth',
            EnsureAcademySettingsEnabled::class,
        ])->post(
            '/__tests/payment-receipt/issue',
            function (Request $request) {
                try {
                    app(
                        AcademyPaymentReceiptService::class
                    )->reportIssue(
                        $request,
                        (int) $request->input('organization_id'),
                        (int) $request->input('submission_id'),
                        $request->input('issue_code'),
                        $request->input('remarks'),
                        $request->input('actual_amount')
                    );

                    return response()->json(['saved' => true]);
                } catch (\DomainException|\InvalidArgumentException $e) {
                    return response()->json([
                        'message' => $e->getMessage(),
                    ], 422);
                }
            }
        );
    }

    private function receiptPayload(
        array $fixture,
        int $amount = 2000,
        array $overrides = []
    ): array {
        return array_merge([
            'organization_id' => $this->academy->id,
            'submission_id' => $fixture[4],
            'actual_amount' => $amount,
            'received_on' => $fixture[5],
            'bank_reference' => 'BANK-'.Str::random(16),
            'receipt_verified' => true,
        ], $overrides);
    }

    public function test_receipt_confirmation_creates_partial_payment(): void
    {
        $fixture = $this->receiptFixture();

        $this->registerReceiptAcceptanceRoutes();

        $this->postJson(
            '/__tests/payment-receipt/confirm',
            $this->receiptPayload($fixture)
        )->assertOk();

        $this->assertDatabaseHas('academy_payment_submissions', [
            'id' => $fixture[4],
            'status' => 'confirmed',
            'actual_received_minor' => 2000,
            'reviewed_by' => $fixture[0]->id,
        ]);

        $this->assertDatabaseHas('academy_invoices', [
            'id' => $fixture[3],
            'status' => 'partial',
        ]);

        $this->assertDatabaseHas('academy_payments', [
            'organization_id' => $this->academy->id,
            'submission_id' => $fixture[4],
            'amount_minor' => 2000,
            'confirmed_by' => $fixture[0]->id,
        ]);

        $this->assertDatabaseHas('academy_payment_allocations', [
            'organization_id' => $this->academy->id,
            'invoice_id' => $fixture[3],
            'amount_minor' => 2000,
        ]);

        $this->assertDatabaseHas('academy_payment_receipt_events', [
            'submission_id' => $fixture[4],
            'event_type' => 'receipt_confirmed',
            'previous_status' => 'pending',
            'new_status' => 'confirmed',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->academy->id,
            'actor_id' => $fixture[0]->id,
            'module' => 'payment_receipts',
            'action' => 'receipt_confirmed',
        ]);

        $balances = app(
            AcademyMembershipLifecycleService::class
        )->balances(
            $this->academy->id,
            $fixture[2],
            $fixture[5]
        );

        $this->assertSame(
            16000,
            $balances[$this->academy->currency]['outstanding_minor']
        );
    }

    public function test_receipt_full_payment_marks_invoice_paid(): void
    {
        $fixture = $this->receiptFixture(18000);

        $this->registerReceiptAcceptanceRoutes();

        $this->postJson(
            '/__tests/payment-receipt/confirm',
            $this->receiptPayload($fixture, 18000)
        )->assertOk();

        $this->assertDatabaseHas('academy_invoices', [
            'id' => $fixture[3],
            'status' => 'paid',
        ]);

        $this->assertDatabaseCount('academy_payments', 1);
        $this->assertDatabaseCount('academy_payment_allocations', 1);
    }

    public function test_receipt_cannot_be_confirmed_twice(): void
    {
        $fixture = $this->receiptFixture();

        $this->registerReceiptAcceptanceRoutes();

        $payload = $this->receiptPayload($fixture);

        $this->postJson(
            '/__tests/payment-receipt/confirm',
            $payload
        )->assertOk();

        $this->postJson(
            '/__tests/payment-receipt/confirm',
            $payload
        )->assertUnprocessable()
            ->assertJsonPath('message', 'This payment submission has already been reviewed.');

        $this->assertDatabaseCount('academy_payments', 1);
        $this->assertDatabaseCount('academy_payment_allocations', 1);
        $this->assertDatabaseCount('academy_payment_receipt_events', 1);
    }

    public function test_receipt_payer_cannot_confirm_own_payment(): void
    {
        $fixture = $this->receiptFixture(2000, true);

        $this->registerReceiptAcceptanceRoutes();

        $this->postJson(
            '/__tests/payment-receipt/confirm',
            $this->receiptPayload($fixture)
        )->assertForbidden();

        $this->assertDatabaseCount('academy_payments', 0);
        $this->assertDatabaseCount('academy_payment_receipt_events', 0);
    }

    public function test_receipt_requires_designated_recipient(): void
    {
        $fixture = $this->receiptFixture();

        $this->registerReceiptAcceptanceRoutes();

        DB::table('academy_payment_submissions')
            ->where('id', $fixture[4])
            ->update([
                'recipient_user_id' => $fixture[1]->id,
            ]);

        $this->postJson(
            '/__tests/payment-receipt/confirm',
            $this->receiptPayload($fixture)
        )->assertForbidden();

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_receipt_rejects_external_organization_context(): void
    {
        $fixture = $this->receiptFixture();

        $this->registerReceiptAcceptanceRoutes();

        $external = $this->externalAcademy();

        $this->postJson(
            '/__tests/payment-receipt/confirm',
            $this->receiptPayload($fixture, 2000, [
                'organization_id' => $external->id,
            ])
        )->assertForbidden();

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_receipt_rejects_external_bank_account(): void
    {
        $fixture = $this->receiptFixture();

        $this->registerReceiptAcceptanceRoutes();

        $external = $this->externalAcademy();

        $bank = new ReceivingBankAccount;

        $bank->forceFill([
            'organization_id' => $external->id,
            'recipient_user_id' => null,
            'bank_name' => 'External Bank',
            'account_holder' => 'External Academy',
            'account_number' => '987654321098',
            'account_last_four' => '1098',
            'created_by' => $fixture[0]->id,
            'is_active' => true,
            'is_default' => true,
        ])->saveOrFail();

        DB::table('academy_payment_submissions')
            ->where('id', $fixture[4])
            ->update([
                'receiving_bank_account_id' => $bank->id,
            ]);

        $this->postJson(
            '/__tests/payment-receipt/confirm',
            $this->receiptPayload($fixture)
        )->assertUnprocessable()
            ->assertJsonPath('message', 'Invalid academy receiving account.');

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_receipt_amount_mismatch_requires_dispute(): void
    {
        $fixture = $this->receiptFixture();

        $this->registerReceiptAcceptanceRoutes();

        $this->postJson(
            '/__tests/payment-receipt/confirm',
            $this->receiptPayload($fixture, 1000)
        )->assertUnprocessable()
            ->assertJsonPath('message', 'Received amount differs from submitted amount. Report an issue first.');

        $this->assertDatabaseHas('academy_payment_submissions', [
            'id' => $fixture[4],
            'status' => 'pending',
        ]);

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_receipt_overpayment_is_not_allocated(): void
    {
        $fixture = $this->receiptFixture(20000);

        $this->registerReceiptAcceptanceRoutes();

        $this->postJson(
            '/__tests/payment-receipt/confirm',
            $this->receiptPayload($fixture, 20000)
        )->assertUnprocessable()
            ->assertJsonPath('message', 'Payment exceeds the outstanding invoice balance.');

        $this->assertDatabaseCount('academy_payments', 0);
        $this->assertDatabaseCount('academy_payment_allocations', 0);
    }

    public function test_receipt_dispute_preserves_debt_and_history(): void
    {
        $fixture = $this->receiptFixture();

        $this->registerReceiptAcceptanceRoutes();

        $this->postJson(
            '/__tests/payment-receipt/issue',
            $this->receiptPayload($fixture, 0, [
                'issue_code' => 'not_received',
                'remarks' => 'Bank transfer not received.',
            ])
        )->assertOk();

        $this->assertDatabaseHas('academy_payment_submissions', [
            'id' => $fixture[4],
            'status' => 'disputed',
            'issue_code' => 'not_received',
            'actual_received_minor' => 0,
        ]);

        $this->assertDatabaseHas('academy_payment_receipt_events', [
            'submission_id' => $fixture[4],
            'event_type' => 'issue_reported',
            'new_status' => 'disputed',
        ]);

        $this->assertDatabaseHas('academy_invoices', [
            'id' => $fixture[3],
            'status' => 'issued',
            'total_minor' => 18000,
        ]);

        $this->assertDatabaseCount('academy_payments', 0);
        $this->assertDatabaseCount('academy_payment_allocations', 0);

        $this->postJson(
            '/__tests/payment-receipt/confirm',
            $this->receiptPayload($fixture)
        )->assertUnprocessable()
            ->assertJsonPath('message', 'This payment submission has already been reviewed.');
    }

    public function test_receipt_audit_failure_rolls_back_entire_payment(): void
    {
        $fixture = $this->receiptFixture();

        $this->registerReceiptAcceptanceRoutes();

        config([
            'audit.modules.payment_receipts.actions' => [],
        ]);

        $this->postJson(
            '/__tests/payment-receipt/confirm',
            $this->receiptPayload($fixture)
        )->assertUnprocessable()
            ->assertJsonMissing([
                'message' => 'Actual bank receipt must be verified.',
            ])
            ->assertJsonMissing([
                'message' => 'Payment proof is unavailable.',
            ])
            ->assertJsonMissing([
                'message' => 'Payment proof integrity check failed.',
            ]);

        $this->assertDatabaseCount('academy_payments', 0);
        $this->assertDatabaseCount('academy_payment_allocations', 0);
        $this->assertDatabaseCount('academy_payment_receipt_events', 0);

        $this->assertDatabaseHas('academy_payment_submissions', [
            'id' => $fixture[4],
            'status' => 'pending',
            'reviewed_by' => null,
        ]);

        $this->assertDatabaseHas('academy_invoices', [
            'id' => $fixture[3],
            'status' => 'issued',
        ]);
    }

    public function test_payroll_generation_rejects_external_organization(): void
    {
        [, $session] = $this->approveTeaching();

        $data = $this->paymentData($session);

        $data['organization_id'] = $this->externalAcademy()->id;

        $this->postJson(
            route('academy.operations.settle'),
            $data
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_outgoing_obligations', 0
        );
    }

    public function test_payroll_generation_rejects_wrong_currency(): void
    {
        [, $session] = $this->approveTeaching();

        $data = $this->paymentData($session);

        $data['currency'] = $session->currency === 'USD'
            ? 'EUR'
            : 'USD';

        $this->postJson(
            route('academy.operations.settle'),
            $data
        )->assertStatus(409);

        $this->assertDatabaseCount(
            'academy_outgoing_obligations', 0
        );
    }

    public function test_coach_cannot_generate_payroll_obligation(): void
    {
        [$coach, $session] = $this->approveTeaching();

        $this->asCoach($coach);

        $this->postJson(
            route('academy.operations.settle'),
            $this->paymentData($session)
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_outgoing_obligations', 0
        );
    }

    public function test_payroll_generation_does_not_require_payment_details(): void
    {
        [, $session] = $this->approveTeaching();

        $data = $this->paymentData($session);

        unset($data['paid_on'], $data['payment_reference']);

        $this->postJson(
            route('academy.operations.settle'),
            $data
        )->assertRedirect();

        $this->assertDatabaseCount(
            'academy_outgoing_obligations', 1
        );

        $this->assertDatabaseCount(
            'academy_outgoing_submissions', 0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );
    }

    private function seedLegacyPayrollSettlement(
        AcademyClassSession $session
    ): int {
        $data = $this->paymentData($session);

        $this->assertTrue(app()->environment('testing'));

        $this->assertSame(
            'sqlite',
            DB::connection()
                ->getDriverName()
        );

        $this->assertSame(
            ':memory:',
            DB::connection()
                ->getDatabaseName()
        );

        return DB::transaction(
            function () use ($session, $data) {
                $settlementId = DB::table(
                    'academy_payroll_settlements'
                )->insertGetId([
                    'organization_id' => $this->academy->id,
                    'coach_profile_id' => $session->coach_profile_id,
                    'period_month' => $data['month'],
                    'currency' => $session->currency,
                    'total_minor' => $session->rate_snapshot_minor,
                    'paid_on' => $data['paid_on'],
                    'payment_reference' => $data['payment_reference'],
                    'recorded_by' => auth()->id(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::table(
                    'academy_payroll_settlement_items'
                )->insert([
                    'organization_id' => $this->academy->id,
                    'settlement_id' => $settlementId,
                    'class_session_id' => $session->id,
                    'amount_minor' => $session->rate_snapshot_minor,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                return (int) $settlementId;
            }
        );
    }

    public function test_legacy_paid_class_cannot_generate_new_obligation(): void
    {
        [, $session] = $this->approveTeaching();

        $settlementId = $this->seedLegacyPayrollSettlement(
            $session
        );

        $this->postJson(
            route('academy.operations.settle'),
            $this->paymentData($session)
        )->assertStatus(409);

        $this->assertDatabaseCount(
            'academy_outgoing_obligations', 0
        );

        $this->assertDatabaseCount(
            'academy_payroll_obligation_items', 0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );

        $this->assertDatabaseHas(
            'academy_payroll_settlements',
            [
                'id' => $settlementId,
                'total_minor' => 5000,
            ]
        );

        $this->assertDatabaseHas(
            'academy_payroll_settlement_items',
            [
                'settlement_id' => $settlementId,
                'class_session_id' => $session->id,
                'amount_minor' => 5000,
            ]
        );
    }

    public function test_payroll_obligation_is_not_legacy_payment_history(): void
    {
        [$coach, $session] = $this->approveTeaching();

        $this->postJson(
            route('academy.operations.settle'),
            $this->paymentData($session)
        )->assertRedirect();

        $this->assertDatabaseCount(
            'academy_outgoing_obligations', 1
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );

        $this->assertDatabaseCount(
            'academy_payroll_settlements', 0
        );

        $this->asCoach($coach);

        $this->get(
            route('academy.operations.payroll', [
                'month' => '2027-01',
            ])
        )->assertOk()
            ->assertViewHas(
                'history',
                fn ($history) => $history->total() === 0
            );
    }

    public function test_payroll_overview_shows_generated_obligation(): void
    {
        [, $session] = $this->approveTeaching();

        $this->postJson(
            route('academy.operations.settle'),
            $this->paymentData($session)
        )->assertRedirect();

        $this->get(
            route('academy.operations.payroll', [
                'month' => '2027-01',
            ])
        )->assertOk()
            ->assertSee('Generated salary obligations')
            ->assertSee('Awaiting payment')
            ->assertViewHas(
                'payrollObligations',
                function ($overview) {
                    $item = $overview['items']->first();

                    return $overview['ready']
                        && $overview['items']->total() === 1
                        && $item->total_minor === 5000
                        && $item->confirmed_minor === 0
                        && $item->outstanding_minor === 5000;
                }
            );
    }

    public function test_payroll_overview_is_private_to_recipient(): void
    {
        [$coach, $session] = $this->approveTeaching();

        $this->postJson(
            route('academy.operations.settle'),
            $this->paymentData($session)
        )->assertRedirect();

        $number = DB::table(
            'academy_outgoing_obligations'
        )->value('obligation_number');

        $this->asCoach($coach);

        $this->get(
            route('academy.operations.payroll', [
                'month' => '2027-01',
            ])
        )->assertOk()
            ->assertSee($number)
            ->assertViewHas(
                'payrollObligations',
                fn ($overview) => $overview['items']->total() === 1
            );

        $this->asCoach($this->makeCoach());

        $this->get(
            route('academy.operations.payroll', [
                'month' => '2027-01',
            ])
        )->assertOk()
            ->assertDontSee($number)
            ->assertViewHas(
                'payrollObligations',
                fn ($overview) => $overview['items']->total() === 0
            );
    }

    public function test_payroll_overview_respects_selected_month(): void
    {
        [, $session] = $this->approveTeaching();

        $this->postJson(
            route('academy.operations.settle'),
            $this->paymentData($session)
        )->assertRedirect();

        $this->get(
            route('academy.operations.payroll', [
                'month' => '2027-02',
            ])
        )->assertOk()
            ->assertViewHas(
                'payrollObligations',
                fn ($overview) => $overview['items']->total() === 0
            );
    }

    public function test_payroll_overview_issued_obligation_is_not_paid(): void
    {
        [, $session] = $this->approveTeaching();

        $this->postJson(
            route('academy.operations.settle'),
            $this->paymentData($session)
        )->assertRedirect();

        // An issued obligation alone cannot become confirmed income
        // or confirmed outgoing payroll.
        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );

        $this->get(
            route('academy.operations.payroll', [
                'month' => '2027-01',
            ])
        )->assertOk()
            ->assertViewHas(
                'payrollObligations',
                fn ($overview) => $overview['items']->first()->confirmed_minor === 0
                    && $overview['items']->first()->outstanding_minor === 5000
            );
    }

    private function notificationFixture(
        User $user,
        Organization $academy,
        string $title,
        bool $read = false
    ): int {
        return DB::table('academy_notifications')->insertGetId([
            'organization_id' => $academy->id,
            'user_id' => $user->id,
            'module' => 'payments',
            'event_type' => 'payment_approved',
            'event_key' => 'test:'.Str::uuid(),
            'title' => $title,
            'message' => 'Notification acceptance fixture.',
            'read_at' => $read ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_notification_inbox_staff_roles(): void
    {
        foreach (['owner', 'admin', 'coach'] as $role) {
            $user = $this->loginAs($role);

            $title = 'Private notification '.$role;

            $this->notificationFixture(
                $user,
                $this->academy,
                $title
            );

            $this->get(route('academy.notifications.index'))
                ->assertOk()
                ->assertSee($title)
                ->assertViewHas('unread', 1);
        }
    }

    public function test_notification_inbox_recipient_and_tenant_isolation(): void
    {
        $owner = $this->loginAs();

        $coach = $this->makeCoach();

        $external = $this->externalAcademy();

        $this->assign($owner, $external, 'owner');

        $this->notificationFixture(
            $owner,
            $this->academy,
            'LOCAL OWNER NOTICE'
        );

        $otherRecipient = $this->notificationFixture(
            $coach,
            $this->academy,
            'PRIVATE COACH NOTICE'
        );

        $otherAcademy = $this->notificationFixture(
            $owner,
            $external,
            'EXTERNAL ACADEMY NOTICE'
        );

        $this->get(route('academy.notifications.index'))
            ->assertOk()
            ->assertSee('LOCAL OWNER NOTICE')
            ->assertDontSee('PRIVATE COACH NOTICE')
            ->assertDontSee('EXTERNAL ACADEMY NOTICE')
            ->assertViewHas('unread', 1);

        foreach ([$otherRecipient, $otherAcademy] as $id) {
            $this->post(route('academy.notifications.read', $id))
                ->assertNotFound();

            $this->assertDatabaseHas('academy_notifications', [
                'id' => $id,
                'read_at' => null,
            ]);
        }

        $this->post(route('academy.notifications.read-all'))
            ->assertRedirect(route('academy.notifications.index'));

        foreach ([$otherRecipient, $otherAcademy] as $id) {
            $this->assertDatabaseHas('academy_notifications', [
                'id' => $id,
                'read_at' => null,
            ]);
        }

        $this->get(route('academy.notifications.index'))
            ->assertOk()
            ->assertViewHas('unread', 0);
    }

    public function test_notification_inbox_mark_read_is_idempotent(): void
    {
        $owner = $this->loginAs();

        $id = $this->notificationFixture(
            $owner,
            $this->academy,
            'READ STATE NOTICE'
        );

        $this->post(route('academy.notifications.read', $id))
            ->assertRedirect(route('academy.notifications.index'));

        $readAt = DB::table('academy_notifications')
            ->where('id', $id)
            ->value('read_at');

        $this->assertNotNull($readAt);

        $this->travel(1)->minutes();

        $this->post(route('academy.notifications.read', $id))
            ->assertRedirect(route('academy.notifications.index'));

        $this->assertSame(
            $readAt,
            DB::table('academy_notifications')
                ->where('id', $id)
                ->value('read_at')
        );

        $this->get(route('academy.notifications.index'))
            ->assertOk()
            ->assertSee('READ STATE NOTICE')
            ->assertViewHas('unread', 0);

        $this->get(route('academy.notifications.index', [
            'filter' => 'unread',
        ]))->assertOk()
            ->assertDontSee('READ STATE NOTICE');

        $this->travelBack();
    }

    public function test_notification_inbox_pagination_and_unread_filter(): void
    {
        $owner = $this->loginAs();

        for ($i = 1; $i <= 25; $i++) {
            $this->notificationFixture(
                $owner,
                $this->academy,
                sprintf('NOTICE-%03d-END', $i)
            );
        }

        $this->notificationFixture(
            $owner,
            $this->academy,
            'ALREADY READ NOTICE',
            true
        );

        $this->get(route('academy.notifications.index', [
            'filter' => 'unread',
        ]))->assertOk()
            ->assertViewHas('unread', 25)
            ->assertViewHas('notifications', fn ($items) => $items->count() === 20
                && $items->total() === 25
            )
            ->assertSee('NOTICE-025-END')
            ->assertDontSee('NOTICE-001-END')
            ->assertDontSee('ALREADY READ NOTICE');

        $this->get(route('academy.notifications.index', [
            'filter' => 'unread',
            'page' => 2,
        ]))->assertOk()
            ->assertViewHas('notifications', fn ($items) => $items->count() === 5
            )
            ->assertSee('NOTICE-001-END')
            ->assertDontSee('NOTICE-025-END');

        $this->post(route('academy.notifications.read-all'))
            ->assertRedirect(route('academy.notifications.index'));

        $this->get(route('academy.notifications.index', [
            'filter' => 'unread',
        ]))->assertOk()
            ->assertViewHas('unread', 0)
            ->assertViewHas('notifications', fn ($items) => $items->total() === 0
            );

        $this->assertDatabaseCount('academy_notifications', 26);
    }

    public function test_notification_inbox_feature_locked(): void
    {
        $this->loginAs();

        config(['organization.authorization_enabled' => false]);

        $this->get(route('academy.notifications.index'))
            ->assertNotFound();

        $this->post(route('academy.notifications.read-all'))
            ->assertNotFound();
    }

    public function test_notification_inbox_requires_authentication(): void
    {
        $this->get(route('academy.notifications.index'))
            ->assertRedirect(route('login'));

        $this->post(route('academy.notifications.read-all'))
            ->assertRedirect(route('login'));
    }

    public function test_notification_inbox_rejects_get_mutations(): void
    {
        $owner = $this->loginAs();

        $id = $this->notificationFixture(
            $owner,
            $this->academy,
            'POST ONLY NOTICE'
        );

        $this->get(route('academy.notifications.read', $id))
            ->assertStatus(405);

        $this->get(route('academy.notifications.read-all'))
            ->assertStatus(405);

        $this->assertDatabaseHas('academy_notifications', [
            'id' => $id,
            'read_at' => null,
        ]);
    }

    public function test_notification_inbox_escapes_notification_content(): void
    {
        $owner = $this->loginAs();

        $title = '<script>alert("notification")</script>';

        $this->notificationFixture(
            $owner,
            $this->academy,
            $title
        );

        $this->get(route('academy.notifications.index'))
            ->assertOk()
            ->assertSee($title)
            ->assertDontSee($title, false);
    }

    public function test_notification_inbox_header_unread_count(): void
    {
        $owner = $this->loginAs();

        $this->notificationFixture(
            $owner,
            $this->academy,
            'HEADER NOTICE'
        );

        $this->get(route('academy.notifications.index'))
            ->assertOk()
            ->assertSee('Notifications, 1 unread');

        $this->post(route('academy.notifications.read-all'))
            ->assertRedirect();

        $this->get(route('academy.notifications.index'))
            ->assertOk()
            ->assertSee('Notifications, 0 unread');
    }

    public function test_notification_inbox_payer_isolation(): void
    {
        $payer = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $other = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $external = $this->externalAcademy();

        $own = $this->notificationFixture(
            $payer,
            $this->academy,
            'OWN PAYER RESULT'
        );

        $ownExternal = $this->notificationFixture(
            $payer,
            $external,
            'OWN EXTERNAL PAYER RESULT'
        );

        $foreign = $this->notificationFixture(
            $other,
            $this->academy,
            'OTHER PAYER PRIVATE RESULT'
        );

        $staffOnly = $this->notificationFixture(
            $payer,
            $this->academy,
            'STAFF ONLY RESULT'
        );

        foreach ([$own, $ownExternal, $foreign] as $id) {
            DB::table('academy_notifications')
                ->where('id', $id)
                ->update([
                    'event_key' => 'payment:incoming:'.$id.':1:payment_approved',
                ]);
        }

        DB::table('academy_notifications')
            ->where('id', $staffOnly)
            ->update([
                'event_key' => 'payment:outgoing:'.$staffOnly.':1:payment_approved',
            ]);

        $this->actingAs($payer);

        $this->get(route('academy.payer.notifications.index'))
            ->assertOk()
            ->assertSee('OWN PAYER RESULT')
            ->assertSee('OWN EXTERNAL PAYER RESULT')
            ->assertDontSee('OTHER PAYER PRIVATE RESULT')
            ->assertDontSee('STAFF ONLY RESULT')
            ->assertViewHas('unread', 2);

        foreach ([$foreign, $staffOnly] as $id) {
            $this->post(route('academy.payer.notifications.read', $id))
                ->assertNotFound();
        }

        $this->post(route('academy.payer.notifications.read', $own))
            ->assertRedirect(route('academy.payer.notifications.index'));

        $this->assertNotNull(
            DB::table('academy_notifications')
                ->where('id', $own)
                ->value('read_at')
        );

        $this->get(route('academy.payer.notifications.index'))
            ->assertOk()
            ->assertViewHas('unread', 1);

        $this->post(route('academy.payer.notifications.read-all'))
            ->assertRedirect(route('academy.payer.notifications.index'));

        $this->get(route('academy.payer.notifications.index'))
            ->assertOk()
            ->assertViewHas('unread', 0);

        foreach ([$foreign, $staffOnly] as $id) {
            $this->assertDatabaseHas('academy_notifications', [
                'id' => $id,
                'read_at' => null,
            ]);
        }
    }

    public function test_notification_inbox_payer_requires_authentication(): void
    {
        $this->get(route('academy.payer.notifications.index'))
            ->assertRedirect(route('login'));

        $this->post(route('academy.payer.notifications.read-all'))
            ->assertRedirect(route('login'));
    }

    public function test_notification_navigation_original_layout(): void
    {
        foreach (['owner', 'admin', 'coach'] as $role) {
            $this->loginAs($role);

            $response = $this->get(
                route('academy.notifications.index')
            )->assertOk();

            $document = new \DOMDocument;

            $previous = libxml_use_internal_errors(true);

            try {
                $document->loadHTML($response->getContent());
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
            }

            $xpath = new \DOMXPath($document);

            foreach ([
                'sidebar-navigation',
                'management-mobile-nav',
            ] as $class) {
                $links = $xpath->query(
                    '//*[contains(concat(" ", normalize-space(@class), " "), " '
                    .$class.' ")]//a[@href="'
                    .route('academy.notifications.index').'"]'
                );

                $this->assertGreaterThan(
                    0,
                    $links->length,
                    'Missing notification navigation for '.$role.' in '.$class
                );
            }
        }
    }

    public function test_notification_navigation_active_state(): void
    {
        $this->loginAs();

        $response = $this->get(
            route('academy.notifications.index')
        )->assertOk();

        $document = new \DOMDocument;

        $previous = libxml_use_internal_errors(true);

        try {
            $document->loadHTML($response->getContent());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $xpath = new \DOMXPath($document);

        $links = $xpath->query(
            '//a[@href="'.route('academy.notifications.index')
            .'" and @aria-current="page"]'
        );

        $this->assertGreaterThanOrEqual(2, $links->length);
    }

    public function test_notification_navigation_inactive_payer_denied(): void
    {
        $payer = User::factory()->create([
            'is_active' => false,
            'must_change_password' => false,
        ]);

        $id = $this->notificationFixture(
            $payer,
            $this->academy,
            'INACTIVE PAYER PRIVATE NOTICE'
        );

        $this->actingAs($payer);

        $response = $this->get(
            route('academy.payer.notifications.index')
        );

        $this->assertContains(
            $response->getStatusCode(),
            [302, 403]
        );

        $response->assertDontSee(
            'INACTIVE PAYER PRIVATE NOTICE'
        );

        $response = $this->post(
            route('academy.payer.notifications.read', $id)
        );

        $this->assertContains(
            $response->getStatusCode(),
            [302, 403]
        );

        $this->assertDatabaseHas('academy_notifications', [
            'id' => $id,
            'read_at' => null,
        ]);
    }

    public function test_notification_navigation_payer_password_change_required(): void
    {
        $payer = User::factory()->create([
            'is_active' => true,
            'must_change_password' => true,
        ]);

        $this->actingAs($payer);

        $response = $this->get(
            route('academy.payer.notifications.index')
        );

        $this->assertContains(
            $response->getStatusCode(),
            [302, 403]
        );
    }
}
