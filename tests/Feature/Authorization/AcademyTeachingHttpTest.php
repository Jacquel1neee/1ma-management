<?php

namespace Tests\Feature\Authorization;

use App\Models\AcademyClassSession;
use App\Models\AcademyCoachProfile;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\User;
use App\Services\OrganizationContext;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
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
}
