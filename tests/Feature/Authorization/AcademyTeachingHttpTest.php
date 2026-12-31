<?php

namespace Tests\Feature\Authorization;

use App\Models\AcademyClassSession;
use App\Models\AcademyCoachProfile;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\User;
use App\Services\AcademyModuleFinancialProtection;
use App\Services\AcademyModuleRegistry;
use App\Services\AcademyModuleRuntime;
use App\Services\AcademyPayrollObligationOverview;
use App\Services\AcademyPayrollSettlementService;
use App\Services\AcademyTeachingService;
use App\Services\OrganizationContext;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class AcademyTeachingHttpTest extends TestCase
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

    public function test_coach_can_check_in_for_own_class(): void
    {
        [, $coach, $session] = $this->setupTeaching();

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)
            ->assertRedirect();

        $this->assertDatabaseHas(
            'academy_teaching_records',
            [
                'class_session_id' => $session->id,
                'submitted_by' => $coach->id,
                'status' => 'pending',
                'is_correction' => false,
            ]
        );
    }

    public function test_coach_cannot_check_in_before_class(): void
    {
        [, $coach, $session] = $this->setupTeaching();

        $this->asCoach($coach);
        $this->atTime('2027-01-10 01:30:00');

        $this->submitTeaching($session)
            ->assertStatus(409);

        $this->assertDatabaseCount(
            'academy_teaching_records',
            0
        );
    }

    public function test_other_coach_cannot_check_in(): void
    {
        [, , $session] = $this->setupTeaching();

        $this->asCoach($this->makeCoach());
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)
            ->assertForbidden();
    }

    public function test_duplicate_teaching_check_in_is_rejected(): void
    {
        [, $coach, $session] = $this->setupTeaching();

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)
            ->assertRedirect();

        $this->submitTeaching($session)
            ->assertStatus(409);

        $this->assertDatabaseCount(
            'academy_teaching_records',
            1
        );
    }

    public function test_missed_check_in_requires_reason(): void
    {
        [, $coach, $session] = $this->setupTeaching();

        $this->asCoach($coach);
        $this->atTime('2027-01-11 02:30:00');

        $this->submitTeaching($session)
            ->assertUnprocessable();

        $this->submitTeaching(
            $session,
            'Forgot to check in'
        )->assertRedirect();

        $this->assertDatabaseHas(
            'academy_teaching_records',
            [
                'class_session_id' => $session->id,
                'is_correction' => true,
                'status' => 'pending',
            ]
        );
    }

    public function test_owner_cannot_approve_before_class_ends(): void
    {
        [, $coach, $session] = $this->setupTeaching();

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)
            ->assertRedirect();

        $this->loginAs();

        $this->reviewTeaching($session)
            ->assertStatus(409);
    }

    public function test_owner_approval_creates_payroll_eligibility(): void
    {
        [, $coach, $session] = $this->setupTeaching();

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)
            ->assertRedirect();

        $this->get(
            route('academy.teaching.index', [
                'month' => '2027-01',
            ])
        )->assertOk()
            ->assertViewHas(
                'payroll',
                fn ($items) => $items->isEmpty()
            );

        $owner = $this->loginAs();
        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)
            ->assertRedirect();

        $this->assertDatabaseHas(
            'academy_teaching_records',
            [
                'class_session_id' => $session->id,
                'status' => 'approved',
                'reviewed_by' => $owner->id,
            ]
        );

        $this->get(
            route('academy.teaching.index', [
                'month' => '2027-01',
            ])
        )->assertOk()
            ->assertViewHas(
                'payroll',
                fn ($items) => $items->count() === 1
                    && (int) $items->first()->total_minor === 5000
                    && (int) $items->first()->approved_classes === 1
            );

        $this->reviewTeaching($session)
            ->assertStatus(409);
    }

    public function test_admin_cannot_approve_teaching(): void
    {
        [, $coach, $session] = $this->setupTeaching();

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)
            ->assertRedirect();

        $this->loginAs('admin');
        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)
            ->assertForbidden();
    }

    public function test_rejection_and_correction_resubmission(): void
    {
        [, $coach, $session] = $this->setupTeaching();

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)
            ->assertRedirect();

        $this->loginAs();
        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching(
            $session,
            'rejected'
        )->assertUnprocessable();

        $this->reviewTeaching(
            $session,
            'rejected',
            'Please explain teaching attendance.'
        )->assertRedirect();

        $this->asCoach($coach);

        $this->submitTeaching(
            $session,
            'Teaching completed as scheduled.'
        )->assertRedirect();

        $this->assertDatabaseCount(
            'academy_teaching_records',
            1
        );

        $this->assertDatabaseHas(
            'academy_teaching_records',
            [
                'class_session_id' => $session->id,
                'status' => 'pending',
                'is_correction' => true,
            ]
        );
    }

    public function test_admin_teaching_page_never_selects_salary(): void
    {
        $this->setupTeaching();

        $this->loginAs('admin');

        $this->get(
            route('academy.teaching.index', [
                'month' => '2027-01',
            ])
        )->assertOk()
            ->assertViewHas(
                'payroll',
                fn ($items) => $items->isEmpty()
            )
            ->assertViewHas(
                'sessions',
                fn ($items) => $items->total() === 1
                    && ! property_exists(
                        $items->items()[0],
                        'rate_snapshot_minor'
                    )
            );
    }

    public function test_coach_cannot_view_other_teaching_payroll(): void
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

        $this->asCoach($this->makeCoach());

        $this->get(
            route('academy.teaching.index', [
                'month' => '2027-01',
            ])
        )->assertOk()
            ->assertViewHas(
                'payroll',
                fn ($items) => $items->isEmpty()
            )
            ->assertViewHas(
                'sessions',
                fn ($items) => $items->total() === 0
            );
    }

    public function test_class_with_teaching_record_cannot_be_cancelled(): void
    {
        [, $coach, $session] = $this->setupTeaching();

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)
            ->assertRedirect();

        $this->loginAs('admin');

        $this->postJson(
            route(
                'academy.coaching.sessions.cancel',
                $session->id
            ),
            [
                'organization_id' => $this->academy->id,
                'reason' => 'Public Holiday',
            ]
        )->assertStatus(409);

        $this->assertSame(
            'scheduled',
            $session->fresh()->status
        );
    }

    public function test_teaching_feature_remains_locked(): void
    {
        $this->loginAs();

        config([
            'organization.authorization_enabled' => false,
        ]);

        $this->get(
            route('academy.teaching.index')
        )->assertNotFound();
    }

    private function configureTeachingLifecycleModules(
        array $modules,
        User $owner
    ): void {
        $this->assertTrue(app()->environment('testing'));

        $db = DB::connection();

        $this->assertSame('sqlite', $db->getDriverName());
        $this->assertSame(':memory:', $db->getDatabaseName());

        foreach ($db->select('PRAGMA database_list') as $database) {
            $this->assertSame('', $database->file);
        }

        $runtime = app(
            AcademyModuleRuntime::class
        );

        $modules = $runtime->validateDependencies($modules);

        $registry = app(
            AcademyModuleRegistry::class
        );

        $organizationId = (int) $this->academy->id;

        $current = $registry->current($organizationId);

        $previous = $current['modules'] ?? [];

        DB::table(
            'academy_module_revisions'
        )->insert([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $organizationId,
            'changed_by' => $owner->id,
            'version' => ($current['version'] ?? 0) + 1,
            'enabled_modules' => json_encode(
                array_values($modules),
                JSON_THROW_ON_ERROR
            ),
            'added_modules' => json_encode(
                array_values(array_diff($modules, $previous)),
                JSON_THROW_ON_ERROR
            ),
            'removed_modules' => json_encode(
                array_values(array_diff($previous, $modules)),
                JSON_THROW_ON_ERROR
            ),
            'created_at' => now(),
        ]);

        config([
            'academy-modules.enforcement_enabled' => true,
            'academy-modules.legacy_unconfigured_enabled' => false,
        ]);

        $this->assertSame(
            in_array('teaching', $modules, true),
            $runtime->enabled($organizationId, 'teaching')
        );
    }

    private function assertTeachingLifecycleRemovalBlocked(
        string $module
    ): void {
        try {
            app(
                AcademyModuleFinancialProtection::class
            )->assertRemovalAllowed(
                (int) $this->academy->id,
                [$module],
                []
            );

            $this->fail('Existing teaching record was not protected.');
        } catch (
            ValidationException $exception
        ) {
            $this->assertArrayHasKey(
                'modules',
                $exception->errors()
            );
        }
    }

    private function teachingLifecycleRequest(
        User $actor,
        string $role
    ): Request {
        $request = Request::create(
            '/__tests/teaching-direct',
            'POST'
        );

        $session = new Store(
            'teaching-lifecycle',
            new ArraySessionHandler(120)
        );

        $session->start();

        $session->put(
            OrganizationContext::SESSION_KEY,
            [
                'user_id' => $actor->id,
                'organization_id' => $this->academy->id,
            ]
        );

        $session->put(
            config('active-role.session_key'),
            [
                'user_id' => $actor->id,
                'role' => $role,
            ]
        );

        $request->setLaravelSession($session);

        $request->setUserResolver(fn () => $actor);

        $request->attributes->set(
            'organization_id',
            (int) $this->academy->id
        );

        $request->attributes->set('active_role', $role);

        $this->app->instance('request', $request);

        return $request;
    }

    public function test_module_lifecycle_enabled_teaching_submission(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->asCoach($coach);

        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        $this->assertDatabaseHas('academy_teaching_records', [
            'class_session_id' => $session->id,
            'submitted_by' => $coach->id,
            'status' => 'pending',
        ]);

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            0
        );

        $this->assertTeachingLifecycleRemovalBlocked('teaching');
        $this->assertTeachingLifecycleRemovalBlocked('payroll');
        $this->assertTeachingLifecycleRemovalBlocked('finance');
    }

    public function test_module_lifecycle_disabled_teaching_submission(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching'],
            $owner
        );

        $this->asCoach($coach);

        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertForbidden();

        $this->assertDatabaseCount(
            'academy_teaching_records',
            0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            0
        );
    }

    public function test_module_lifecycle_approval_preserves_earned_salary(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        $reviewer = $this->loginAs('owner');

        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)->assertRedirect();

        $this->assertDatabaseHas('academy_teaching_records', [
            'class_session_id' => $session->id,
            'status' => 'approved',
            'reviewed_by' => $reviewer->id,
        ]);

        $this->get(route('academy.teaching.index', [
            'month' => '2027-01',
        ]))->assertOk()
            ->assertViewHas(
                'payroll',
                fn ($items) => $items->count() === 1
                    && (int) $items->first()->total_minor === 5000
                    && (int) $items->first()->approved_classes === 1
            );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        $this->assertTeachingLifecycleRemovalBlocked('payroll');
        $this->assertTeachingLifecycleRemovalBlocked('finance');
        $this->assertTeachingLifecycleRemovalBlocked('coaching');
    }

    public function test_module_lifecycle_disabled_review_preserves_pending_record(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        // Simulate an invalid disabled configuration in isolation.
        $this->configureTeachingLifecycleModules(
            ['coaching'],
            $owner
        );

        $this->loginAs('owner');
        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)->assertForbidden();

        $this->assertDatabaseHas('academy_teaching_records', [
            'class_session_id' => $session->id,
            'status' => 'pending',
        ]);

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }

    public function test_module_lifecycle_salary_privacy_with_enforcement(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        $this->loginAs('owner');
        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)->assertRedirect();

        $this->asCoach($this->makeCoach());

        $this->get(route('academy.teaching.index', [
            'month' => '2027-01',
        ]))->assertOk()
            ->assertViewHas(
                'payroll',
                fn ($items) => $items->isEmpty()
            )
            ->assertViewHas(
                'sessions',
                fn ($items) => $items->total() === 0
            );
    }

    public function test_module_lifecycle_direct_submission_disabled(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching'],
            $owner
        );

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $request = $this->teachingLifecycleRequest(
            $coach,
            'coach'
        );

        try {
            app(AcademyTeachingService::class)
                ->submit(
                    $request,
                    (int) $session->id,
                    (int) $this->academy->id,
                    null
                );

            $this->fail('Direct disabled teaching submission succeeded.');
        } catch (
            HttpExceptionInterface $exception
        ) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertDatabaseCount(
            'academy_teaching_records',
            0
        );
    }

    public function test_module_lifecycle_direct_review_disabled(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        $this->configureTeachingLifecycleModules(
            ['coaching'],
            $owner
        );

        $reviewer = $this->loginAs('owner');

        $this->atTime('2027-01-10 03:30:00');

        $request = $this->teachingLifecycleRequest(
            $reviewer,
            'owner'
        );

        try {
            app(AcademyTeachingService::class)
                ->review(
                    $request,
                    (int) $session->id,
                    (int) $this->academy->id,
                    'approved',
                    null
                );

            $this->fail('Direct disabled teaching approval succeeded.');
        } catch (
            HttpExceptionInterface $exception
        ) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertDatabaseHas('academy_teaching_records', [
            'class_session_id' => $session->id,
            'status' => 'pending',
        ]);
    }

    public function test_module_lifecycle_direct_overview_disabled(): void
    {
        [$owner, $coach] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching'],
            $owner
        );

        $this->asCoach($coach);

        $request = $this->teachingLifecycleRequest(
            $coach,
            'coach'
        );

        $this->expectException(
            HttpException::class
        );

        app(AcademyTeachingService::class)
            ->overview($request, '2027-01');
    }

    public function test_payroll_module_lifecycle_direct_read_enabled(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->asCoach($coach);

        $request = $this->teachingLifecycleRequest(
            $coach,
            'coach'
        );

        $result = app(
            AcademyPayrollSettlementService::class
        )->overview($request, '2027-01');

        $this->assertSame('coach', $result['role']);
        $this->assertSame('2027-01', $result['month']);
        $this->assertSame(
            (int) $this->academy->id,
            (int) $result['academy']->id
        );
        $this->assertArrayHasKey('unpaid', $result);
        $this->assertArrayHasKey('history', $result);
    }

    public function test_payroll_module_lifecycle_direct_read_disabled(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'finance'],
            $owner
        );

        $this->asCoach($coach);

        $request = $this->teachingLifecycleRequest(
            $coach,
            'coach'
        );

        try {
            app(
                AcademyPayrollSettlementService::class
            )->overview($request, '2027-01');

            $this->fail('Disabled payroll overview was accessible.');
        } catch (
            HttpExceptionInterface $exception
        ) {
            $this->assertSame(
                403,
                $exception->getStatusCode()
            );
        }
    }

    public function test_payroll_module_lifecycle_direct_teaching_positive_control(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $request = $this->teachingLifecycleRequest(
            $coach,
            'coach'
        );

        app(AcademyTeachingService::class)
            ->submit(
                $request,
                (int) $session->id,
                (int) $this->academy->id,
                null
            );

        $this->assertDatabaseHas('academy_teaching_records', [
            'organization_id' => $this->academy->id,
            'class_session_id' => $session->id,
            'submitted_by' => $coach->id,
            'status' => 'pending',
        ]);

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }

    public function test_payroll_module_lifecycle_direct_review_positive_control(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        $reviewer = $this->loginAs('owner');

        $this->atTime('2027-01-10 03:30:00');

        $request = $this->teachingLifecycleRequest(
            $reviewer,
            'owner'
        );

        app(AcademyTeachingService::class)
            ->review(
                $request,
                (int) $session->id,
                (int) $this->academy->id,
                'approved',
                null
            );

        $this->assertDatabaseHas('academy_teaching_records', [
            'organization_id' => $this->academy->id,
            'class_session_id' => $session->id,
            'reviewed_by' => $reviewer->id,
            'status' => 'approved',
        ]);

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }

    public function test_payroll_module_lifecycle_disabled_generation_preserves_earned_salary(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        $reviewer = $this->loginAs('owner');
        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)->assertRedirect();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'finance'],
            $owner
        );

        $request = $this->teachingLifecycleRequest(
            $reviewer,
            'owner'
        );

        try {
            app(
                AcademyPayrollSettlementService::class
            )->generateObligation($request, [
                'organization_id' => $this->academy->id,
                'coach_profile_id' => $session->coach_profile_id,
                'month' => '2027-01',
                'currency' => 'MYR',
            ]);

            $this->fail('Disabled payroll generated an obligation.');
        } catch (
            HttpExceptionInterface $exception
        ) {
            $this->assertSame(
                403,
                $exception->getStatusCode()
            );
        }

        $this->assertDatabaseHas('academy_teaching_records', [
            'class_session_id' => $session->id,
            'status' => 'approved',
        ]);

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            0
        );

        $this->assertDatabaseCount(
            'academy_payroll_obligation_items',
            0
        );
    }

    public function test_payroll_module_lifecycle_enabled_generation_creates_obligation_not_payment(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        $reviewer = $this->loginAs('owner');
        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)->assertRedirect();

        $request = $this->teachingLifecycleRequest(
            $reviewer,
            'owner'
        );

        $service = app(
            AcademyPayrollSettlementService::class
        );

        $payload = [
            'organization_id' => $this->academy->id,
            'coach_profile_id' => $session->coach_profile_id,
            'month' => '2027-01',
            'currency' => 'MYR',
        ];

        $id = $service->generateObligation(
            $request,
            $payload
        );

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $id,
                'organization_id' => $this->academy->id,
                'recipient_user_id' => $coach->id,
                'category' => 'payroll',
                'currency' => 'MYR',
                'total_minor' => 5000,
                'status' => 'issued',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payroll_obligation_items',
            [
                'obligation_id' => $id,
                'class_session_id' => $session->id,
                'amount_minor' => 5000,
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        try {
            $service->generateObligation(
                $request,
                $payload
            );

            $this->fail('Duplicate salary obligation was created.');
        } catch (
            HttpExceptionInterface $exception
        ) {
            $this->assertSame(
                409,
                $exception->getStatusCode()
            );
        }

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            1
        );

        $this->assertDatabaseCount(
            'academy_payroll_obligation_items',
            1
        );

        $this->assertTeachingLifecycleRemovalBlocked('payroll');
        $this->assertTeachingLifecycleRemovalBlocked('finance');
    }

    public function test_historical_access_owner_can_read_legacy_history_without_payroll_module(): void
    {
        [$owner] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching'],
            $owner
        );

        $reviewer = $this->loginAs('owner');

        $request = $this->teachingLifecycleRequest(
            $reviewer,
            'owner'
        );

        $result = app(
            AcademyPayrollSettlementService::class
        )->legacyHistory($request, '2027-01');

        $this->assertInstanceOf(
            LengthAwarePaginator::class,
            $result
        );

        $this->assertSame(0, $result->total());

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }

    public function test_historical_access_coach_can_read_own_legacy_history_without_payroll_module(): void
    {
        [$owner, $coach] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching'],
            $owner
        );

        $this->asCoach($coach);

        $request = $this->teachingLifecycleRequest(
            $coach,
            'coach'
        );

        $result = app(
            AcademyPayrollSettlementService::class
        )->legacyHistory($request, '2027-01');

        $this->assertSame(0, $result->total());
    }

    public function test_historical_access_admin_cannot_read_legacy_salary_history(): void
    {
        [$owner] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $admin = $this->loginAs('admin');

        $request = $this->teachingLifecycleRequest(
            $admin,
            'admin'
        );

        try {
            app(
                AcademyPayrollSettlementService::class
            )->legacyHistory($request, '2027-01');

            $this->fail('Admin accessed confidential salary history.');
        } catch (
            HttpExceptionInterface $exception
        ) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_historical_access_invalid_month_is_rejected(): void
    {
        [$owner, $coach] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching'],
            $owner
        );

        $this->asCoach($coach);

        $request = $this->teachingLifecycleRequest(
            $coach,
            'coach'
        );

        try {
            app(
                AcademyPayrollSettlementService::class
            )->legacyHistory($request, '2027-13');

            $this->fail('Invalid history period accepted.');
        } catch (
            HttpExceptionInterface $exception
        ) {
            $this->assertSame(422, $exception->getStatusCode());
        }
    }

    public function test_historical_access_does_not_enable_operational_payroll_overview(): void
    {
        [$owner, $coach] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching'],
            $owner
        );

        $this->asCoach($coach);

        $request = $this->teachingLifecycleRequest(
            $coach,
            'coach'
        );

        $service = app(
            AcademyPayrollSettlementService::class
        );

        $this->assertSame(
            0,
            $service->legacyHistory($request, '2027-01')->total()
        );

        try {
            $service->overview($request, '2027-01');

            $this->fail('Historical access enabled operational payroll.');
        } catch (
            HttpExceptionInterface $exception
        ) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_historical_access_direct_obligation_overview_requires_payroll(): void
    {
        [$owner, $coach] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->asCoach($coach);

        $request = $this->teachingLifecycleRequest(
            $coach,
            'coach'
        );

        $service = app(
            AcademyPayrollObligationOverview::class
        );

        $result = $service->forMonth($request, '2027-01');

        $this->assertTrue($result['ready']);

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'finance'],
            $owner
        );

        try {
            $service->forMonth($request, '2027-01');

            $this->fail('Disabled obligation overview was accessible.');
        } catch (
            HttpExceptionInterface $exception
        ) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    private function insertPopulatedHistory(
        Organization $academy,
        User $coach,
        User $owner,
        string $month,
        int $amount,
        string $reference
    ): int {
        $this->assertTrue(app()->environment('testing'));

        $this->assertSame(
            'sqlite',
            DB::connection()->getDriverName()
        );

        $this->assertSame(
            ':memory:',
            DB::connection()->getDatabaseName()
        );

        foreach (
            DB::connection()->select('PRAGMA database_list') as $database
        ) {
            $this->assertSame('', $database->file);
        }

        return DB::transaction(function () use (
            $academy,
            $coach,
            $owner,
            $month,
            $amount,
            $reference
        ) {
            $profile = DB::table('academy_coach_profiles')
                ->where('organization_id', $academy->id)
                ->where('user_id', $coach->id)
                ->first();

            $profileId = $profile
                ? (int) $profile->id
                : DB::table('academy_coach_profiles')
                    ->insertGetId([
                        'organization_id' => $academy->id,
                        'user_id' => $coach->id,
                        'grade' => 'Black Belt',
                        'rate_minor' => $amount,
                        'currency' => 'MYR',
                        'is_active' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

            $sessionId = DB::table('academy_class_sessions')
                ->insertGetId([
                    'organization_id' => $academy->id,
                    'coach_profile_id' => $profileId,
                    'title' => 'Historical '.$reference,
                    'starts_at_utc' => $month.'-15 02:00:00',
                    'ends_at_utc' => $month.'-15 03:00:00',
                    'rate_snapshot_minor' => $amount,
                    'currency' => 'MYR',
                    'status' => 'scheduled',
                    'created_by' => $owner->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

            $settlementId = DB::table(
                'academy_payroll_settlements'
            )->insertGetId([
                'organization_id' => $academy->id,
                'coach_profile_id' => $profileId,
                'period_month' => $month,
                'currency' => 'MYR',
                'total_minor' => $amount,
                'paid_on' => $month.'-25',
                'payment_reference' => $reference,
                'recorded_by' => $owner->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table(
                'academy_payroll_settlement_items'
            )->insert([
                'organization_id' => $academy->id,
                'settlement_id' => $settlementId,
                'class_session_id' => $sessionId,
                'amount_minor' => $amount,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return (int) $settlementId;
        });
    }

    private function populatedHistoryFixture(): array
    {
        [$owner, $coach] = $this->setupTeaching();

        $otherCoach = $this->makeCoach();

        $external = $this->externalAcademy();

        $externalOwner = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $this->assign(
            $externalOwner,
            $external,
            'owner'
        );

        $this->assign(
            $coach,
            $external,
            'coach'
        );

        $own = $this->insertPopulatedHistory(
            $this->academy,
            $coach,
            $owner,
            '2027-01',
            5000,
            'HISTORY-OWN-5000'
        );

        $other = $this->insertPopulatedHistory(
            $this->academy,
            $otherCoach,
            $owner,
            '2027-01',
            8500,
            'HISTORY-OTHER-8500'
        );

        $foreign = $this->insertPopulatedHistory(
            $external,
            $coach,
            $externalOwner,
            '2027-01',
            9900,
            'HISTORY-FOREIGN-9900'
        );

        $previous = $this->insertPopulatedHistory(
            $this->academy,
            $coach,
            $owner,
            '2026-12',
            4000,
            'HISTORY-PREVIOUS-4000'
        );

        $this->assertDatabaseCount(
            'academy_payroll_settlements',
            4
        );

        $this->assertDatabaseCount(
            'academy_payroll_settlement_items',
            4
        );

        return [
            'owner' => $owner,
            'coach' => $coach,
            'otherCoach' => $otherCoach,
            'external' => $external,
            'externalOwner' => $externalOwner,
            'own' => $own,
            'other' => $other,
            'foreign' => $foreign,
            'previous' => $previous,
        ];
    }

    private function populatedHistoryAmounts(
        User $actor,
        string $role,
        string $month = '2027-01'
    ): array {
        $request = $this->teachingLifecycleRequest(
            $actor,
            $role
        );

        $history = app(
            AcademyPayrollSettlementService::class
        )->legacyHistory($request, $month);

        $amounts = collect($history->items())
            ->map(fn ($item) => (int) $item->total_minor)
            ->sort()
            ->values()
            ->all();

        $this->assertSame(
            count($amounts),
            $history->total()
        );

        return $amounts;
    }

    public function test_populated_history_owner_sees_only_current_academy(): void
    {
        $fixture = $this->populatedHistoryFixture();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $fixture['owner']
        );

        $owner = $this->loginAs('owner');

        $this->assertSame(
            [5000, 8500],
            $this->populatedHistoryAmounts($owner, 'owner')
        );
    }

    public function test_populated_history_coach_sees_only_own_salary(): void
    {
        $fixture = $this->populatedHistoryFixture();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $fixture['owner']
        );

        $this->asCoach($fixture['coach']);

        $this->assertSame(
            [5000],
            $this->populatedHistoryAmounts(
                $fixture['coach'],
                'coach'
            )
        );

        $this->asCoach($fixture['otherCoach']);

        $this->assertSame(
            [8500],
            $this->populatedHistoryAmounts(
                $fixture['otherCoach'],
                'coach'
            )
        );
    }

    public function test_populated_history_multi_academy_coach_is_tenant_scoped(): void
    {
        $fixture = $this->populatedHistoryFixture();

        $this->configureTeachingLifecycleModules(
            ['coaching'],
            $fixture['owner']
        );

        $this->asCoach($fixture['coach']);

        $this->assertDatabaseHas(
            'organization_memberships',
            [
                'organization_id' => $fixture['external']->id,
                'user_id' => $fixture['coach']->id,
                'is_active' => true,
            ]
        );

        $this->assertDatabaseHas(
            'academy_payroll_settlements',
            [
                'id' => $fixture['foreign'],
                'total_minor' => 9900,
            ]
        );

        $this->assertSame(
            [5000],
            $this->populatedHistoryAmounts(
                $fixture['coach'],
                'coach'
            )
        );
    }

    public function test_populated_history_owner_retains_read_access_when_payroll_disabled(): void
    {
        $fixture = $this->populatedHistoryFixture();

        $this->configureTeachingLifecycleModules(
            ['coaching'],
            $fixture['owner']
        );

        $owner = $this->loginAs('owner');

        $this->assertSame(
            [5000, 8500],
            $this->populatedHistoryAmounts($owner, 'owner')
        );

        $request = $this->teachingLifecycleRequest(
            $owner,
            'owner'
        );

        try {
            app(
                AcademyPayrollSettlementService::class
            )->overview($request, '2027-01');

            $this->fail('Operational payroll was accessible.');
        } catch (
            HttpExceptionInterface $exception
        ) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_populated_history_coach_retains_private_read_access_when_payroll_disabled(): void
    {
        $fixture = $this->populatedHistoryFixture();

        $this->configureTeachingLifecycleModules(
            ['coaching'],
            $fixture['owner']
        );

        $this->asCoach($fixture['coach']);

        $this->assertSame(
            [5000],
            $this->populatedHistoryAmounts(
                $fixture['coach'],
                'coach'
            )
        );
    }

    public function test_populated_history_month_filter_is_preserved(): void
    {
        $fixture = $this->populatedHistoryFixture();

        $this->configureTeachingLifecycleModules(
            ['coaching'],
            $fixture['owner']
        );

        $this->asCoach($fixture['coach']);

        $this->assertSame(
            [4000],
            $this->populatedHistoryAmounts(
                $fixture['coach'],
                'coach',
                '2026-12'
            )
        );

        $this->assertSame(
            [5000],
            $this->populatedHistoryAmounts(
                $fixture['coach'],
                'coach',
                '2027-01'
            )
        );

        $this->assertSame(
            [],
            $this->populatedHistoryAmounts(
                $fixture['coach'],
                'coach',
                '2027-02'
            )
        );
    }

    public function test_populated_history_admin_is_denied(): void
    {
        $fixture = $this->populatedHistoryFixture();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $fixture['owner']
        );

        $actor = $this->loginAs('admin');

        $request = $this->teachingLifecycleRequest(
            $actor,
            'admin'
        );

        try {
            app(
                AcademyPayrollSettlementService::class
            )->legacyHistory($request, '2027-01');

            $this->fail('Admin accessed salary history.');
        } catch (
            HttpExceptionInterface $exception
        ) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_populated_history_parent_and_student_are_denied(): void
    {
        $fixture = $this->populatedHistoryFixture();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $fixture['owner']
        );

        foreach (['parent', 'student'] as $role) {
            $actor = $this->loginAs($role);

            $request = $this->teachingLifecycleRequest(
                $actor,
                $role
            );

            try {
                app(
                    AcademyPayrollSettlementService::class
                )->legacyHistory($request, '2027-01');

                $this->fail($role.' accessed salary history.');
            } catch (
                HttpExceptionInterface $exception
            ) {
                $this->assertSame(
                    403,
                    $exception->getStatusCode()
                );
            }
        }
    }

    public function test_populated_history_read_does_not_modify_financial_records(): void
    {
        $fixture = $this->populatedHistoryFixture();

        $this->configureTeachingLifecycleModules(
            ['coaching'],
            $fixture['owner']
        );

        $tables = [
            'academy_payroll_settlements',
            'academy_payroll_settlement_items',
            'academy_payroll_obligation_items',
            'academy_outgoing_obligations',
            'academy_outgoing_submissions',
            'academy_outgoing_payments',
        ];

        $before = [];

        foreach ($tables as $table) {
            $before[$table] = DB::table($table)
                ->orderBy('id')
                ->get()
                ->toJson();
        }

        $owner = $this->loginAs('owner');

        $this->assertSame(
            [5000, 8500],
            $this->populatedHistoryAmounts($owner, 'owner')
        );

        $this->asCoach($fixture['coach']);

        $this->assertSame(
            [5000],
            $this->populatedHistoryAmounts(
                $fixture['coach'],
                'coach'
            )
        );

        foreach ($tables as $table) {
            $this->assertSame(
                $before[$table],
                DB::table($table)
                    ->orderBy('id')
                    ->get()
                    ->toJson(),
                'Historical read modified '.$table
            );
        }
    }

    public function test_populated_history_removal_protection_remains_active(): void
    {
        $fixture = $this->populatedHistoryFixture();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $fixture['owner']
        );

        $this->assertTeachingLifecycleRemovalBlocked('payroll');

        $this->assertDatabaseCount(
            'academy_payroll_settlements',
            4
        );

        $this->assertDatabaseCount(
            'academy_payroll_settlement_items',
            4
        );
    }

    public function test_modern_history_foundation_legacy_records_are_not_modern_payments(): void
    {
        $fixture = $this->populatedHistoryFixture();

        $this->configureTeachingLifecycleModules(
            ['coaching'],
            $fixture['owner']
        );

        $this->asCoach($fixture['coach']);

        $request = $this->teachingLifecycleRequest(
            $fixture['coach'],
            'coach'
        );

        $history = app(
            AcademyPayrollObligationOverview::class
        )->confirmedHistory($request, '2027-01');

        $this->assertSame(0, $history->total());

        $this->assertSame(
            [5000],
            $this->populatedHistoryAmounts(
                $fixture['coach'],
                'coach'
            )
        );
    }

    public function test_modern_history_foundation_issued_salary_is_not_received_payment(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        $reviewer = $this->loginAs('owner');

        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)->assertRedirect();

        $request = $this->teachingLifecycleRequest(
            $reviewer,
            'owner'
        );

        $id = app(
            AcademyPayrollSettlementService::class
        )->generateObligation($request, [
            'organization_id' => $this->academy->id,
            'coach_profile_id' => $session->coach_profile_id,
            'month' => '2027-01',
            'currency' => 'MYR',
        ]);

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $id,
                'status' => 'issued',
                'total_minor' => 5000,
            ]
        );

        $service = app(
            AcademyPayrollObligationOverview::class
        );

        $this->assertSame(
            0,
            $service->confirmedHistory(
                $request,
                '2027-01'
            )->total()
        );

        $this->asCoach($coach);

        $request = $this->teachingLifecycleRequest(
            $coach,
            'coach'
        );

        $this->assertSame(
            0,
            $service->confirmedHistory(
                $request,
                '2027-01'
            )->total()
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }

    public function test_modern_history_foundation_disabled_payroll_does_not_grant_operational_access(): void
    {
        [$owner, $coach] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching'],
            $owner
        );

        $this->asCoach($coach);

        $request = $this->teachingLifecycleRequest(
            $coach,
            'coach'
        );

        $service = app(
            AcademyPayrollObligationOverview::class
        );

        $this->assertSame(
            0,
            $service->confirmedHistory(
                $request,
                '2027-01'
            )->total()
        );

        try {
            $service->forMonth($request, '2027-01');

            $this->fail('Operational payroll was accessible.');
        } catch (
            HttpExceptionInterface $exception
        ) {
            $this->assertSame(
                403,
                $exception->getStatusCode()
            );
        }
    }

    public function test_modern_history_foundation_unauthorized_roles_are_denied(): void
    {
        [$owner] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        foreach (['admin', 'parent', 'student'] as $role) {
            $actor = $this->loginAs($role);

            $request = $this->teachingLifecycleRequest(
                $actor,
                $role
            );

            try {
                app(
                    AcademyPayrollObligationOverview::class
                )->confirmedHistory($request, '2027-01');

                $this->fail(
                    $role.' accessed confirmed salary history.'
                );
            } catch (
                HttpExceptionInterface $exception
            ) {
                $this->assertSame(
                    403,
                    $exception->getStatusCode()
                );
            }
        }
    }

    public function test_modern_history_foundation_invalid_month_is_rejected(): void
    {
        [$owner, $coach] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching'],
            $owner
        );

        $this->asCoach($coach);

        $request = $this->teachingLifecycleRequest(
            $coach,
            'coach'
        );

        try {
            app(
                AcademyPayrollObligationOverview::class
            )->confirmedHistory($request, '2027-13');

            $this->fail('Invalid salary history month accepted.');
        } catch (
            HttpExceptionInterface $exception
        ) {
            $this->assertSame(
                422,
                $exception->getStatusCode()
            );
        }
    }

    public function test_earned_payroll_settlement_payroll_disabled(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        $reviewer = $this->loginAs('owner');
        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)->assertRedirect();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'finance'],
            $owner
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $request = $this->teachingLifecycleRequest(
            $reviewer,
            'owner'
        );

        $service = app(
            AcademyPayrollSettlementService::class
        );

        $payload = [
            'organization_id' => $this->academy->id,
            'coach_profile_id' => $session->coach_profile_id,
            'month' => '2027-01',
            'currency' => 'MYR',
        ];

        $id = $service->generateObligation(
            $request,
            $payload
        );

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $id,
                'organization_id' => $this->academy->id,
                'recipient_user_id' => $coach->id,
                'category' => 'payroll',
                'currency' => 'MYR',
                'total_minor' => 5000,
                'status' => 'issued',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payroll_obligation_items',
            [
                'obligation_id' => $id,
                'class_session_id' => $session->id,
                'amount_minor' => 5000,
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        try {
            $service->generateObligation(
                $request,
                $payload
            );

            $this->fail('Duplicate salary obligation was created.');
        } catch (
            HttpExceptionInterface $exception
        ) {
            $this->assertSame(
                409,
                $exception->getStatusCode()
            );
        }

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            1
        );

        $this->assertDatabaseCount(
            'academy_payroll_obligation_items',
            1
        );

        $this->assertTeachingLifecycleRemovalBlocked('payroll');
        $this->assertTeachingLifecycleRemovalBlocked('finance');
    }

    public function test_earned_payroll_settlement_finance_disabled(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        $reviewer = $this->loginAs('owner');
        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)->assertRedirect();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll'],
            $owner
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $request = $this->teachingLifecycleRequest(
            $reviewer,
            'owner'
        );

        $service = app(
            AcademyPayrollSettlementService::class
        );

        $payload = [
            'organization_id' => $this->academy->id,
            'coach_profile_id' => $session->coach_profile_id,
            'month' => '2027-01',
            'currency' => 'MYR',
        ];

        $id = $service->generateObligation(
            $request,
            $payload
        );

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $id,
                'organization_id' => $this->academy->id,
                'recipient_user_id' => $coach->id,
                'category' => 'payroll',
                'currency' => 'MYR',
                'total_minor' => 5000,
                'status' => 'issued',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payroll_obligation_items',
            [
                'obligation_id' => $id,
                'class_session_id' => $session->id,
                'amount_minor' => 5000,
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        try {
            $service->generateObligation(
                $request,
                $payload
            );

            $this->fail('Duplicate salary obligation was created.');
        } catch (
            HttpExceptionInterface $exception
        ) {
            $this->assertSame(
                409,
                $exception->getStatusCode()
            );
        }

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            1
        );

        $this->assertDatabaseCount(
            'academy_payroll_obligation_items',
            1
        );

        $this->assertTeachingLifecycleRemovalBlocked('payroll');
        $this->assertTeachingLifecycleRemovalBlocked('finance');
    }

    public function test_earned_payroll_settlement_both_disabled(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        $reviewer = $this->loginAs('owner');
        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)->assertRedirect();

        $this->configureTeachingLifecycleModules(
            ['coaching'],
            $owner
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $request = $this->teachingLifecycleRequest(
            $reviewer,
            'owner'
        );

        $service = app(
            AcademyPayrollSettlementService::class
        );

        $payload = [
            'organization_id' => $this->academy->id,
            'coach_profile_id' => $session->coach_profile_id,
            'month' => '2027-01',
            'currency' => 'MYR',
        ];

        $id = $service->generateObligation(
            $request,
            $payload
        );

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $id,
                'organization_id' => $this->academy->id,
                'recipient_user_id' => $coach->id,
                'category' => 'payroll',
                'currency' => 'MYR',
                'total_minor' => 5000,
                'status' => 'issued',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payroll_obligation_items',
            [
                'obligation_id' => $id,
                'class_session_id' => $session->id,
                'amount_minor' => 5000,
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        try {
            $service->generateObligation(
                $request,
                $payload
            );

            $this->fail('Duplicate salary obligation was created.');
        } catch (
            HttpExceptionInterface $exception
        ) {
            $this->assertSame(
                409,
                $exception->getStatusCode()
            );
        }

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            1
        );

        $this->assertDatabaseCount(
            'academy_payroll_obligation_items',
            1
        );

        $this->assertTeachingLifecycleRemovalBlocked('payroll');
        $this->assertTeachingLifecycleRemovalBlocked('finance');
    }

    public function test_earned_payroll_settlement_default_flag_denies(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        $reviewer = $this->loginAs('owner');
        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)->assertRedirect();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'finance'],
            $owner
        );

        config([
            'academy-modules.settlement_integration_enabled' => false,
        ]);

        $request = $this->teachingLifecycleRequest(
            $reviewer,
            'owner'
        );

        try {
            app(
                AcademyPayrollSettlementService::class
            )->generateObligation($request, [
                'organization_id' => $this->academy->id,
                'coach_profile_id' => $session->coach_profile_id,
                'month' => '2027-01',
                'currency' => 'MYR',
            ]);

            $this->fail('Disabled payroll generated an obligation.');
        } catch (
            HttpExceptionInterface $exception
        ) {
            $this->assertSame(
                403,
                $exception->getStatusCode()
            );
        }

        $this->assertDatabaseHas('academy_teaching_records', [
            'class_session_id' => $session->id,
            'status' => 'approved',
        ]);

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            0
        );

        $this->assertDatabaseCount(
            'academy_payroll_obligation_items',
            0
        );
    }

    public function test_earned_payroll_settlement_pending_teaching_denied(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        $reviewer = $this->loginAs('owner');
        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)->assertRedirect();

        $this->configureTeachingLifecycleModules(
            ['coaching'],
            $owner
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $request = $this->teachingLifecycleRequest(
            $reviewer,
            'owner'
        );

        $service = app(
            AcademyPayrollSettlementService::class
        );

        $payload = [
            'organization_id' => $this->academy->id,
            'coach_profile_id' => $session->coach_profile_id,
            'month' => '2027-01',
            'currency' => 'MYR',
        ];

        $this->assertSame(
            1,
            DB::table('academy_teaching_records')
                ->where('organization_id', $this->academy->id)
                ->where('class_session_id', $session->id)
                ->update(['status' => 'pending'])
        );

        try {
            $service->generateObligation(
                $request,
                $payload
            );

            $this->fail(
                'Invalid earned payroll was accepted.'
            );
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(
                409,
                $exception->getStatusCode()
            );
        }

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            0
        );

        $this->assertDatabaseCount(
            'academy_payroll_obligation_items',
            0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }

    public function test_earned_payroll_settlement_future_class_denied(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        $reviewer = $this->loginAs('owner');
        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)->assertRedirect();

        $this->configureTeachingLifecycleModules(
            ['coaching'],
            $owner
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $request = $this->teachingLifecycleRequest(
            $reviewer,
            'owner'
        );

        $service = app(
            AcademyPayrollSettlementService::class
        );

        $payload = [
            'organization_id' => $this->academy->id,
            'coach_profile_id' => $session->coach_profile_id,
            'month' => '2027-01',
            'currency' => 'MYR',
        ];

        $this->atTime('2027-01-10 02:45:00');

        try {
            $service->generateObligation(
                $request,
                $payload
            );

            $this->fail(
                'Invalid earned payroll was accepted.'
            );
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(
                409,
                $exception->getStatusCode()
            );
        }

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            0
        );

        $this->assertDatabaseCount(
            'academy_payroll_obligation_items',
            0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }

    public function test_earned_payroll_settlement_foreign_profile_denied(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        $reviewer = $this->loginAs('owner');
        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)->assertRedirect();

        $this->configureTeachingLifecycleModules(
            ['coaching'],
            $owner
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $request = $this->teachingLifecycleRequest(
            $reviewer,
            'owner'
        );

        $service = app(
            AcademyPayrollSettlementService::class
        );

        $payload = [
            'organization_id' => $this->academy->id,
            'coach_profile_id' => $session->coach_profile_id,
            'month' => '2027-01',
            'currency' => 'MYR',
        ];

        $payload['coach_profile_id'] = PHP_INT_MAX;

        try {
            $service->generateObligation(
                $request,
                $payload
            );

            $this->fail(
                'Invalid earned payroll was accepted.'
            );
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(
                404,
                $exception->getStatusCode()
            );
        }

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            0
        );

        $this->assertDatabaseCount(
            'academy_payroll_obligation_items',
            0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }

    public function test_earned_payroll_settlement_currency_mismatch_denied(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        $reviewer = $this->loginAs('owner');
        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)->assertRedirect();

        $this->configureTeachingLifecycleModules(
            ['coaching'],
            $owner
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $request = $this->teachingLifecycleRequest(
            $reviewer,
            'owner'
        );

        $service = app(
            AcademyPayrollSettlementService::class
        );

        $payload = [
            'organization_id' => $this->academy->id,
            'coach_profile_id' => $session->coach_profile_id,
            'month' => '2027-01',
            'currency' => 'MYR',
        ];

        $payload['currency'] = 'ZZZ';

        try {
            $service->generateObligation(
                $request,
                $payload
            );

            $this->fail(
                'Invalid earned payroll was accepted.'
            );
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(
                409,
                $exception->getStatusCode()
            );
        }

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            0
        );

        $this->assertDatabaseCount(
            'academy_payroll_obligation_items',
            0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }

    public function test_earned_payroll_settlement_foreign_organization_denied(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        $reviewer = $this->loginAs('owner');
        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)->assertRedirect();

        $this->configureTeachingLifecycleModules(
            ['coaching'],
            $owner
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $request = $this->teachingLifecycleRequest(
            $reviewer,
            'owner'
        );

        $service = app(
            AcademyPayrollSettlementService::class
        );

        $payload = [
            'organization_id' => $this->academy->id,
            'coach_profile_id' => $session->coach_profile_id,
            'month' => '2027-01',
            'currency' => 'MYR',
        ];

        $payload['organization_id'] = PHP_INT_MAX;

        try {
            $service->generateObligation(
                $request,
                $payload
            );

            $this->fail(
                'Invalid earned payroll was accepted.'
            );
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(
                403,
                $exception->getStatusCode()
            );
        }

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            0
        );

        $this->assertDatabaseCount(
            'academy_payroll_obligation_items',
            0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }

    public function test_earned_payroll_settlement_rate_snapshot_preserved(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        $reviewer = $this->loginAs('owner');
        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)->assertRedirect();

        $this->configureTeachingLifecycleModules(
            ['coaching'],
            $owner
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $request = $this->teachingLifecycleRequest(
            $reviewer,
            'owner'
        );

        $service = app(
            AcademyPayrollSettlementService::class
        );

        $payload = [
            'organization_id' => $this->academy->id,
            'coach_profile_id' => $session->coach_profile_id,
            'month' => '2027-01',
            'currency' => 'MYR',
        ];

        $this->assertSame(
            1,
            DB::table('academy_coach_profiles')
                ->where('organization_id', $this->academy->id)
                ->where('id', $session->coach_profile_id)
                ->update(['rate_minor' => 99000])
        );

        $id = $service->generateObligation(
            $request,
            $payload
        );

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $id,
                'organization_id' => $this->academy->id,
                'recipient_user_id' => $coach->id,
                'category' => 'payroll',
                'currency' => 'MYR',
                'total_minor' => 5000,
                'status' => 'issued',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payroll_obligation_items',
            [
                'obligation_id' => $id,
                'class_session_id' => $session->id,
                'amount_minor' => 5000,
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        try {
            $service->generateObligation(
                $request,
                $payload
            );

            $this->fail('Duplicate salary obligation was created.');
        } catch (
            HttpExceptionInterface $exception
        ) {
            $this->assertSame(
                409,
                $exception->getStatusCode()
            );
        }

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            1
        );

        $this->assertDatabaseCount(
            'academy_payroll_obligation_items',
            1
        );

        $this->assertTeachingLifecycleRemovalBlocked('payroll');
        $this->assertTeachingLifecycleRemovalBlocked('finance');
    }

    public function test_earned_payroll_cutoff_review_after_disable_denied(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        $reviewer = $this->loginAs('owner');
        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)->assertRedirect();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'finance'],
            $owner
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $request = $this->teachingLifecycleRequest(
            $reviewer,
            'owner'
        );

        $service = app(
            AcademyPayrollSettlementService::class
        );

        $payload = [
            'organization_id' => $this->academy->id,
            'coach_profile_id' => $session->coach_profile_id,
            'month' => '2027-01',
            'currency' => 'MYR',
        ];

        $this->atTime('2027-01-10 05:00:00');

        $this->assertSame(
            1,
            DB::table('academy_teaching_records')
                ->where('organization_id', $this->academy->id)
                ->where('class_session_id', $session->id)
                ->update([
                    'reviewed_at_utc' => '2027-01-10 04:00:00',
                ])
        );

        try {
            $service->generateObligation(
                $request,
                $payload
            );

            $this->fail(
                'Invalid historical payroll was accepted.'
            );
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(
                409,
                $exception->getStatusCode()
            );

            $this->assertSame(
                'No approved unreserved classes.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            0
        );

        $this->assertDatabaseCount(
            'academy_payroll_obligation_items',
            0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }

    public function test_earned_payroll_cutoff_class_after_disable_denied(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        $reviewer = $this->loginAs('owner');
        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)->assertRedirect();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'finance'],
            $owner
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $request = $this->teachingLifecycleRequest(
            $reviewer,
            'owner'
        );

        $service = app(
            AcademyPayrollSettlementService::class
        );

        $payload = [
            'organization_id' => $this->academy->id,
            'coach_profile_id' => $session->coach_profile_id,
            'month' => '2027-01',
            'currency' => 'MYR',
        ];

        $this->atTime('2027-01-10 05:00:00');

        $this->assertSame(
            1,
            DB::table('academy_class_sessions')
                ->where('organization_id', $this->academy->id)
                ->where('id', $session->id)
                ->update([
                    'ends_at_utc' => '2027-01-10 04:00:00',
                ])
        );

        try {
            $service->generateObligation(
                $request,
                $payload
            );

            $this->fail(
                'Invalid historical payroll was accepted.'
            );
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(
                409,
                $exception->getStatusCode()
            );

            $this->assertSame(
                'No approved unreserved classes.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            0
        );

        $this->assertDatabaseCount(
            'academy_payroll_obligation_items',
            0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }

    public function test_earned_payroll_cutoff_missing_review_date_denied(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        $reviewer = $this->loginAs('owner');
        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)->assertRedirect();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'finance'],
            $owner
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $request = $this->teachingLifecycleRequest(
            $reviewer,
            'owner'
        );

        $service = app(
            AcademyPayrollSettlementService::class
        );

        $payload = [
            'organization_id' => $this->academy->id,
            'coach_profile_id' => $session->coach_profile_id,
            'month' => '2027-01',
            'currency' => 'MYR',
        ];

        $this->assertSame(
            1,
            DB::table('academy_teaching_records')
                ->where('organization_id', $this->academy->id)
                ->where('class_session_id', $session->id)
                ->update([
                    'reviewed_at_utc' => null,
                ])
        );

        try {
            $service->generateObligation(
                $request,
                $payload
            );

            $this->fail(
                'Invalid historical payroll was accepted.'
            );
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(
                409,
                $exception->getStatusCode()
            );

            $this->assertSame(
                'No approved unreserved classes.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            0
        );

        $this->assertDatabaseCount(
            'academy_payroll_obligation_items',
            0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }

    public function test_earned_payroll_cutoff_never_enabled_denied(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        $reviewer = $this->loginAs('owner');
        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)->assertRedirect();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'finance'],
            $owner
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $request = $this->teachingLifecycleRequest(
            $reviewer,
            'owner'
        );

        $service = app(
            AcademyPayrollSettlementService::class
        );

        $payload = [
            'organization_id' => $this->academy->id,
            'coach_profile_id' => $session->coach_profile_id,
            'month' => '2027-01',
            'currency' => 'MYR',
        ];

        $this->assertSame(
            1,
            DB::table('academy_module_revisions')
                ->where('organization_id', $this->academy->id)
                ->where('version', 1)
                ->update([
                    'enabled_modules' => json_encode(
                        ['coaching', 'teaching', 'finance'],
                        JSON_THROW_ON_ERROR
                    ),
                ])
        );

        try {
            $service->generateObligation(
                $request,
                $payload
            );

            $this->fail(
                'Invalid historical payroll was accepted.'
            );
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(
                409,
                $exception->getStatusCode()
            );

            $this->assertSame(
                'No approved unreserved classes.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            0
        );

        $this->assertDatabaseCount(
            'academy_payroll_obligation_items',
            0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }

    public function test_earned_payroll_cutoff_disabled_gap_denied(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        $reviewer = $this->loginAs('owner');
        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)->assertRedirect();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'finance'],
            $owner
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $request = $this->teachingLifecycleRequest(
            $reviewer,
            'owner'
        );

        $service = app(
            AcademyPayrollSettlementService::class
        );

        $payload = [
            'organization_id' => $this->academy->id,
            'coach_profile_id' => $session->coach_profile_id,
            'month' => '2027-01',
            'currency' => 'MYR',
        ];

        $this->atTime('2027-01-10 06:00:00');

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->atTime('2027-01-10 08:00:00');

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'finance'],
            $owner
        );

        $this->assertSame(
            1,
            DB::table('academy_class_sessions')
                ->where('organization_id', $this->academy->id)
                ->where('id', $session->id)
                ->update([
                    'starts_at_utc' => '2027-01-10 04:00:00',
                    'ends_at_utc' => '2027-01-10 05:00:00',
                ])
        );

        $this->assertSame(
            1,
            DB::table('academy_teaching_records')
                ->where('organization_id', $this->academy->id)
                ->where('class_session_id', $session->id)
                ->update([
                    'reviewed_at_utc' => '2027-01-10 05:30:00',
                ])
        );

        try {
            $service->generateObligation(
                $request,
                $payload
            );

            $this->fail(
                'Invalid historical payroll was accepted.'
            );
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(
                409,
                $exception->getStatusCode()
            );

            $this->assertSame(
                'No approved unreserved classes.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            0
        );

        $this->assertDatabaseCount(
            'academy_payroll_obligation_items',
            0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }

    public function test_earned_payroll_cutoff_earlier_enabled_window_preserved(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        $reviewer = $this->loginAs('owner');
        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)->assertRedirect();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'finance'],
            $owner
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $request = $this->teachingLifecycleRequest(
            $reviewer,
            'owner'
        );

        $service = app(
            AcademyPayrollSettlementService::class
        );

        $payload = [
            'organization_id' => $this->academy->id,
            'coach_profile_id' => $session->coach_profile_id,
            'month' => '2027-01',
            'currency' => 'MYR',
        ];

        $this->atTime('2027-01-10 06:00:00');

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->atTime('2027-01-10 08:00:00');

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'finance'],
            $owner
        );

        $id = $service->generateObligation(
            $request,
            $payload
        );

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $id,
                'organization_id' => $this->academy->id,
                'recipient_user_id' => $coach->id,
                'category' => 'payroll',
                'currency' => 'MYR',
                'total_minor' => 5000,
                'status' => 'issued',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payroll_obligation_items',
            [
                'obligation_id' => $id,
                'class_session_id' => $session->id,
                'amount_minor' => 5000,
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        try {
            $service->generateObligation(
                $request,
                $payload
            );

            $this->fail('Duplicate salary obligation was created.');
        } catch (
            HttpExceptionInterface $exception
        ) {
            $this->assertSame(
                409,
                $exception->getStatusCode()
            );
        }

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            1
        );

        $this->assertDatabaseCount(
            'academy_payroll_obligation_items',
            1
        );

        $this->assertTeachingLifecycleRemovalBlocked('payroll');
        $this->assertTeachingLifecycleRemovalBlocked('finance');
    }

    public function test_earned_payroll_cutoff_second_enabled_window_preserved(): void
    {
        [$owner, $coach, $session] = $this->setupTeaching();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->asCoach($coach);
        $this->atTime('2027-01-10 02:30:00');

        $this->submitTeaching($session)->assertRedirect();

        $reviewer = $this->loginAs('owner');
        $this->atTime('2027-01-10 03:30:00');

        $this->reviewTeaching($session)->assertRedirect();

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'finance'],
            $owner
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $request = $this->teachingLifecycleRequest(
            $reviewer,
            'owner'
        );

        $service = app(
            AcademyPayrollSettlementService::class
        );

        $payload = [
            'organization_id' => $this->academy->id,
            'coach_profile_id' => $session->coach_profile_id,
            'month' => '2027-01',
            'currency' => 'MYR',
        ];

        $this->atTime('2027-01-10 06:00:00');

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            $owner
        );

        $this->atTime('2027-01-10 08:00:00');

        $this->configureTeachingLifecycleModules(
            ['coaching', 'teaching', 'finance'],
            $owner
        );

        $this->assertSame(
            1,
            DB::table('academy_class_sessions')
                ->where('organization_id', $this->academy->id)
                ->where('id', $session->id)
                ->update([
                    'starts_at_utc' => '2027-01-10 06:15:00',
                    'ends_at_utc' => '2027-01-10 07:00:00',
                ])
        );

        $this->assertSame(
            1,
            DB::table('academy_teaching_records')
                ->where('organization_id', $this->academy->id)
                ->where('class_session_id', $session->id)
                ->update([
                    'reviewed_at_utc' => '2027-01-10 07:30:00',
                ])
        );

        $id = $service->generateObligation(
            $request,
            $payload
        );

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $id,
                'organization_id' => $this->academy->id,
                'recipient_user_id' => $coach->id,
                'category' => 'payroll',
                'currency' => 'MYR',
                'total_minor' => 5000,
                'status' => 'issued',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payroll_obligation_items',
            [
                'obligation_id' => $id,
                'class_session_id' => $session->id,
                'amount_minor' => 5000,
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        try {
            $service->generateObligation(
                $request,
                $payload
            );

            $this->fail('Duplicate salary obligation was created.');
        } catch (
            HttpExceptionInterface $exception
        ) {
            $this->assertSame(
                409,
                $exception->getStatusCode()
            );
        }

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            1
        );

        $this->assertDatabaseCount(
            'academy_payroll_obligation_items',
            1
        );

        $this->assertTeachingLifecycleRemovalBlocked('payroll');
        $this->assertTeachingLifecycleRemovalBlocked('finance');
    }
}
