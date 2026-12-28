<?php

namespace Tests\Feature\Authorization;

use App\Models\AcademyClassSession;
use App\Models\AcademyCoachProfile;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\ReceivingBankAccount;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademyMembershipLifecycleService;
use App\Services\OrganizationContext;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    public function test_owner_can_record_approved_payroll_payment(): void
    {
        [, $session] = $this->approveTeaching();

        $this->postJson(
            route('academy.operations.settle'),
            $this->paymentData($session)
        )->assertRedirect();

        $this->assertDatabaseHas(
            'academy_payroll_settlements',
            [
                'coach_profile_id' => $session->coach_profile_id,
                'total_minor' => 5000,
                'period_month' => '2027-01',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payroll_settlement_items',
            [
                'class_session_id' => $session->id,
                'amount_minor' => 5000,
            ]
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

    public function test_duplicate_salary_settlement_is_rejected(): void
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
            'academy_payroll_settlement_items',
            1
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

        $this->postJson(
            route('academy.operations.settle'),
            $this->paymentData($session)
        )->assertRedirect();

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
}
