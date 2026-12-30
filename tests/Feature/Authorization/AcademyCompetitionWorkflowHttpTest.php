<?php

namespace Tests\Feature\Authorization;

use App\Models\AcademyCompetition;
use App\Models\AcademyCompetitionRegistration;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\ReceivingBankAccount;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademyCompetitionEligibility;
use App\Services\AcademyCompetitionParentPortal;
use App\Services\AcademyCompetitionRegistrationService;
use App\Services\AcademyCompetitionService;
use App\Services\AcademyPaymentPayerAuthorization;
use App\Services\OrganizationContext;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class AcademyCompetitionWorkflowHttpTest extends TestCase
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

        config(['competitions.results_enabled' => true]);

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

    private function financeFamily(): array
    {
        $family = $this->family();
        $a = $this->submitFamily($family);
        $owner = $this->loginAs('owner');
        $request = $this->participantRequest($owner, 'owner');
        $base = ['organization_id' => $a->organization_id, 'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
            'currency' => 'MYR', 'billing_mode' => 'calendar', 'monthly_fee_minor' => 13000, 'registration_fee_minor' => 5000];
        $plan = DB::table('academy_membership_plans')->insertGetId($base + ['name' => 'Competition fixture']);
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
        $a = $this->registrations()->review($request, $org, $a->id, 'approved');
        $bank = new ReceivingBankAccount;
        $bank->forceFill(['organization_id' => $org, 'recipient_user_id' => null, 'bank_name' => 'Test Bank',
            'account_number' => '0000001234', 'account_holder' => 'Example', 'account_last_four' => '1234', 'is_active' => true, 'created_by' => $owner->id])->saveOrFail();
        $grant = app(AcademyPaymentPayerAuthorization::class)->grant($request, $org, $a->invoice_id, $family[0]->id, $bank->id);
        $this->actingAs($family[0]);
        $r = $this->participantRequest($family[0], 'parent');

        return [$family, $a, $owner, $grant, $r, app(AcademyCompetitionParentPortal::class), $org, $bank];
    }

    private function proofFile()
    {
        return UploadedFile::fake()->createWithContent('proof.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
    }

    private function resultFixture(): array
    {
        $family = $this->family(['fee_minor' => 0]);

        $registration = $this->submitFamily($family);

        $owner = $this->loginAs('owner');

        $request = $this->participantRequest($owner, 'owner');

        $approved = $this->registrations()->review(
            $request,
            $this->academy->id,
            $registration->id,
            'approved'
        );

        $this->atTime('2027-03-21 03:00:00');

        return [$family, $approved, $owner, $request];
    }

    private function recordFixture(
        array $fixture,
        string $result = 'gold'
    ) {
        return $this->registrations()->recordResult(
            $fixture[3],
            $this->academy->id,
            $fixture[1]->id,
            $result
        );
    }

    private function workflowActor($user, string $role): void
    {
        $this->actingAs($user);

        $this->withSession([
            OrganizationContext::SESSION_KEY => [
                'user_id' => $user->id,
                'organization_id' => $this->academy->id,
            ],
            config('active-role.session_key') => [
                'user_id' => $user->id,
                'role' => $role,
            ],
        ]);
    }

    private function applicationPayload(array $family): array
    {
        return [
            'organization_id' => $this->academy->id,
            'student_id' => $family[1]->id,
            'competition_id' => $family[2]->id,
            'division_id' => $family[3]->id,
        ];
    }

    public function test_guest_parent_page_is_protected(): void
    {
        $this->get('/academy/competitions/parent')
            ->assertRedirect();
    }

    public function test_guest_review_page_is_protected(): void
    {
        $this->get('/academy/competitions/review')
            ->assertRedirect();
    }

    public function test_parent_can_open_competition_portal(): void
    {
        $family = $this->family();

        $this->get('/academy/competitions/parent')
            ->assertOk()
            ->assertSeeText($family[1]->name)
            ->assertSeeText($family[2]->title)
            ->assertSeeText($family[3]->name);
    }

    public function test_parent_can_register_own_child(): void
    {
        $family = $this->family();

        $this->post(
            route('academy.competitions.apply'),
            $this->applicationPayload($family)
        )
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('academy.competitions.parent'));

        $this->assertDatabaseHas(
            'academy_competition_registrations',
            [
                'organization_id' => $this->academy->id,
                'student_id' => $family[1]->id,
                'division_id' => $family[3]->id,
                'status' => 'pending',
            ]
        );
    }

    public function test_parent_cannot_register_unlinked_child(): void
    {
        $family = $this->family();

        $data = $this->applicationPayload($family);

        $data['student_id'] = $this->makeStudent()->id;

        $this->post(
            route('academy.competitions.apply'),
            $data
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_competition_registrations',
            0
        );
    }

    public function test_revoked_parent_cannot_register(): void
    {
        $family = $this->family();

        DB::table('guardian_student')
            ->where('guardian_id', $family[4])
            ->update(['portal_access_enabled' => false]);

        $this->post(
            route('academy.competitions.apply'),
            $this->applicationPayload($family)
        )->assertForbidden();
    }

    public function test_other_parent_cannot_see_registration(): void
    {
        $this->pending();

        $this->loginAs('parent');

        $this->get(route('academy.competitions.parent'))
            ->assertOk()
            ->assertViewHas(
                'entries',
                fn ($entries) => $entries->total() === 0
            );
    }

    public function test_revoked_parent_cannot_see_registration(): void
    {
        [$family] = $this->pending();

        DB::table('guardian_student')
            ->where('guardian_id', $family[4])
            ->update(['portal_access_enabled' => false]);

        $this->get(route('academy.competitions.parent'))
            ->assertOk()
            ->assertViewHas(
                'entries',
                fn ($entries) => $entries->total() === 0
            );
    }

    public function test_forged_organization_is_rejected(): void
    {
        $family = $this->family();

        $data = $this->applicationPayload($family);

        $data['organization_id'] = $this->academy->id + 99999;

        $this->post(
            route('academy.competitions.apply'),
            $data
        )->assertForbidden();
    }

    public function test_individual_portal_excludes_team_divisions(): void
    {
        $this->family([
            'discipline' => 'team_pattern',
            'name' => 'Private Team Pattern Division',
            'fee_minor' => 0,
        ]);

        $this->get(route('academy.competitions.parent'))
            ->assertOk()
            ->assertDontSeeText('Private Team Pattern Division')
            ->assertViewHas(
                'events',
                fn ($events) => $events->total() === 0
            );
    }

    public function test_weight_is_converted_to_exact_grams(): void
    {
        $family = $this->family([
            'minimum_weight_g' => 20000,
            'maximum_weight_g' => 50000,
        ]);

        $data = $this->applicationPayload($family);

        $data['weight_kg'] = '35.125';

        $this->post(
            route('academy.competitions.apply'),
            $data
        )
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('academy.competitions.parent'));

        $this->assertDatabaseHas(
            'academy_competition_registrations',
            [
                'student_id' => $family[1]->id,
                'weight_g' => 35125,
            ]
        );
    }

    public function test_invalid_weight_precision_is_rejected(): void
    {
        $family = $this->family();

        $data = $this->applicationPayload($family);

        $data['weight_kg'] = '25.1234';

        $this->post(
            route('academy.competitions.apply'),
            $data
        )->assertSessionHasErrors('weight_kg');
    }

    public function test_parent_cannot_enter_staff_review(): void
    {
        $this->family();

        $this->get(route('academy.competitions.review'))
            ->assertForbidden();
    }

    public function test_admin_cannot_enter_owner_coach_review(): void
    {
        $this->loginAs('admin');

        $this->get(route('academy.competitions.review'))
            ->assertForbidden();
    }

    public function test_owner_can_review_pending_registrations(): void
    {
        [$family] = $this->pending();

        $this->loginAs('owner');

        $this->get(route('academy.competitions.review'))
            ->assertOk()
            ->assertSeeText($family[1]->name)
            ->assertViewHas(
                'entries',
                fn ($entries) => $entries->total() === 1
            );
    }

    public function test_unassigned_coach_sees_no_registrations(): void
    {
        $this->pending();

        $this->gradingCoachFixture();

        $this->get(route('academy.competitions.review'))
            ->assertOk()
            ->assertViewHas(
                'entries',
                fn ($entries) => $entries->total() === 0
            );
    }

    public function test_owner_assigns_coach_through_http(): void
    {
        [, $registration] = $this->pending();

        [, $profile] = $this->gradingCoachFixture();

        $this->loginAs('owner');

        $this->post(
            route('academy.competitions.assign', $registration->id),
            [
                'organization_id' => $this->academy->id,
                'coach_profile_id' => $profile,
            ]
        )->assertRedirect(route('academy.competitions.review'));

        $this->assertDatabaseHas(
            'academy_competition_registrations',
            [
                'id' => $registration->id,
                'assigned_coach_profile_id' => $profile,
            ]
        );
    }

    public function test_assigned_coach_can_view_and_approve(): void
    {
        $family = $this->family(['fee_minor' => 0]);

        $registration = $this->submitFamily($family);

        [$coach, $profile] = $this->gradingCoachFixture();

        $owner = $this->loginAs('owner');

        $this->registrations()->assign(
            $this->participantRequest($owner, 'owner'),
            $this->academy->id,
            $registration->id,
            $profile
        );

        $this->workflowActor($coach, 'coach');

        $this->get(route('academy.competitions.review'))
            ->assertOk()
            ->assertViewHas(
                'entries',
                fn ($entries) => $entries->total() === 1
                    && ! property_exists(
                        $entries->first(),
                        'fee_minor'
                    )
            );

        $this->post(
            route('academy.competitions.decision', $registration->id),
            [
                'organization_id' => $this->academy->id,
                'decision' => 'approved',
            ]
        )->assertRedirect(route('academy.competitions.review'));

        $this->assertDatabaseHas(
            'academy_competition_registrations',
            [
                'id' => $registration->id,
                'status' => 'approved',
            ]
        );
    }

    public function test_unassigned_coach_cannot_approve(): void
    {
        [, $registration] = $this->pending();

        $this->gradingCoachFixture();

        $this->post(
            route('academy.competitions.decision', $registration->id),
            [
                'organization_id' => $this->academy->id,
                'decision' => 'approved',
            ]
        )->assertForbidden();
    }

    public function test_rejection_requires_reason(): void
    {
        [, $registration] = $this->pending();

        $this->loginAs('owner');

        $this->post(
            route('academy.competitions.decision', $registration->id),
            [
                'organization_id' => $this->academy->id,
                'decision' => 'rejected',
            ]
        )->assertSessionHasErrors('reason');
    }

    public function test_parent_can_see_rejection_reason(): void
    {
        [$family, $registration] = $this->pending();

        $this->loginAs('owner');

        $this->post(
            route('academy.competitions.decision', $registration->id),
            [
                'organization_id' => $this->academy->id,
                'decision' => 'rejected',
                'reason' => 'Division registration is full.',
            ]
        )->assertRedirect(route('academy.competitions.review'));

        $this->workflowActor($family[0], 'parent');

        $this->get(route('academy.competitions.parent'))
            ->assertOk()
            ->assertSeeText('Division registration is full.');
    }

    public function test_owner_records_gold_through_http(): void
    {
        [, $registration] = $this->resultFixture();

        $this->post(
            route('academy.competitions.result', $registration->id),
            [
                'organization_id' => $this->academy->id,
                'result' => 'gold',
            ]
        )->assertRedirect(route('academy.competitions.review'));

        $this->assertDatabaseHas(
            'academy_competition_results',
            [
                'registration_id' => $registration->id,
                'result' => 'gold',
            ]
        );
    }

    public function test_parent_can_see_child_result(): void
    {
        $fixture = $this->resultFixture();

        $this->recordFixture($fixture, 'gold');

        $this->workflowActor($fixture[0][0], 'parent');

        $this->get(route('academy.competitions.parent'))
            ->assertOk()
            ->assertViewHas(
                'results',
                fn ($results) => $results->get($fixture[1]->id) === 'gold'
            );
    }

    public function test_parent_cannot_record_result(): void
    {
        $fixture = $this->resultFixture();

        $this->workflowActor($fixture[0][0], 'parent');

        $this->post(
            route('academy.competitions.result', $fixture[1]->id),
            [
                'organization_id' => $this->academy->id,
                'result' => 'gold',
            ]
        )->assertForbidden();
    }

    public function test_invalid_result_is_rejected(): void
    {
        [, $registration] = $this->resultFixture();

        $this->post(
            route('academy.competitions.result', $registration->id),
            [
                'organization_id' => $this->academy->id,
                'result' => 'unknown',
            ]
        )->assertSessionHasErrors('result');
    }

    public function test_results_feature_lock_is_enforced(): void
    {
        [, $registration] = $this->resultFixture();

        config(['competitions.results_enabled' => false]);

        $this->post(
            route('academy.competitions.result', $registration->id),
            [
                'organization_id' => $this->academy->id,
                'result' => 'gold',
            ]
        )->assertNotFound();
    }

    public function test_registration_feature_lock_is_enforced(): void
    {
        $this->family();

        config(['competitions.registration_enabled' => false]);

        $this->get(route('academy.competitions.parent'))
            ->assertNotFound();

        $this->get(route('academy.competitions.review'))
            ->assertNotFound();
    }
}
