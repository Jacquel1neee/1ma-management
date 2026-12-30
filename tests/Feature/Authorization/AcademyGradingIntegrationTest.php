<?php

namespace Tests\Feature\Authorization;

use App\Models\AcademyClassSession;
use App\Models\AcademyCoachProfile;
use App\Models\AcademyGradingApplication;
use App\Models\AcademyGradingEvent;
use App\Models\AcademyGradingRule;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademyGradingApplicationService;
use App\Services\AcademyGradingAuthorization;
use App\Services\AcademyGradingEventService;
use App\Services\AcademyGradingFinance;
use App\Services\AcademyGradingResultService;
use App\Services\AcademyGradingReviewerAssignment;
use App\Services\AcademyGradingReviewService;
use App\Services\AcademyGradingRuleService;
use App\Services\AcademyMembershipBillingService;
use App\Services\OrganizationContext;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class AcademyGradingIntegrationTest extends TestCase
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

    private function setupAttendance(): array
    {
        $owner = $this->loginAs();

        $coach = $this->makeCoach();

        $profile = $this->createProfile($coach);

        $session = $this->createSession($profile);

        return [$owner, $coach, $session];
    }

    private function atTime(string $time): void
    {
        $this->travelTo(
            Carbon::parse($time, 'UTC')
        );
    }

    private function mark(
        AcademyClassSession $session,
        array $studentIds,
        string $status = 'present',
        ?string $reason = null
    ) {
        return $this->postJson(
            route('academy.attendance.save', $session->id),
            [
                'organization_id' => $this->academy->id,
                'student_ids' => $studentIds,
                'status' => $status,
                'reason' => $reason,
            ]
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

    private function submitGrading(
        $event,
        $rule,
        Student $student
    ): AcademyGradingApplication {
        return $this->applicationService()->submitByOwner(
            $this->gradingRequest(),
            (int) $this->academy->id,
            $event->id,
            $rule->id,
            $student->id
        );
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

    public function test_owner_can_complete_application_review(): void
    {
        $owner = $this->loginAs();

        [$event, $rule] = $this->gradingEvent();

        $student = $this->makeStudent();

        $application = $this->submitGrading(
            $event,
            $rule,
            $student
        );

        $this->assertSame(
            'pending',
            $application->status
        );

        $this->assertSame(
            5000,
            (int) $application->fee_minor
        );

        $this->assertNull(
            $application->invoice_id
        );

        $reviewed = $this->reviewService()->review(
            $this->gradingRequest(),
            (int) $this->academy->id,
            $application->id,
            'approved'
        );

        $this->assertSame(
            'approved',
            $reviewed->status
        );

        $this->assertSame(
            (int) $owner->id,
            (int) $reviewed->reviewed_by
        );

        $this->assertNotNull(
            $reviewed->reviewed_at
        );

        $this->assertNull(
            $reviewed->invoice_id
        );

        $this->assertSame(
            'white',
            $student->fresh()->belt_rank
        );

        $this->assertDatabaseCount(
            'academy_belt_promotions',
            0
        );

        foreach ([
            'application_submitted',
            'application_approved',
        ] as $action) {
            $this->assertDatabaseHas('audit_logs', [
                'organization_id' => $this->academy->id,
                'actor_id' => $owner->id,
                'module' => 'grading',
                'action' => $action,
            ]);
        }
    }

    public function test_duplicate_application_is_blocked(): void
    {
        $this->loginAs();

        [$event, $rule] = $this->gradingEvent();

        $student = $this->makeStudent();

        $this->submitGrading($event, $rule, $student);

        $this->assertDenied(
            409,
            fn () => $this->submitGrading(
                $event,
                $rule,
                $student
            )
        );

        $this->assertDatabaseCount(
            'academy_grading_applications',
            1
        );
    }

    public function test_external_student_is_blocked(): void
    {
        $this->loginAs();

        [$event, $rule] = $this->gradingEvent();

        $student = $this->makeStudent(
            $this->externalAcademy()
        );

        $this->assertDenied(
            404,
            fn () => $this->submitGrading(
                $event,
                $rule,
                $student
            )
        );

        $this->assertDatabaseCount(
            'academy_grading_applications',
            0
        );
    }

    public function test_draft_event_cannot_accept_applications(): void
    {
        $this->loginAs();

        [$event, $rule] = $this->gradingEvent(false);

        $student = $this->makeStudent();

        $this->assertDenied(
            409,
            fn () => $this->submitGrading(
                $event,
                $rule,
                $student
            )
        );
    }

    public function test_registration_deadline_is_enforced(): void
    {
        $this->loginAs();

        [$event, $rule] = $this->gradingEvent();

        $student = $this->makeStudent();

        $this->atTime('2027-01-25 00:00:00');

        $this->assertDenied(
            409,
            fn () => $this->submitGrading(
                $event,
                $rule,
                $student
            )
        );
    }

    public function test_closed_registration_is_enforced(): void
    {
        $this->loginAs();

        [$event, $rule] = $this->gradingEvent();

        $student = $this->makeStudent();

        $this->eventService()->closeRegistration(
            $this->gradingRequest(),
            (int) $this->academy->id,
            $event->id
        );

        $this->assertDenied(
            409,
            fn () => $this->submitGrading(
                $event,
                $rule,
                $student
            )
        );
    }

    public function test_inactive_student_is_blocked(): void
    {
        $this->loginAs();

        [$event, $rule] = $this->gradingEvent();

        $student = $this->makeStudent();

        $student->forceFill([
            'status' => 'withdrawn',
        ])->saveOrFail();

        $this->assertDenied(
            422,
            fn () => $this->submitGrading(
                $event,
                $rule,
                $student
            )
        );
    }

    public function test_wrong_belt_is_blocked(): void
    {
        $this->loginAs();

        [$event, $rule] = $this->gradingEvent();

        $student = $this->makeStudent();

        $student->forceFill([
            'belt_rank' => 'yellow',
        ])->saveOrFail();

        $this->assertDenied(
            422,
            fn () => $this->submitGrading(
                $event,
                $rule,
                $student
            )
        );
    }

    public function test_rank_change_blocks_approval(): void
    {
        $this->loginAs();

        [$event, $rule] = $this->gradingEvent();

        $student = $this->makeStudent();

        $application = $this->submitGrading(
            $event,
            $rule,
            $student
        );

        $student->forceFill([
            'belt_rank' => 'yellow',
        ])->saveOrFail();

        $this->assertDenied(
            422,
            fn () => $this->reviewService()->review(
                $this->gradingRequest(),
                (int) $this->academy->id,
                $application->id,
                'approved'
            )
        );

        $this->assertSame(
            'pending',
            $application->fresh()->status
        );
    }

    public function test_rejection_is_audited(): void
    {
        $owner = $this->loginAs();

        [$event, $rule] = $this->gradingEvent();

        $application = $this->submitGrading(
            $event,
            $rule,
            $this->makeStudent()
        );

        $reviewed = $this->reviewService()->review(
            $this->gradingRequest(),
            (int) $this->academy->id,
            $application->id,
            'rejected',
            'Student needs more practice.'
        );

        $this->assertSame(
            'rejected',
            $reviewed->status
        );

        $this->assertSame(
            'Student needs more practice.',
            $reviewed->review_reason
        );

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->academy->id,
            'actor_id' => $owner->id,
            'module' => 'grading',
            'action' => 'application_rejected',
        ]);
    }

    public function test_duplicate_review_is_blocked(): void
    {
        $this->loginAs();

        [$event, $rule] = $this->gradingEvent();

        $application = $this->submitGrading(
            $event,
            $rule,
            $this->makeStudent()
        );

        $this->reviewService()->review(
            $this->gradingRequest(),
            (int) $this->academy->id,
            $application->id,
            'approved'
        );

        $this->assertDenied(
            409,
            fn () => $this->reviewService()->review(
                $this->gradingRequest(),
                (int) $this->academy->id,
                $application->id,
                'rejected',
                'Second review'
            )
        );
    }

    public function test_admin_cannot_create_financial_rules(): void
    {
        $this->loginAs();

        [$event] = $this->gradingEvent(false);

        $this->loginAs('admin');

        $this->assertDenied(
            403,
            fn () => $this->ruleService()->create(
                $this->gradingRequest('admin'),
                (int) $this->academy->id,
                $event->id,
                [
                    'from_belt_rank' => 'yellow',
                    'from_dan' => 0,
                    'to_belt_rank' => 'green_tips',
                    'to_dan' => 0,
                    'fee_minor' => 100,
                    'currency' => 'MYR',
                ]
            )
        );
    }

    public function test_published_rules_are_locked(): void
    {
        $this->loginAs();

        [$event] = $this->gradingEvent();

        $this->assertDenied(
            409,
            fn () => $this->ruleService()->create(
                $this->gradingRequest(),
                (int) $this->academy->id,
                $event->id,
                [
                    'from_belt_rank' => 'yellow',
                    'from_dan' => 0,
                    'to_belt_rank' => 'green_tips',
                    'to_dan' => 0,
                    'fee_minor' => 5000,
                    'currency' => 'MYR',
                ]
            )
        );
    }

    public function test_insufficient_attendance_is_blocked(): void
    {
        $this->loginAs();

        [$event, $rule] = $this->gradingEvent(
            true,
            [
                'minimum_attendance' => 1,
                'attendance_lookback_days' => 30,
            ]
        );

        $student = $this->makeStudent();

        $this->expectException(
            ValidationException::class
        );

        $this->submitGrading(
            $event,
            $rule,
            $student
        );
    }

    public function test_present_attendance_counts_for_grading(): void
    {
        [, $coach, $session] = $this->setupAttendance();

        $student = $this->makeStudent();

        $this->asCoach($coach);

        $this->atTime('2027-01-10 02:30:00');

        $this->mark(
            $session,
            [$student->id],
            'present'
        )->assertRedirect();

        $this->loginAs();

        [$event, $rule] = $this->gradingEvent(
            true,
            [
                'minimum_attendance' => 1,
                'attendance_lookback_days' => 30,
            ]
        );

        $application = $this->submitGrading(
            $event,
            $rule,
            $student
        );

        $this->assertSame(
            1,
            (int) $application->attendance_count
        );
    }

    public function test_absent_attendance_does_not_count(): void
    {
        [, $coach, $session] = $this->setupAttendance();

        $student = $this->makeStudent();

        $this->asCoach($coach);

        $this->atTime('2027-01-10 02:30:00');

        $this->mark(
            $session,
            [$student->id],
            'absent'
        )->assertRedirect();

        $this->loginAs();

        [$event, $rule] = $this->gradingEvent(
            true,
            [
                'minimum_attendance' => 1,
                'attendance_lookback_days' => 30,
            ]
        );

        $this->expectException(
            ValidationException::class
        );

        $this->submitGrading(
            $event,
            $rule,
            $student
        );
    }

    public function test_grading_remains_feature_locked(): void
    {
        $this->loginAs();

        config([
            'organization.authorization_enabled' => false,
        ]);

        $this->assertDenied(
            403,
            fn () => app(
                AcademyGradingAuthorization::class
            )->context(
                $this->gradingRequest()
            )
        );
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

    public function test_grading_event_and_rule_creation_are_audited(): void
    {
        $this->loginAs('owner');

        $this->gradingEvent(false);

        $event = AcademyGradingEvent::query()
            ->firstOrFail();

        $rule = AcademyGradingRule::query()
            ->firstOrFail();

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $event->organization_id,
            'module' => 'grading',
            'action' => 'event_created',
            'subject_type' => $event->getMorphClass(),
            'subject_id' => $event->getKey(),
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $event->organization_id,
            'module' => 'grading',
            'action' => 'rule_created',
            'subject_type' => $rule->getMorphClass(),
            'subject_id' => $rule->getKey(),
        ]);

        $log = AuditLog::query()
            ->where('module', 'grading')
            ->where('action', 'rule_created')
            ->where('organization_id', $event->organization_id)
            ->where('subject_id', $rule->getKey())
            ->firstOrFail();

        $this->assertEquals(
            $rule->fee_minor,
            $log->new_values['fee_minor']
        );

        $this->assertSame(
            $rule->currency,
            $log->new_values['currency']
        );

        $this->assertNotNull($log->actor_id);
    }

    public function test_grading_publication_is_audited(): void
    {
        $this->loginAs('owner');

        $this->gradingEvent();

        $event = AcademyGradingEvent::query()
            ->firstOrFail();

        $log = AuditLog::query()
            ->where('organization_id', $event->organization_id)
            ->where('module', 'grading')
            ->where('action', 'event_published')
            ->where('subject_id', $event->getKey())
            ->firstOrFail();

        $this->assertSame(
            'draft',
            $log->old_values['status']
        );

        $this->assertSame(
            'published',
            $log->new_values['status']
        );

        $this->assertSame(
            'published',
            $event->status
        );
    }

    public function test_grading_registration_closure_is_audited(): void
    {
        $this->loginAs('owner');

        $this->gradingEvent();

        $event = AcademyGradingEvent::query()
            ->firstOrFail();

        app(AcademyGradingEventService::class)
            ->closeRegistration(
                app('request'),
                (int) $event->organization_id,
                (int) $event->getKey()
            );

        $log = AuditLog::query()
            ->where('organization_id', $event->organization_id)
            ->where('module', 'grading')
            ->where('action', 'registration_closed')
            ->where('subject_id', $event->getKey())
            ->firstOrFail();

        $this->assertSame(
            'published',
            $log->old_values['status']
        );

        $this->assertSame(
            'registration_closed',
            $log->new_values['status']
        );

        $this->assertSame(
            'registration_closed',
            $event->fresh()->status
        );
    }

    public function test_grading_event_rolls_back_if_audit_fails(): void
    {
        $this->loginAs('owner');

        $before = AcademyGradingEvent::query()
            ->count();

        $actions = config('audit.modules.grading.actions');

        config([
            'audit.modules.grading.actions' => array_values(
                array_diff($actions, ['event_created'])
            ),
        ]);

        try {
            $this->gradingEvent(false);

            $this->fail(
                'Event creation must fail when audit fails.'
            );
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame(
                'Unsupported audit action.',
                $exception->getMessage()
            );
        } finally {
            config([
                'audit.modules.grading.actions' => $actions,
            ]);
        }

        $this->assertSame(
            $before,
            AcademyGradingEvent::query()->count()
        );
    }

    public function test_grading_rule_rolls_back_if_audit_fails(): void
    {
        $this->loginAs('owner');

        $before = AcademyGradingRule::query()
            ->count();

        $actions = config('audit.modules.grading.actions');

        config([
            'audit.modules.grading.actions' => array_values(
                array_diff($actions, ['rule_created'])
            ),
        ]);

        try {
            $this->gradingEvent(false);

            $this->fail(
                'Rule creation must fail when audit fails.'
            );
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame(
                'Unsupported audit action.',
                $exception->getMessage()
            );
        } finally {
            config([
                'audit.modules.grading.actions' => $actions,
            ]);
        }

        $this->assertSame(
            $before,
            AcademyGradingRule::query()->count()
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

    public function test_parent_can_submit_linked_student(): void
    {
        $family = $this->createGradingFamily();

        $application = $this->submitParentGrading($family);

        $this->assertSame('pending', $application->status);

        $this->assertEquals(
            $family[4],
            $application->guardian_id
        );

        $this->assertEquals(
            $family[0]->id,
            $application->submitted_by
        );

        $this->assertEquals(
            $family[3]->fee_minor,
            $application->fee_minor
        );

        $this->assertNull($application->invoice_id);

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->academy->id,
            'actor_id' => $family[0]->id,
            'module' => 'grading',
            'action' => 'application_submitted',
            'subject_id' => $application->id,
        ]);
    }

    public function test_parent_cannot_submit_unrelated_student(): void
    {
        $family = $this->createGradingFamily();

        $family[1] = $this->makeStudent();

        $this->assertDenied(
            403,
            fn () => $this->submitParentGrading($family)
        );

        $this->assertDatabaseCount(
            'academy_grading_applications',
            0
        );
    }

    public function test_parent_portal_revocation_blocks_submission(): void
    {
        $family = $this->createGradingFamily();

        DB::table('guardian_student')
            ->where('guardian_id', $family[4])
            ->update(['portal_access_enabled' => false]);

        $this->assertDenied(
            403,
            fn () => $this->submitParentGrading($family)
        );
    }

    public function test_parent_cannot_duplicate_submission(): void
    {
        $family = $this->createGradingFamily();

        $this->submitParentGrading($family);

        $this->assertDenied(
            409,
            fn () => $this->submitParentGrading($family)
        );

        $this->assertDatabaseCount(
            'academy_grading_applications',
            1
        );
    }

    public function test_parent_cannot_submit_external_context(): void
    {
        [$parent, $student, $event, $rule] =
            $this->createGradingFamily();

        $external = $this->externalAcademy();

        $this->assertDenied(
            403,
            fn () => app(
                AcademyGradingApplicationService::class
            )->submitByParent(
                $this->participantRequest($parent, 'parent'),
                (int) $external->id,
                (int) $event->id,
                (int) $rule->id,
                (int) $student->id
            )
        );
    }

    public function test_parent_cannot_review_own_application(): void
    {
        $family = $this->createGradingFamily();

        $application = $this->submitParentGrading($family);

        $this->assertDenied(
            403,
            fn () => app(
                AcademyGradingReviewService::class
            )->review(
                $this->participantRequest($family[0], 'parent'),
                (int) $this->academy->id,
                (int) $application->id,
                'approved'
            )
        );

        $this->assertSame(
            'pending',
            $application->fresh()->status
        );
    }

    public function test_unassigned_coach_cannot_review_grading(): void
    {
        $application = $this->submitParentGrading(
            $this->createGradingFamily()
        );

        [$coach] = $this->gradingCoachFixture();

        $this->assertDenied(
            403,
            fn () => app(
                AcademyGradingReviewService::class
            )->review(
                $this->participantRequest($coach, 'coach'),
                (int) $this->academy->id,
                (int) $application->id,
                'approved'
            )
        );

        $this->assertSame(
            'pending',
            $application->fresh()->status
        );
    }

    public function test_owner_can_assign_and_coach_can_review(): void
    {
        $application = $this->submitParentGrading(
            $this->createGradingFamily()
        );

        [$coach, $profileId] = $this->gradingCoachFixture();

        $owner = $this->loginAs('owner');

        app(
            AcademyGradingReviewerAssignment::class
        )->assign(
            $this->participantRequest($owner, 'owner'),
            (int) $this->academy->id,
            (int) $application->id,
            (int) $profileId
        );

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->academy->id,
            'module' => 'grading',
            'action' => 'reviewer_assigned',
            'actor_id' => $owner->id,
            'subject_id' => $application->id,
        ]);

        $this->actingAs($coach);

        $reviewed = app(
            AcademyGradingReviewService::class
        )->review(
            $this->participantRequest($coach, 'coach'),
            (int) $this->academy->id,
            (int) $application->id,
            'approved'
        );

        $this->assertSame('approved', $reviewed->status);

        $this->assertEquals(
            $coach->id,
            $reviewed->reviewed_by
        );

        $this->assertNull($reviewed->invoice_id);

        $this->assertDatabaseCount(
            'academy_belt_promotions',
            0
        );
    }

    public function test_coach_cannot_assign_self(): void
    {
        $application = $this->submitParentGrading(
            $this->createGradingFamily()
        );

        [$coach, $profileId] = $this->gradingCoachFixture();

        $this->assertDenied(
            403,
            fn () => app(
                AcademyGradingReviewerAssignment::class
            )->assign(
                $this->participantRequest($coach, 'coach'),
                (int) $this->academy->id,
                (int) $application->id,
                (int) $profileId
            )
        );
    }

    public function test_revoked_reviewer_cannot_approve(): void
    {
        $application = $this->submitParentGrading(
            $this->createGradingFamily()
        );

        [$coach, $profileId] = $this->gradingCoachFixture();

        $owner = $this->loginAs('owner');

        $service = app(
            AcademyGradingReviewerAssignment::class
        );

        $request = $this->participantRequest($owner, 'owner');

        $service->assign(
            $request,
            (int) $this->academy->id,
            (int) $application->id,
            (int) $profileId
        );

        $service->assign(
            $request,
            (int) $this->academy->id,
            (int) $application->id,
            null
        );

        $this->actingAs($coach);

        $this->assertDenied(
            403,
            fn () => app(
                AcademyGradingReviewService::class
            )->review(
                $this->participantRequest($coach, 'coach'),
                (int) $this->academy->id,
                (int) $application->id,
                'approved'
            )
        );

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->academy->id,
            'module' => 'grading',
            'action' => 'reviewer_removed',
            'subject_id' => $application->id,
        ]);
    }

    public function test_parent_submission_rolls_back_on_audit_failure(): void
    {
        $family = $this->createGradingFamily();

        $actions = config('audit.modules.grading.actions');

        config([
            'audit.modules.grading.actions' => array_values(
                array_diff($actions, ['application_submitted'])
            ),
        ]);

        try {
            $this->submitParentGrading($family);

            $this->fail('Audit failure must block submission.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame(
                'Unsupported audit action.',
                $exception->getMessage()
            );
        } finally {
            config([
                'audit.modules.grading.actions' => $actions,
            ]);
        }

        $this->assertDatabaseCount(
            'academy_grading_applications',
            0
        );
    }

    private function resultFixture(
        bool $free = true,
        bool $started = true
    ): array {
        $family = $this->createGradingFamily();

        if ($free) {
            DB::table(
                'academy_grading_rules'
            )->where('id', $family[3]->id)
                ->update(['fee_minor' => 0]);
        }

        $application = $this->submitParentGrading($family);

        $owner = $this->loginAs('owner');

        $request = $this->participantRequest(
            $owner,
            'owner'
        );

        $application = app(
            AcademyGradingReviewService::class
        )->review(
            $request,
            (int) $this->academy->id,
            (int) $application->id,
            'approved'
        );

        if ($started) {
            $start = Carbon::parse(
                $family[2]->starts_at_utc,
                'UTC'
            )->addHour();

            $this->travelTo($start);
        }

        return [$owner, $application, $family[1]];
    }

    private function gradingResults(): AcademyGradingResultService
    {
        return app(
            AcademyGradingResultService::class
        );
    }

    public function test_owner_can_record_passing_result(): void
    {
        [$owner, $application, $student] =
            $this->resultFixture();

        $result = $this->gradingResults()->record(
            $this->participantRequest($owner, 'owner'),
            (int) $this->academy->id,
            (int) $application->id,
            'passed'
        );

        $this->assertSame('passed', $result->result);
        $this->assertSame('present', $result->exam_attendance);
        $this->assertEquals($owner->id, $result->result_recorded_by);

        $this->assertSame(
            'white',
            $student->fresh()->belt_rank
        );

        $this->assertDatabaseCount(
            'academy_belt_promotions',
            0
        );

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'grading',
            'action' => 'result_recorded',
            'organization_id' => $this->academy->id,
            'subject_id' => $application->id,
        ]);
    }

    public function test_passed_student_can_be_promoted_once(): void
    {
        [$owner, $application, $student] =
            $this->resultFixture();

        $request = $this->participantRequest($owner, 'owner');

        $this->gradingResults()->record(
            $request,
            $this->academy->id,
            $application->id,
            'passed'
        );

        $promoted = $this->gradingResults()->promote(
            $request,
            $this->academy->id,
            $application->id
        );

        $this->assertSame(
            $application->to_belt_rank,
            $promoted->belt_rank
        );

        $this->assertDatabaseHas('academy_belt_promotions', [
            'organization_id' => $this->academy->id,
            'grading_application_id' => $application->id,
            'student_id' => $student->id,
            'from_belt_rank' => $application->from_belt_rank,
            'to_belt_rank' => $application->to_belt_rank,
            'promoted_by' => $owner->id,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'grading',
            'action' => 'belt_promoted',
            'organization_id' => $this->academy->id,
            'subject_id' => $student->id,
        ]);

        $this->assertDenied(
            409,
            fn () => $this->gradingResults()->promote(
                $request,
                $this->academy->id,
                $application->id
            )
        );

        $this->assertDatabaseCount(
            'academy_belt_promotions',
            1
        );
    }

    public function test_failed_student_cannot_be_promoted(): void
    {
        [$owner, $application] = $this->resultFixture();

        $request = $this->participantRequest($owner, 'owner');

        $this->gradingResults()->record(
            $request,
            $this->academy->id,
            $application->id,
            'failed'
        );

        $this->assertDenied(
            409,
            fn () => $this->gradingResults()->promote(
                $request,
                $this->academy->id,
                $application->id
            )
        );
    }

    public function test_absent_student_cannot_be_promoted(): void
    {
        [$owner, $application] = $this->resultFixture();

        $request = $this->participantRequest($owner, 'owner');

        $record = $this->gradingResults()->record(
            $request,
            $this->academy->id,
            $application->id,
            'absent'
        );

        $this->assertSame('absent', $record->exam_attendance);

        $this->assertDenied(
            409,
            fn () => $this->gradingResults()->promote(
                $request,
                $this->academy->id,
                $application->id
            )
        );
    }

    public function test_result_cannot_be_recorded_before_exam(): void
    {
        [$owner, $application] =
            $this->resultFixture(true, false);

        $this->assertDenied(
            409,
            fn () => $this->gradingResults()->record(
                $this->participantRequest($owner, 'owner'),
                $this->academy->id,
                $application->id,
                'passed'
            )
        );
    }

    public function test_result_cannot_be_overwritten(): void
    {
        [$owner, $application] = $this->resultFixture();

        $request = $this->participantRequest($owner, 'owner');

        $this->gradingResults()->record(
            $request,
            $this->academy->id,
            $application->id,
            'failed'
        );

        $this->assertDenied(
            409,
            fn () => $this->gradingResults()->record(
                $request,
                $this->academy->id,
                $application->id,
                'passed'
            )
        );

        $this->assertSame(
            'failed',
            $application->fresh()->result
        );
    }

    public function test_invalid_grading_result_is_rejected(): void
    {
        [$owner, $application] = $this->resultFixture();

        $this->assertDenied(
            422,
            fn () => $this->gradingResults()->record(
                $this->participantRequest($owner, 'owner'),
                $this->academy->id,
                $application->id,
                'promoted'
            )
        );
    }

    public function test_paid_exam_requires_finance_clearance(): void
    {
        [$owner, $application] =
            $this->resultFixture(false);

        $this->assertGreaterThan(
            0,
            $application->fee_minor
        );

        $this->assertDenied(
            409,
            fn () => $this->gradingResults()->record(
                $this->participantRequest($owner, 'owner'),
                $this->academy->id,
                $application->id,
                'passed'
            )
        );
    }

    public function test_unassigned_coach_cannot_record_result(): void
    {
        [, $application] = $this->resultFixture();

        [$coach] = $this->gradingCoachFixture();

        $this->assertDenied(
            403,
            fn () => $this->gradingResults()->record(
                $this->participantRequest($coach, 'coach'),
                $this->academy->id,
                $application->id,
                'passed'
            )
        );
    }

    public function test_coach_cannot_perform_final_promotion(): void
    {
        [$owner, $application] = $this->resultFixture();

        $this->gradingResults()->record(
            $this->participantRequest($owner, 'owner'),
            $this->academy->id,
            $application->id,
            'passed'
        );

        [$coach] = $this->gradingCoachFixture();

        $this->assertDenied(
            403,
            fn () => $this->gradingResults()->promote(
                $this->participantRequest($coach, 'coach'),
                $this->academy->id,
                $application->id
            )
        );
    }

    public function test_parent_cannot_record_results(): void
    {
        [, $application] = $this->resultFixture();

        $parent = $this->loginAs('parent');

        $this->assertDenied(
            403,
            fn () => $this->gradingResults()->record(
                $this->participantRequest($parent, 'parent'),
                $this->academy->id,
                $application->id,
                'passed'
            )
        );
    }

    public function test_rank_change_blocks_final_promotion(): void
    {
        [$owner, $application, $student] =
            $this->resultFixture();

        $request = $this->participantRequest($owner, 'owner');

        $this->gradingResults()->record(
            $request,
            $this->academy->id,
            $application->id,
            'passed'
        );

        $student->forceFill([
            'belt_rank' => $application->to_belt_rank,
        ])->saveOrFail();

        $this->assertDenied(
            409,
            fn () => $this->gradingResults()->promote(
                $request,
                $this->academy->id,
                $application->id
            )
        );

        $this->assertDatabaseCount(
            'academy_belt_promotions',
            0
        );
    }

    public function test_external_context_cannot_record_result(): void
    {
        [$owner, $application] = $this->resultFixture();

        $external = $this->externalAcademy();

        $this->assertDenied(
            403,
            fn () => $this->gradingResults()->record(
                $this->participantRequest($owner, 'owner'),
                $external->id,
                $application->id,
                'passed'
            )
        );
    }

    public function test_promotion_rolls_back_if_audit_fails(): void
    {
        [$owner, $application, $student] =
            $this->resultFixture();

        $request = $this->participantRequest($owner, 'owner');

        $this->gradingResults()->record(
            $request,
            $this->academy->id,
            $application->id,
            'passed'
        );

        $actions = config('audit.modules.grading.actions');

        config([
            'audit.modules.grading.actions' => array_values(
                array_diff($actions, ['belt_promoted'])
            ),
        ]);

        try {
            $this->gradingResults()->promote(
                $request,
                $this->academy->id,
                $application->id
            );

            $this->fail('Promotion must roll back.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame(
                'Unsupported audit action.',
                $exception->getMessage()
            );
        } finally {
            config([
                'audit.modules.grading.actions' => $actions,
            ]);
        }

        $this->assertSame(
            $application->from_belt_rank,
            $student->fresh()->belt_rank
        );

        $this->assertDatabaseCount(
            'academy_belt_promotions',
            0
        );
    }

    public function test_assigned_coach_can_record_examination_result(): void
    {
        $family = $this->createGradingFamily();

        DB::table(
            'academy_grading_rules'
        )->where('id', $family[3]->id)
            ->update(['fee_minor' => 0]);

        $application = $this->submitParentGrading($family);

        [$coach, $profileId] = $this->gradingCoachFixture();

        $owner = $this->loginAs('owner');

        $ownerRequest = $this->participantRequest(
            $owner,
            'owner'
        );

        app(
            AcademyGradingReviewerAssignment::class
        )->assign(
            $ownerRequest,
            (int) $this->academy->id,
            (int) $application->id,
            (int) $profileId
        );

        $this->actingAs($coach);

        $coachRequest = $this->participantRequest(
            $coach,
            'coach'
        );

        app(
            AcademyGradingReviewService::class
        )->review(
            $coachRequest,
            (int) $this->academy->id,
            (int) $application->id,
            'approved'
        );

        $this->travelTo(
            Carbon::parse(
                $family[2]->starts_at_utc,
                'UTC'
            )->addHour()
        );

        $result = app(
            AcademyGradingResultService::class
        )->record(
            $coachRequest,
            (int) $this->academy->id,
            (int) $application->id,
            'passed'
        );

        $this->assertSame(
            'passed',
            $result->result
        );

        $this->assertSame(
            'present',
            $result->exam_attendance
        );

        $this->assertEquals(
            $coach->id,
            $result->result_recorded_by
        );

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->academy->id,
            'actor_id' => $coach->id,
            'module' => 'grading',
            'action' => 'result_recorded',
            'subject_id' => $application->id,
        ]);

        $this->assertDatabaseCount(
            'academy_belt_promotions',
            0
        );

        $this->assertSame(
            $application->from_belt_rank,
            $family[1]->fresh()->belt_rank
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

    public function test_grading_fee_invoice_is_unique_and_does_not_consume_registration(): void
    {
        [$family,$a,$owner,$request,$membership,$day] = $this->financeFamily();
        $org = (int) $a->organization_id;
        $approved = app(AcademyGradingReviewService::class)->review($request, $org, $a->id, 'approved');
        $this->assertNotNull($approved->invoice_id);
        $id = app(AcademyGradingFinance::class)->retry($request, $org, $a->id);
        $this->assertEquals($approved->invoice_id, $id);
        $this->assertDatabaseHas('academy_invoices', ['organization_id' => $org, 'id' => $id, 'status' => 'issued',
            'membership_id' => $membership, 'student_id' => $a->student_id, 'total_minor' => $a->fee_minor, 'billing_key' => 'grading:'.$a->id]);
        $this->assertDatabaseHas('academy_invoice_items', ['invoice_id' => $id, 'item_type' => 'grading', 'amount_minor' => $a->fee_minor]);
        $this->assertDatabaseHas('audit_logs', ['organization_id' => $org, 'action' => 'invoice_issued', 'subject_id' => $a->id]);
        foreach (['application_submitted', 'application_approved', 'invoice_issued'] as $event) {
            $this->assertSame(1, DB::table('academy_notifications')->where('organization_id', $org)
                ->where('user_id', $family[0]->id)->where('event_key', "grading:$a->id:$event")->count());
        }
        $normal = app(AcademyMembershipBillingService::class)->issue($org, $membership, $owner->id, $day, $day, 7);
        $this->assertDatabaseHas('academy_invoice_items', ['invoice_id' => $normal, 'item_type' => 'registration', 'amount_minor' => 5000]);
        $this->assertDatabaseHas('academy_invoices', ['id' => $normal, 'total_minor' => 18000]);
    }

    public function test_grading_paid_flag_without_receipts_does_not_clear_exam(): void
    {
        [$family,$a,$owner,$request] = $this->financeFamily();
        $org = (int) $a->organization_id;
        $approved = app(AcademyGradingReviewService::class)->review($request, $org, $a->id, 'approved');
        $this->assertNotNull($approved->invoice_id);
        DB::table('academy_invoices')->where('id', $approved->invoice_id)->update(['status' => 'paid']);
        $this->travelTo(Carbon::parse($family[2]->starts_at_utc, 'UTC')->addHour());
        $this->assertDenied(409, fn () => $this->gradingResults()->record($request, $org, $a->id, 'passed'));
        $this->assertNull($a->fresh()->result);
    }

    public function test_grading_invoice_failure_rolls_back_review(): void
    {
        [$family,$a,$owner,$request] = $this->financeFamily();
        $actions = config('audit.modules.grading.actions');
        config(['audit.modules.grading.actions' => array_diff($actions, ['invoice_issued'])]);
        try {
            app(AcademyGradingReviewService::class)->review($request, $a->organization_id, $a->id, 'approved');
            $this->fail('Invoice audit failure expected.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Unsupported audit action.', $e->getMessage());
        } finally {
            config(['audit.modules.grading.actions' => $actions]);
        }
        $this->assertSame('pending', $a->fresh()->status);
        $this->assertNull($a->fresh()->invoice_id);
        $this->assertDatabaseMissing('academy_invoices', ['organization_id' => $a->organization_id, 'billing_key' => 'grading:'.$a->id]);
        $this->assertDatabaseMissing('academy_notifications', ['organization_id' => $a->organization_id, 'event_key' => "grading:$a->id:application_approved"]);
    }

    public function test_grading_rejection_skips_invoice_and_revoked_guardian(): void
    {
        [$family,$a,$owner,$request] = $this->financeFamily();
        DB::table('guardian_student')->where('guardian_id', $family[4])->update(['portal_access_enabled' => false]);
        app(AcademyGradingReviewService::class)->review($request, $a->organization_id, $a->id, 'rejected', 'Not ready');
        $this->assertNull($a->fresh()->invoice_id);
        $this->assertDatabaseMissing('academy_notifications', ['organization_id' => $a->organization_id, 'user_id' => $family[0]->id, 'event_key' => "grading:$a->id:application_rejected"]);
        $this->assertDatabaseHas('academy_notifications', ['organization_id' => $a->organization_id, 'user_id' => $owner->id, 'event_key' => "grading:$a->id:application_rejected"]);
    }

    public function test_free_grading_notifies_result_and_promotion_without_invoice(): void
    {
        [$owner,$a] = $this->resultFixture();
        $request = $this->participantRequest($owner, 'owner');
        $this->gradingResults()->record($request, $a->organization_id, $a->id, 'passed');
        $this->gradingResults()->promote($request, $a->organization_id, $a->id);
        $this->assertNull($a->fresh()->invoice_id);
        foreach (['result_recorded', 'belt_promoted'] as $event) {
            $this->assertDatabaseHas('academy_notifications', ['organization_id' => $a->organization_id, 'user_id' => $a->submitted_by, 'event_key' => "grading:$a->id:$event"]);
        }
    }

    public function test_grading_management_ui_is_locked(): void
    {
        $this->loginAs('owner');

        config(['grading.management_enabled' => false]);

        $this->get(
            route('academy.grading.index')
        )->assertNotFound();
    }

    public function test_owner_can_open_grading_management_ui(): void
    {
        $this->loginAs('owner');

        config(['grading.management_enabled' => true]);

        $this->get(
            route('academy.grading.index')
        )->assertOk()
            ->assertViewIs('academy.grading.index');
    }

    public function test_admin_can_open_grading_management_ui(): void
    {
        $this->loginAs('admin');

        config(['grading.management_enabled' => true]);

        $this->get(
            route('academy.grading.index')
        )->assertOk()
            ->assertViewIs('academy.grading.index');
    }

    public function test_parent_cannot_enter_grading_management_ui(): void
    {
        $this->loginAs('parent');

        config(['grading.management_enabled' => true]);

        $this->get(
            route('academy.grading.index')
        )->assertForbidden();
    }

    public function test_coach_cannot_enter_owner_grading_management(): void
    {
        $this->loginAs('coach');

        config(['grading.management_enabled' => true]);

        $this->get(
            route('academy.grading.index')
        )->assertForbidden();
    }

    public function test_owner_can_create_grading_event_over_http(): void
    {
        $this->loginAs('owner');

        config(['grading.management_enabled' => true]);

        $this->atTime('2027-01-01 00:00:00');

        $this->post(
            route('academy.grading.events.store'),
            [
                'organization_id' => $this->academy->id,
                'title' => 'March Grading',
                'venue' => 'Sungai Long',
                'starts_at' => '2027-03-15T10:00',
                'registration_closes_at' => '2027-03-10T18:00',
            ]
        )->assertRedirect(
            route('academy.grading.index')
        );

        $this->assertDatabaseHas('academy_grading_events', [
            'organization_id' => $this->academy->id,
            'title' => 'March Grading',
            'status' => 'draft',
            'starts_at_utc' => '2027-03-15 02:00:00',
            'registration_closes_at_utc' => '2027-03-10 10:00:00',
        ]);
    }

    public function test_grading_http_rejects_external_context(): void
    {
        $this->loginAs('owner');

        config(['grading.management_enabled' => true]);

        $external = $this->externalAcademy();

        $this->post(
            route('academy.grading.events.store'),
            [
                'organization_id' => $external->id,
                'title' => 'External Event',
                'starts_at' => '2027-03-15T10:00',
                'registration_closes_at' => '2027-03-10T18:00',
            ]
        )->assertForbidden();

        $this->assertDatabaseMissing(
            'academy_grading_events',
            ['title' => 'External Event']
        );
    }

    public function test_admin_cannot_add_grading_fee_over_http(): void
    {
        $this->loginAs('admin');

        config(['grading.management_enabled' => true]);

        $this->post(
            route('academy.grading.rules.store', 999999),
            [
                'organization_id' => $this->academy->id,
                'fee' => '100.00',
            ]
        )->assertForbidden();
    }

    public function test_owner_can_add_grading_rule_over_http(): void
    {
        $this->loginAs('owner');

        config(['grading.management_enabled' => true]);

        [$event] = $this->gradingEvent(false);

        $this->post(
            route('academy.grading.rules.store', $event->id),
            [
                'organization_id' => $this->academy->id,
                'from_belt_rank' => 'yellow_tips',
                'to_belt_rank' => 'yellow',
                'from_dan' => 0,
                'to_dan' => 0,
                'fee' => '85.50',
            ]
        )->assertRedirect(
            route('academy.grading.index')
        );

        $this->assertDatabaseHas('academy_grading_rules', [
            'organization_id' => $this->academy->id,
            'grading_event_id' => $event->id,
            'fee_minor' => 8550,
            'currency' => 'MYR',
        ]);
    }

    public function test_admin_ui_does_not_expose_examination_fee(): void
    {
        $this->loginAs('owner');

        config(['grading.management_enabled' => true]);

        $this->gradingEvent(false);

        $this->flushSession();

        $this->loginAs('admin');

        $this->get(
            route('academy.grading.index')
        )->assertOk()
            ->assertDontSee('MYR 50.00')
            ->assertDontSee('name="fee"', false);
    }

    public function test_grading_parent_portal_http_locked(): void
    {
        $this->loginAs('parent');

        config(['grading.parent_enabled' => false]);

        $this->get(
            route('academy.grading.parent')
        )->assertNotFound();
    }

    public function test_grading_parent_can_view_linked_student(): void
    {
        [$parent, $student] = $this->createGradingFamily();

        $this->actingAs($parent);

        config(['grading.parent_enabled' => true]);

        $this->get(
            route('academy.grading.parent')
        )->assertOk()
            ->assertSee($student->name);
    }

    public function test_grading_parent_can_register_over_http(): void
    {
        [$parent, $student, $event, $rule] =
            $this->createGradingFamily();

        $this->actingAs($parent);

        config(['grading.parent_enabled' => true]);

        $this->post(
            route('academy.grading.apply'),
            [
                'organization_id' => $this->academy->id,
                'student_id' => $student->id,
                'event_id' => $event->id,
                'rule_id' => $rule->id,
            ]
        )->assertRedirect(
            route('academy.grading.parent')
        );

        $this->assertDatabaseHas(
            'academy_grading_applications',
            [
                'organization_id' => $this->academy->id,
                'student_id' => $student->id,
                'submitted_by' => $parent->id,
                'status' => 'pending',
            ]
        );
    }

    public function test_grading_parent_http_rejects_unrelated_student(): void
    {
        [$parent, $student, $event, $rule] =
            $this->createGradingFamily();

        $other = $this->makeStudent();

        $this->actingAs($parent);

        config(['grading.parent_enabled' => true]);

        $this->post(
            route('academy.grading.apply'),
            [
                'organization_id' => $this->academy->id,
                'student_id' => $other->id,
                'event_id' => $event->id,
                'rule_id' => $rule->id,
            ]
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_grading_applications',
            0
        );
    }

    public function test_grading_owner_can_open_review_page(): void
    {
        $this->loginAs('owner');

        config(['grading.workflow_enabled' => true]);

        $this->get(
            route('academy.grading.review')
        )->assertOk();
    }

    public function test_grading_parent_cannot_open_review_page(): void
    {
        $this->loginAs('parent');

        config(['grading.workflow_enabled' => true]);

        $this->get(
            route('academy.grading.review')
        )->assertForbidden();
    }

    public function test_grading_admin_cannot_open_review_page(): void
    {
        $this->loginAs('admin');

        config(['grading.workflow_enabled' => true]);

        $this->get(
            route('academy.grading.review')
        )->assertForbidden();
    }

    public function test_grading_coach_cannot_assign_via_http(): void
    {
        $this->loginAs('coach');

        config(['grading.workflow_enabled' => true]);

        $this->post(
            route('academy.grading.assign', 999999),
            [
                'organization_id' => $this->academy->id,
                'coach_profile_id' => 1,
            ]
        )->assertForbidden();
    }

    public function test_grading_coach_cannot_promote_via_http(): void
    {
        $this->loginAs('coach');

        config(['grading.workflow_enabled' => true]);

        $this->post(
            route('academy.grading.promote', 999999),
            [
                'organization_id' => $this->academy->id,
                'confirm' => 1,
            ]
        )->assertForbidden();
    }

    public function test_grading_owner_can_approve_via_http(): void
    {
        $application = $this->submitParentGrading(
            $this->createGradingFamily()
        );

        $this->flushSession();
        $this->loginAs('owner');

        config(['grading.workflow_enabled' => true]);

        $this->post(
            route('academy.grading.decision', $application->id),
            [
                'organization_id' => $this->academy->id,
                'decision' => 'approved',
            ]
        )->assertRedirect(
            route('academy.grading.review')
        );

        $this->assertSame(
            'approved',
            $application->fresh()->status
        );
    }

    public function test_grading_rejection_requires_reason_over_http(): void
    {
        $application = $this->submitParentGrading(
            $this->createGradingFamily()
        );

        $this->flushSession();
        $this->loginAs('owner');

        config(['grading.workflow_enabled' => true]);

        $this->post(
            route('academy.grading.decision', $application->id),
            [
                'organization_id' => $this->academy->id,
                'decision' => 'rejected',
                'reason' => '',
            ]
        )->assertSessionHasErrors('reason');

        $this->assertSame(
            'pending',
            $application->fresh()->status
        );
    }

    public function test_grading_workflow_rejects_external_context(): void
    {
        $this->loginAs('owner');

        $external = $this->externalAcademy();

        config(['grading.workflow_enabled' => true]);

        $this->post(
            route('academy.grading.decision', 999999),
            [
                'organization_id' => $external->id,
                'decision' => 'approved',
            ]
        )->assertForbidden();
    }
}
