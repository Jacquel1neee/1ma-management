<?php

namespace Tests\Feature\Authorization;

use App\Models\AcademyClassSession;
use App\Models\AcademyCoachProfile;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\User;
use App\Services\OrganizationContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AcademyCoachingHttpTest extends TestCase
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

    public function test_owner_can_open_coaching_page(): void
    {
        $this->loginAs();

        $this->get(route('academy.coaching.index'))
            ->assertOk()
            ->assertSee('Coach &amp; Class Management', false);
    }

    public function test_owner_can_save_coach_profile(): void
    {
        $owner = $this->loginAs();

        $profile = $this->createProfile(
            $this->makeCoach(),
            '50.25'
        );

        $this->assertSame(
            5025,
            $profile->rate_minor
        );

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->academy->id,
            'actor_id' => $owner->id,
            'module' => 'coaching',
            'action' => 'profile_saved',
        ]);
    }

    public function test_coach_profile_is_unique_per_academy(): void
    {
        $this->loginAs();

        $coach = $this->makeCoach();

        $first = $this->createProfile($coach);
        $updated = $this->createProfile($coach, '60.00');

        $this->assertSame($first->id, $updated->id);
        $this->assertSame(6000, $updated->rate_minor);

        $this->assertDatabaseCount(
            'academy_coach_profiles',
            1
        );
    }

    public function test_owner_cannot_configure_external_coach(): void
    {
        $this->loginAs();

        $coach = $this->makeCoach(
            $this->externalAcademy()
        );

        $this->postJson(
            route('academy.coaching.coaches.save'),
            $this->coachData($coach)
        )->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_coach_profiles',
            0
        );
    }

    public function test_admin_cannot_set_salary_rate(): void
    {
        $this->loginAs('admin');

        $this->postJson(
            route('academy.coaching.coaches.save'),
            $this->coachData($this->makeCoach())
        )->assertForbidden();
    }

    public function test_coach_cannot_change_own_salary(): void
    {
        $coach = $this->makeCoach();

        $this->asCoach($coach);

        $this->postJson(
            route('academy.coaching.coaches.save'),
            $this->coachData($coach)
        )->assertForbidden();
    }

    public function test_invalid_negative_rate_is_rejected(): void
    {
        $this->loginAs();

        $this->postJson(
            route('academy.coaching.coaches.save'),
            $this->coachData($this->makeCoach(), '-50')
        )->assertUnprocessable()
            ->assertJsonValidationErrors('rate');
    }

    public function test_stale_organization_context_is_denied(): void
    {
        $this->loginAs();

        $data = $this->coachData($this->makeCoach());

        $data['organization_id'] =
            $this->externalAcademy()->id;

        $this->postJson(
            route('academy.coaching.coaches.save'),
            $data
        )->assertForbidden();
    }

    public function test_owner_can_schedule_class_with_rate_snapshot(): void
    {
        $this->loginAs();

        $profile = $this->createProfile(
            $this->makeCoach()
        );

        $session = $this->createSession($profile);

        $this->assertSame(
            5000,
            $session->rate_snapshot_minor
        );

        $this->assertSame(
            '2027-01-10 02:00:00',
            $session->starts_at_utc
        );

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'coaching',
            'action' => 'session_scheduled',
            'organization_id' => $this->academy->id,
        ]);
    }

    public function test_rate_update_does_not_change_existing_class_snapshot(): void
    {
        $this->loginAs();

        $coach = $this->makeCoach();

        $profile = $this->createProfile($coach);

        $session = $this->createSession($profile);

        $this->createProfile($coach, '65.00');

        $this->assertSame(
            5000,
            $session->fresh()->rate_snapshot_minor
        );
    }

    public function test_duplicate_overlapping_class_is_rejected(): void
    {
        $this->loginAs();

        $profile = $this->createProfile(
            $this->makeCoach()
        );

        $this->createSession($profile);

        $this->postJson(
            route('academy.coaching.sessions.create'),
            $this->scheduleData($profile)
        )->assertStatus(409);

        $this->assertDatabaseCount(
            'academy_class_sessions',
            1
        );
    }

    public function test_class_end_must_follow_start(): void
    {
        $this->loginAs();

        $profile = $this->createProfile(
            $this->makeCoach()
        );

        $data = $this->scheduleData($profile);
        $data['ends_at'] = '2027-01-10T09:00';

        $this->postJson(
            route('academy.coaching.sessions.create'),
            $data
        )->assertUnprocessable();
    }

    public function test_owner_can_cancel_class_without_deleting_history(): void
    {
        $this->loginAs();

        $profile = $this->createProfile(
            $this->makeCoach()
        );

        $session = $this->createSession($profile);

        $this->post(
            route(
                'academy.coaching.sessions.cancel',
                $session->id
            ),
            ['organization_id' => $this->academy->id]
        )->assertRedirect();

        $this->assertSame(
            'cancelled',
            $session->fresh()->status
        );

        $this->assertDatabaseCount(
            'academy_class_sessions',
            1
        );
    }

    public function test_admin_schedule_does_not_include_salary(): void
    {
        $this->loginAs();

        $profile = $this->createProfile(
            $this->makeCoach(),
            '87.65'
        );

        $this->createSession($profile);

        $this->loginAs('admin');

        $this->get(route('academy.coaching.index'))
            ->assertOk()
            ->assertViewHas(
                'profiles',
                fn ($profiles) => $profiles->isEmpty()
            )
            ->assertViewHas(
                'sessions',
                fn ($sessions) => $sessions->total() === 1
                    && ! property_exists(
                        $sessions->items()[0],
                        'rate_snapshot_minor'
                    )
            )
            ->assertDontSee('87.65');
    }

    public function test_coach_only_sees_own_classes_and_rate(): void
    {
        $this->loginAs();

        $coach = $this->makeCoach();

        $own = $this->createProfile(
            $coach,
            '50.00'
        );

        $other = $this->createProfile(
            $this->makeCoach(),
            '99.99'
        );

        $this->createSession($own, 'My class');
        $this->createSession($other, 'Other private class');

        $this->asCoach($coach);

        $this->get(route('academy.coaching.index'))
            ->assertOk()
            ->assertSee('My class')
            ->assertDontSee('Other private class')
            ->assertDontSee('99.99')
            ->assertViewHas(
                'sessions',
                fn ($sessions) => $sessions->total() === 1
            );
    }

    public function test_coaching_remains_feature_locked(): void
    {
        $this->loginAs();

        config([
            'organization.authorization_enabled' => false,
        ]);

        $this->get(
            route('academy.coaching.index')
        )->assertNotFound();
    }

    public function test_developer_cannot_enter_coaching(): void
    {
        $developer = User::factory()->create();

        $developer->assignRole('developer');

        $this->actingAs($developer);

        $this->getJson(
            route('academy.coaching.index')
        )->assertForbidden();
    }

    public function test_admin_can_schedule_academy_class(): void
    {
        $this->loginAs();

        $profile = $this->createProfile(
            $this->makeCoach()
        );

        $admin = $this->loginAs('admin');

        $session = $this->createSession(
            $profile,
            'Admin scheduled class'
        );

        $this->assertSame(
            $admin->id,
            $session->created_by
        );

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->academy->id,
            'actor_id' => $admin->id,
            'module' => 'coaching',
            'action' => 'session_scheduled',
        ]);
    }

    public function test_admin_can_cancel_class_for_public_holiday(): void
    {
        $this->loginAs();

        $profile = $this->createProfile(
            $this->makeCoach()
        );

        $session = $this->createSession($profile);

        $admin = $this->loginAs('admin');

        $this->post(
            route(
                'academy.coaching.sessions.cancel',
                $session->id
            ),
            [
                'organization_id' => $this->academy->id,
                'reason' => 'Public Holiday',
            ]
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $fresh = $session->fresh();

        $this->assertSame(
            'cancelled',
            $fresh->status
        );

        $this->assertSame(
            'Public Holiday',
            $fresh->cancellation_reason
        );

        $this->assertSame(
            $admin->id,
            $fresh->cancelled_by
        );

        $this->assertNotNull(
            $fresh->cancelled_at
        );

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $admin->id,
            'module' => 'coaching',
            'action' => 'session_cancelled',
        ]);
    }

    public function test_admin_coach_selection_never_contains_salary(): void
    {
        $this->loginAs();

        $this->createProfile(
            $this->makeCoach(),
            '98.76'
        );

        $this->loginAs('admin');

        $this->get(
            route('academy.coaching.index')
        )->assertOk()
            ->assertSee('Schedule class')
            ->assertDontSee('98.76')
            ->assertViewHas(
                'scheduleCoaches',
                fn ($coaches) => $coaches->count() === 1
                    && ! property_exists(
                        $coaches->first(),
                        'rate_minor'
                    )
            );
    }

    public function test_coach_cannot_schedule_class(): void
    {
        $this->loginAs();

        $coach = $this->makeCoach();

        $profile = $this->createProfile($coach);

        $this->asCoach($coach);

        $this->postJson(
            route('academy.coaching.sessions.create'),
            $this->scheduleData($profile)
        )->assertForbidden();
    }

    public function test_coach_cannot_cancel_own_class(): void
    {
        $this->loginAs();

        $coach = $this->makeCoach();

        $profile = $this->createProfile($coach);

        $session = $this->createSession($profile);

        $this->asCoach($coach);

        $this->postJson(
            route(
                'academy.coaching.sessions.cancel',
                $session->id
            ),
            [
                'organization_id' => $this->academy->id,
                'reason' => 'Unauthorized cancellation',
            ]
        )->assertForbidden();

        $this->assertSame(
            'scheduled',
            $session->fresh()->status
        );
    }

    public function test_admin_cannot_use_external_organization_context(): void
    {
        $this->loginAs();

        $profile = $this->createProfile(
            $this->makeCoach()
        );

        $session = $this->createSession($profile);

        $this->loginAs('admin');

        $external = $this->externalAcademy();

        $this->postJson(
            route(
                'academy.coaching.sessions.cancel',
                $session->id
            ),
            [
                'organization_id' => $external->id,
                'reason' => 'Forged context',
            ]
        )->assertForbidden();

        $this->assertSame(
            'scheduled',
            $session->fresh()->status
        );
    }
}
