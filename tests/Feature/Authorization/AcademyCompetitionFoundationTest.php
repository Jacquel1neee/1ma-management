<?php

namespace Tests\Feature\Authorization;

use App\Models\AcademyCompetition;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademyCompetitionEligibility;
use App\Services\AcademyCompetitionService;
use App\Services\OrganizationContext;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class AcademyCompetitionFoundationTest extends TestCase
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

    public function test_owner_creates_competition(): void
    {
        $event = $this->competition();

        $this->assertSame('draft', $event->status);
        $this->assertSame(
            '2027-03-21 01:00:00',
            $event->starts_at_utc
        );

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'competitions',
            'action' => 'competition_created',
            'organization_id' => $this->academy->id,
        ]);
    }

    public function test_admin_creates_competition(): void
    {
        $this->loginAs('admin');

        $event = $this->service()->create(
            $this->gradingRequest('admin'),
            $this->academy->id,
            $this->eventData()
        );

        $this->assertSame('draft', $event->status);
    }

    public function test_coach_cannot_create_competition(): void
    {
        $this->loginAs('coach');

        $this->denied(fn () => $this->service()->create(
            $this->gradingRequest('coach'),
            $this->academy->id,
            $this->eventData()
        ));
    }

    public function test_parent_cannot_create_competition(): void
    {
        $this->loginAs('parent');

        $this->denied(fn () => $this->service()->create(
            $this->gradingRequest('parent'),
            $this->academy->id,
            $this->eventData()
        ));
    }

    public function test_foreign_organization_is_denied(): void
    {
        $this->loginAs('owner');

        $this->denied(fn () => $this->service()->create(
            $this->gradingRequest(),
            $this->academy->id + 999,
            $this->eventData()
        ));

        $this->assertDatabaseCount('academy_competitions', 0);
    }

    public function test_competition_feature_lock(): void
    {
        config(['competitions.management_enabled' => false]);

        $this->denied(fn () => $this->competition(), 404);
    }

    public function test_registration_deadline_before_competition(): void
    {
        $this->loginAs('owner');

        $this->expectException(ValidationException::class);

        $this->service()->create(
            $this->gradingRequest(),
            $this->academy->id,
            array_replace($this->eventData(), [
                'deadline_date' => '2027-03-22',
            ])
        );
    }

    public function test_past_registration_deadline_rejected(): void
    {
        $this->loginAs('owner');

        $this->expectException(ValidationException::class);

        $this->service()->create(
            $this->gradingRequest(),
            $this->academy->id,
            array_replace($this->eventData(), [
                'deadline_date' => '2026-12-01',
            ])
        );
    }

    public function test_sparring_division(): void
    {
        $division = $this->division($this->competition());

        $this->assertSame('sparring', $division->discipline);
        $this->assertSame(5000, $division->fee_minor);
    }

    public function test_pattern_division(): void
    {
        $division = $this->division($this->competition(), [
            'discipline' => 'pattern',
            'name' => 'Junior Pattern',
        ]);

        $this->assertSame('pattern', $division->discipline);
    }

    public function test_team_and_custom_disciplines(): void
    {
        $competition = $this->competition();

        foreach (['team_pattern', 'team_sparring', 'custom'] as $name) {
            $division = $this->division($competition, [
                'discipline' => $name,
                'name' => $name,
            ]);

            $this->assertSame($name, $division->discipline);
        }
    }

    public function test_free_division(): void
    {
        $division = $this->division($this->competition(), [
            'fee_minor' => 0,
        ]);

        $this->assertSame(0, $division->fee_minor);
    }

    public function test_negative_fee_rejected(): void
    {
        $event = $this->competition();

        $this->expectException(ValidationException::class);

        $this->division($event, ['fee_minor' => -1]);
    }

    public function test_non_myr_rejected(): void
    {
        $event = $this->competition();

        $this->expectException(ValidationException::class);

        $this->division($event, ['currency' => 'USD']);
    }

    public function test_admin_cannot_set_financial_division(): void
    {
        $event = $this->competition();
        $this->loginAs('admin');

        $this->denied(fn () => $this->service()->addDivision(
            $this->gradingRequest('admin'),
            $this->academy->id,
            $event->id,
            $this->divisionData()
        ));
    }

    public function test_invalid_age_range_rejected(): void
    {
        $event = $this->competition();

        $this->expectException(ValidationException::class);

        $this->division($event, [
            'minimum_age' => 18,
            'maximum_age' => 12,
        ]);
    }

    public function test_invalid_weight_range_rejected(): void
    {
        $event = $this->competition();

        $this->expectException(ValidationException::class);

        $this->division($event, [
            'minimum_weight_g' => 50000,
            'maximum_weight_g' => 30000,
        ]);
    }

    public function test_unknown_belt_rejected(): void
    {
        $event = $this->competition();

        $this->expectException(ValidationException::class);

        $this->division($event, [
            'minimum_belt' => 'invalid_rank',
        ]);
    }

    public function test_duplicate_division_rejected(): void
    {
        $event = $this->competition();

        $this->division($event);

        $this->expectException(ValidationException::class);

        $this->division($event);
    }

    public function test_publish_requires_division(): void
    {
        $event = $this->competition();

        $this->expectException(ValidationException::class);

        $this->service()->publish(
            $this->gradingRequest(),
            $this->academy->id,
            $event->id
        );
    }

    public function test_publish_and_registration_closure(): void
    {
        [$event] = $this->published();

        $this->assertSame('published', $event->status);

        $event = $this->service()->closeRegistration(
            $this->gradingRequest(),
            $this->academy->id,
            $event->id
        );

        $this->assertSame('registration_closed', $event->status);

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'competitions',
            'action' => 'registration_closed',
            'organization_id' => $this->academy->id,
        ]);
    }

    public function test_published_divisions_are_locked(): void
    {
        [$event] = $this->published();

        $this->expectException(ValidationException::class);

        $this->division($event, ['name' => 'New Division']);
    }

    public function test_eligible_student(): void
    {
        $this->assertSame([], $this->reasons($this->published()));
    }

    public function test_missing_birth_date_blocked(): void
    {
        $fixture = $this->published(['minimum_age' => 10]);

        $this->assertContains(
            'birth_date_required',
            $this->reasons($fixture)
        );
    }

    public function test_age_at_competition_date(): void
    {
        $fixture = $this->published([
            'minimum_age' => 10,
            'maximum_age' => 10,
        ]);

        $fixture[2]->date_of_birth = '2017-03-21';

        $this->assertSame([], $this->reasons($fixture));

        $fixture[2]->date_of_birth = '2017-03-22';

        $this->assertContains(
            'below_minimum_age',
            $this->reasons($fixture)
        );
    }

    public function test_belt_restriction(): void
    {
        $fixture = $this->published([
            'minimum_belt' => 'yellow',
        ]);

        $this->assertContains(
            'belt_mismatch',
            $this->reasons($fixture)
        );
    }

    public function test_gender_restriction(): void
    {
        $fixture = $this->published(['gender' => 'female']);

        $fixture[2]->gender = 'male';

        $this->assertContains(
            'gender_mismatch',
            $this->reasons($fixture)
        );
    }

    public function test_weight_boundaries(): void
    {
        $fixture = $this->published([
            'minimum_weight_g' => 30000,
            'maximum_weight_g' => 35000,
        ]);

        $this->assertContains(
            'weight_required',
            $this->reasons($fixture)
        );

        $this->assertSame([], $this->reasons($fixture, 30000));
        $this->assertSame([], $this->reasons($fixture, 35000));

        $this->assertContains(
            'above_maximum_weight',
            $this->reasons($fixture, 35001)
        );
    }

    public function test_inactive_student_blocked(): void
    {
        $fixture = $this->published();

        $fixture[2]->status = 'paused';

        $this->assertContains(
            'inactive_student',
            $this->reasons($fixture)
        );
    }

    public function test_cross_tenant_student_blocked(): void
    {
        $fixture = $this->published();

        $fixture[2]->organization_id = $this->academy->id + 999;

        $this->assertSame(
            ['invalid_scope'],
            $this->reasons($fixture)
        );
    }

    public function test_expired_registration_blocked(): void
    {
        $fixture = $this->published();

        $this->atTime('2027-03-11 00:00:00');

        $this->assertContains(
            'registration_expired',
            $this->reasons($fixture)
        );
    }

    public function test_audit_failure_rolls_back_competition(): void
    {
        config(['audit.modules.competitions.actions' => []]);

        try {
            $this->competition();

            $this->fail('Expected audit rejection.');
        } catch (\InvalidArgumentException $e) {
            $this->assertDatabaseCount('academy_competitions', 0);
        }
    }
}
