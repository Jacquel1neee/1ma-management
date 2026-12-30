<?php

namespace Tests\Feature\Authorization;

use App\Models\AcademyCompetition;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademyCompetitionService;
use App\Services\OrganizationContext;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AcademyCompetitionManagementHttpTest extends TestCase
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

    private function uiData(): array
    {
        return [
            'organization_id' => $this->academy->id,
        ] + $this->eventData();
    }

    private function uiDivision(array $changes = []): array
    {
        return array_replace([
            'organization_id' => $this->academy->id,
            'discipline' => 'sparring',
            'name' => 'Junior Sparring',
            'fee_rm' => '50.00',
        ], $changes);
    }

    public function test_guest_cannot_open_competitions(): void
    {
        $this->get('/academy/competitions')
            ->assertRedirect();
    }

    public function test_owner_can_open_competition_management(): void
    {
        $this->loginAs();

        $this->get('/academy/competitions')
            ->assertOk()
            ->assertSee('name="competition_date"', false)
            ->assertSee('name="deadline_date"', false)
            ->assertSee('name="competition_time"', false);
    }

    public function test_admin_can_open_management(): void
    {
        $this->loginAs('admin');

        $this->get('/academy/competitions')
            ->assertOk();
    }

    public function test_coach_cannot_open_management(): void
    {
        $this->loginAs('coach');

        $this->get('/academy/competitions')
            ->assertForbidden();
    }

    public function test_competition_feature_lock(): void
    {
        $this->loginAs();

        config(['competitions.management_enabled' => false]);

        $this->get('/academy/competitions')
            ->assertNotFound();

        $this->post(
            '/academy/competitions/events',
            $this->uiData()
        )->assertNotFound();
    }

    public function test_owner_creates_actual_calendar_competition(): void
    {
        $this->loginAs();

        $this->post(
            '/academy/competitions/events',
            $this->uiData()
        )
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('academy.competitions.index'));

        $this->assertDatabaseHas('academy_competitions', [
            'organization_id' => $this->academy->id,
            'title' => 'GTF Championship',
            'starts_at_utc' => '2027-03-21 01:00:00',
            'registration_closes_at_utc' => '2027-03-10 15:59:00',
            'status' => 'draft',
        ]);
    }

    public function test_stale_organization_submission_is_blocked(): void
    {
        $this->loginAs();

        $data = $this->uiData();
        $data['organization_id'] = $this->academy->id + 9999;

        $this->post(
            '/academy/competitions/events',
            $data
        )->assertForbidden();

        $this->assertDatabaseCount('academy_competitions', 0);
    }

    public function test_invalid_registration_deadline_is_rejected(): void
    {
        $this->loginAs();

        $data = $this->uiData();
        $data['deadline_date'] = '2027-03-22';

        $this->post(
            '/academy/competitions/events',
            $data
        )->assertSessionHasErrors('deadline_date');

        $this->assertDatabaseCount('academy_competitions', 0);
    }

    public function test_owner_sees_gtf_disciplines(): void
    {
        $this->competition();

        $this->get('/academy/competitions')
            ->assertOk()
            ->assertSee('value="sparring"', false)
            ->assertSee('value="pattern"', false)
            ->assertSee('value="team_sparring"', false)
            ->assertSee('value="team_pattern"', false)
            ->assertSee('value="custom"', false)
            ->assertDontSee('Kyorugi')
            ->assertDontSee('Poomsae');
    }

    public function test_owner_creates_fee_in_exact_minor_units(): void
    {
        $event = $this->competition();

        $this->post(
            route('academy.competitions.division', $event->id),
            $this->uiDivision([
                'fee_rm' => '35.05',
                'minimum_weight_kg' => '25.125',
                'maximum_weight_kg' => '30.500',
            ])
        )->assertSessionHasNoErrors()
            ->assertRedirect(route('academy.competitions.index'));

        $this->assertDatabaseHas('academy_competition_divisions', [
            'organization_id' => $this->academy->id,
            'competition_id' => $event->id,
            'fee_minor' => 3505,
            'currency' => 'MYR',
            'minimum_weight_g' => 25125,
            'maximum_weight_g' => 30500,
        ]);
    }

    public function test_invalid_fee_precision_is_blocked(): void
    {
        $event = $this->competition();

        $this->post(
            route('academy.competitions.division', $event->id),
            $this->uiDivision(['fee_rm' => '10.999'])
        )->assertSessionHasErrors('fee_rm');

        $this->assertDatabaseCount(
            'academy_competition_divisions',
            0
        );
    }

    public function test_negative_fee_is_blocked(): void
    {
        $event = $this->competition();

        $this->post(
            route('academy.competitions.division', $event->id),
            $this->uiDivision(['fee_rm' => '-1.00'])
        )->assertSessionHasErrors('fee_rm');
    }

    public function test_admin_cannot_add_financial_division(): void
    {
        $event = $this->competition();

        $this->loginAs('admin');

        $this->post(
            route('academy.competitions.division', $event->id),
            $this->uiDivision()
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_competition_divisions',
            0
        );
    }

    public function test_admin_does_not_receive_fee_fields(): void
    {
        $event = $this->competition();

        $this->division($event, ['fee_minor' => 87654]);

        $this->loginAs('admin');

        $this->get('/academy/competitions')
            ->assertOk()
            ->assertDontSee('name="fee_rm"', false)
            ->assertDontSee('RM 876.54');
    }

    public function test_team_split_fee_configuration(): void
    {
        config(['competitions.team_finance_enabled' => true]);

        $event = $this->competition();

        $this->post(
            route('academy.competitions.division', $event->id),
            $this->uiDivision([
                'discipline' => 'team_pattern',
                'name' => 'Team Pattern A',
                'team_fee_mode' => 'team_split',
                'fee_rm' => '150.01',
            ])
        )->assertSessionHasNoErrors()
            ->assertRedirect(route('academy.competitions.index'));

        $this->assertDatabaseHas('academy_competition_divisions', [
            'competition_id' => $event->id,
            'discipline' => 'team_pattern',
            'team_fee_mode' => 'team_split',
            'fee_minor' => 15001,
        ]);
    }

    public function test_paid_team_requires_finance_feature(): void
    {
        config(['competitions.team_finance_enabled' => false]);

        $event = $this->competition();

        $this->post(
            route('academy.competitions.division', $event->id),
            $this->uiDivision([
                'discipline' => 'team_sparring',
                'team_fee_mode' => 'per_player',
                'fee_rm' => '50.00',
            ])
        )->assertNotFound();
    }

    public function test_free_team_division(): void
    {
        $event = $this->competition();

        $this->post(
            route('academy.competitions.division', $event->id),
            $this->uiDivision([
                'discipline' => 'team_sparring',
                'name' => 'Team Sparring A',
                'team_fee_mode' => 'free',
                'fee_rm' => '0.00',
            ])
        )->assertSessionHasNoErrors()
            ->assertRedirect(route('academy.competitions.index'));

        $this->assertDatabaseHas('academy_competition_divisions', [
            'competition_id' => $event->id,
            'discipline' => 'team_sparring',
            'team_fee_mode' => 'free',
            'fee_minor' => 0,
        ]);
    }

    public function test_publish_requires_division(): void
    {
        $event = $this->competition();

        $this->post(
            route('academy.competitions.publish', $event->id),
            ['organization_id' => $this->academy->id]
        )->assertSessionHasErrors('division');

        $this->assertDatabaseHas('academy_competitions', [
            'id' => $event->id,
            'status' => 'draft',
        ]);
    }

    public function test_publish_and_close_registration(): void
    {
        $event = $this->competition();

        $this->division($event);

        $data = ['organization_id' => $this->academy->id];

        $this->post(
            route('academy.competitions.publish', $event->id),
            $data
        )->assertRedirect(route('academy.competitions.index'));

        $this->assertDatabaseHas('academy_competitions', [
            'id' => $event->id,
            'status' => 'published',
        ]);

        $this->post(
            route('academy.competitions.close', $event->id),
            $data
        )->assertRedirect(route('academy.competitions.index'));

        $this->assertDatabaseHas('academy_competitions', [
            'id' => $event->id,
            'status' => 'registration_closed',
        ]);
    }

    public function test_published_division_is_locked(): void
    {
        [$event] = $this->published();

        $this->post(
            route('academy.competitions.division', $event->id),
            $this->uiDivision()
        )->assertSessionHasErrors('competition_id');

        $this->assertDatabaseCount(
            'academy_competition_divisions',
            1
        );
    }

    public function test_management_search_filters_competitions(): void
    {
        $event = $this->competition();

        $this->get('/academy/competitions?search=GTF')
            ->assertOk()
            ->assertViewHas('events', function ($events) use ($event) {
                return $events->total() === 1
                    && (int) $events->first()->id === (int) $event->id
                    && (int) $events->first()->organization_id
                        === (int) $this->academy->id;
            })
            ->assertSeeText('GTF Championship');

        $this->get('/academy/competitions?search=UnknownXYZ')
            ->assertOk()
            ->assertViewHas('events', function ($events) {
                return $events->total() === 0
                    && $events->getCollection()->isEmpty();
            })
            ->assertDontSeeText('GTF Championship');

        $this->assertDatabaseHas('academy_competitions', [
            'id' => $event->id,
            'organization_id' => $this->academy->id,
            'title' => 'GTF Championship',
        ]);
    }

    public function test_competition_title_is_html_escaped(): void
    {
        $this->loginAs();

        $data = $this->uiData();
        $data['title'] = '<script>alert(123)</script>';

        $this->post(
            '/academy/competitions/events',
            $data
        )->assertSessionHasNoErrors();

        $this->get('/academy/competitions')
            ->assertOk()
            ->assertSee('&lt;script&gt;alert(123)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(123)</script>', false);
    }
}
