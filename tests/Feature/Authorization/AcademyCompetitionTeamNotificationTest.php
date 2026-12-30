<?php

namespace Tests\Feature\Authorization;

use App\Models\AcademyCompetition;
use App\Models\AcademyCompetitionRegistration;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademyCompetitionEligibility;
use App\Services\AcademyCompetitionRegistrationService;
use App\Services\AcademyCompetitionService;
use App\Services\AcademyCompetitionTeamNotifications;
use App\Services\AcademyCompetitionTeamPortal;
use App\Services\AcademyCompetitionTeamService;
use App\Services\OrganizationContext;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class AcademyCompetitionTeamNotificationTest extends TestCase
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

    private function portal(): AcademyCompetitionTeamPortal
    {
        return app(AcademyCompetitionTeamPortal::class);
    }

    private function parentContextForTeam(array $fixture)
    {
        $parent = $fixture[0][0];

        $this->actingAs($parent);

        return $this->participantRequest(
            $parent,
            'parent'
        );
    }

    public function test_parent_receives_team_invitation(): void
    {
        $fixture = $this->teamFixture();

        $member = $this->inviteFixture($fixture);

        $this->assertDatabaseHas('academy_notifications', [
            'organization_id' => $this->academy->id,
            'user_id' => $fixture[0][0]->id,
            'module' => 'competitions',
            'event_type' => 'team_invited',
            'event_key' => 'competition-team:'.$member->id.':team_invited',
        ]);
    }

    public function test_parent_sees_child_team(): void
    {
        $fixture = $this->teamFixture();

        $this->inviteFixture($fixture);

        $request = $this->parentContextForTeam($fixture);

        $items = $this->portal()->teams(
            $request,
            $this->academy->id
        );

        $this->assertSame(1, $items->total());

        $this->assertSame(
            'Team Alpha',
            $items->first()->team_name
        );

        $this->assertEquals(
            $fixture[0][1]->id,
            $items->first()->student_id
        );
    }

    public function test_other_parent_cannot_see_team(): void
    {
        $fixture = $this->teamFixture();

        $this->inviteFixture($fixture);

        $other = $this->loginAs('parent');

        $request = $this->participantRequest($other, 'parent');

        $this->assertSame(
            0,
            $this->portal()->teams(
                $request,
                $this->academy->id
            )->total()
        );

        $this->assertSame(
            0,
            $this->portal()->inbox(
                $request,
                $this->academy->id
            )['unread']
        );
    }

    public function test_parent_team_view_excludes_private_fields(): void
    {
        $fixture = $this->teamFixture();

        $this->inviteFixture($fixture);

        $item = $this->portal()->teams(
            $this->parentContextForTeam($fixture),
            $this->academy->id
        )->first();

        foreach ([
            'weight_g',
            'fee_minor',
            'confirmed_by',
            'invited_by',
        ] as $field) {
            $this->assertFalse(property_exists($item, $field));
        }
    }

    public function test_team_invitation_read_is_idempotent(): void
    {
        $fixture = $this->teamFixture();

        $this->inviteFixture($fixture);

        $request = $this->parentContextForTeam($fixture);

        $portal = $this->portal();
        $org = $this->academy->id;

        $inbox = $portal->inbox($request, $org);

        $this->assertSame(1, $inbox['unread']);

        $id = $inbox['notifications']->first()->id;

        $portal->markRead($request, $org, $id);
        $portal->markRead($request, $org, $id);

        $this->assertSame(
            0,
            $portal->inbox($request, $org)['unread']
        );
    }

    public function test_other_parent_cannot_mark_invitation_read(): void
    {
        $fixture = $this->teamFixture();

        $this->inviteFixture($fixture);

        $id = DB::table('academy_notifications')
            ->where('event_type', 'team_invited')
            ->value('id');

        $this->assertNotNull($id);

        $other = $this->loginAs('parent');

        $this->denied(
            fn () => $this->portal()->markRead(
                $this->participantRequest($other, 'parent'),
                $this->academy->id,
                $id
            ),
            404
        );
    }

    public function test_revoked_guardian_loses_team_access(): void
    {
        $fixture = $this->teamFixture();

        $this->inviteFixture($fixture);

        DB::table('guardian_student')
            ->where('guardian_id', $fixture[0][4])
            ->update(['portal_access_enabled' => false]);

        $request = $this->parentContextForTeam($fixture);

        $this->assertSame(
            0,
            $this->portal()->teams(
                $request,
                $this->academy->id
            )->total()
        );

        $this->assertSame(
            0,
            $this->portal()->inbox(
                $request,
                $this->academy->id
            )['unread']
        );
    }

    public function test_parent_confirmation_notifies_owner(): void
    {
        $fixture = $this->teamFixture();

        $this->inviteFixture($fixture);
        $this->confirmFixture($fixture);

        $this->assertDatabaseHas('academy_notifications', [
            'organization_id' => $this->academy->id,
            'user_id' => $fixture[2]->id,
            'event_type' => 'team_confirmed',
        ]);
    }

    public function test_withdrawal_notifies_owner(): void
    {
        $fixture = $this->teamFixture();

        $this->inviteFixture($fixture);
        $this->confirmFixture($fixture);

        $request = $this->parentContextForTeam($fixture);

        $this->portal()->respond(
            $request,
            $this->academy->id,
            $fixture[1]->id,
            $fixture[0][1]->id,
            false
        );

        $this->assertDatabaseHas('academy_notifications', [
            'user_id' => $fixture[2]->id,
            'event_type' => 'team_withdrawn',
        ]);
    }

    public function test_locked_team_notifies_parent(): void
    {
        $fixture = $this->completeTeamFixture();

        $this->teams()->lockRoster(
            $fixture[3],
            $this->academy->id,
            $fixture[1]->id
        );

        $this->assertDatabaseHas('academy_notifications', [
            'organization_id' => $this->academy->id,
            'user_id' => $fixture[0][0]->id,
            'event_type' => 'team_locked',
        ]);

        $request = $this->parentContextForTeam($fixture);

        $inbox = $this->portal()->inbox(
            $request,
            $this->academy->id
        );

        $this->assertSame(2, $inbox['unread']);
    }

    public function test_duplicate_invitation_notification_blocked(): void
    {
        $fixture = $this->teamFixture();

        $member = $this->inviteFixture($fixture);

        DB::transaction(function () use ($fixture, $member) {
            $service = app(AcademyCompetitionTeamNotifications::class);

            $service->memberEvent(
                $fixture[1],
                $member,
                'team_invited'
            );

            $service->memberEvent(
                $fixture[1],
                $member,
                'team_invited'
            );
        });

        $this->assertSame(
            1,
            DB::table('academy_notifications')
                ->where('user_id', $fixture[0][0]->id)
                ->where('event_type', 'team_invited')
                ->count()
        );
    }

    public function test_owner_cannot_enter_parent_team_portal(): void
    {
        $fixture = $this->teamFixture();

        $this->denied(fn () => $this->portal()->teams(
            $fixture[3],
            $this->academy->id
        ));
    }

    public function test_foreign_organization_team_inbox_blocked(): void
    {
        $fixture = $this->teamFixture();

        $request = $this->parentContextForTeam($fixture);

        $this->denied(fn () => $this->portal()->inbox(
            $request,
            $this->academy->id + 999
        ));
    }

    public function test_team_portal_feature_lock(): void
    {
        $fixture = $this->teamFixture();

        $request = $this->parentContextForTeam($fixture);

        config(['competitions.teams_enabled' => false]);

        $this->denied(
            fn () => $this->portal()->teams(
                $request,
                $this->academy->id
            ),
            404
        );
    }

    public function test_removed_invitation_is_no_longer_actionable(): void
    {
        $fixture = $this->teamFixture();

        $this->inviteFixture($fixture);

        $this->teams()->remove(
            $fixture[3],
            $this->academy->id,
            $fixture[1]->id,
            $fixture[0][1]->id
        );

        $request = $this->parentContextForTeam($fixture);

        $this->assertSame(
            0,
            $this->portal()->teams(
                $request,
                $this->academy->id
            )->total()
        );

        $this->assertSame(
            0,
            $this->portal()->inbox(
                $request,
                $this->academy->id
            )['unread']
        );
    }
}
