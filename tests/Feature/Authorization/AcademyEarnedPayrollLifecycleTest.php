<?php

namespace Tests\Feature\Authorization;

use App\Models\AcademyClassSession;
use App\Models\AcademyCoachProfile;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\ReceivingBankAccount;
use App\Models\User;
use App\Services\AcademyModuleFinancialProtection;
use App\Services\AcademyModuleRegistry;
use App\Services\AcademyModuleRuntime;
use App\Services\AcademyOutgoingPaymentService;
use App\Services\AcademyPayrollSettlementService;
use App\Services\AcademySettlementAccessPolicy;
use App\Services\OrganizationContext;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class AcademyEarnedPayrollLifecycleTest extends TestCase
{
    private Organization $academy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(app()->environment('testing'));

        $this->assertSame(
            'sqlite',
            config('database.default')
        );

        $this->assertSame(
            ':memory:',
            config('database.connections.sqlite.database')
        );

        DB::purge('sqlite');

        $this->assertSame(
            'sqlite',
            DB::connection()->getDriverName()
        );

        $this->assertSame(
            ':memory:',
            DB::connection()->getDatabaseName()
        );

        foreach (DB::select('PRAGMA database_list') as $database) {
            $this->assertSame('', $database->file);
        }

        $this->assertSame(0, DB::transactionLevel());

        $this->beforeApplicationDestroyed(
            fn () => DB::purge('sqlite')
        );

        $this->artisan('migrate', [
            '--database' => 'sqlite',
            '--force' => true,
        ])->assertSuccessful();

        $this->assertSame(0, DB::transactionLevel());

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

    private function earnedPayrollPaymentFixture(): array
    {
        $this->assertTrue(app()->environment('testing'));

        $this->assertSame(
            'sqlite',
            DB::connection()->getDriverName()
        );

        $this->assertSame(
            ':memory:',
            DB::connection()->getDatabaseName()
        );

        Storage::fake('local');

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

        $policy = app(
            AcademySettlementAccessPolicy::class
        );

        foreach (['finance', 'payroll'] as $module) {
            $this->assertSame(
                'settlement_only',
                $policy->mode(
                    (int) $this->academy->id,
                    $module
                )
            );
        }

        $password = 'EarnedPayrollTest123!';

        $reviewer->forceFill([
            'password' => Hash::make(
                $password
            ),
        ])->saveOrFail();

        $reviewer = $reviewer->fresh();

        $request = $this->earnedPayrollActorRequest(
            $reviewer,
            'owner'
        );

        $obligationId = app(
            AcademyPayrollSettlementService::class
        )->generateObligation(
            $request,
            [
                'organization_id' => $this->academy->id,
                'coach_profile_id' => $session->coach_profile_id,
                'month' => '2027-01',
                'currency' => 'MYR',
            ]
        );

        $bank = new ReceivingBankAccount;

        $bank->forceFill([
            'organization_id' => $this->academy->id,
            'recipient_user_id' => $coach->id,
            'bank_name' => 'Test Bank',
            'account_holder' => 'Test Coach',
            'account_number' => '123456789012',
            'account_last_four' => '9012',
            'created_by' => $coach->id,
            'is_active' => true,
            'is_default' => true,
        ])->saveOrFail();

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $obligationId,
                'organization_id' => $this->academy->id,
                'recipient_user_id' => $coach->id,
                'category' => 'payroll',
                'total_minor' => 5000,
                'status' => 'issued',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payroll_obligation_items',
            [
                'obligation_id' => $obligationId,
                'class_session_id' => $session->id,
                'amount_minor' => 5000,
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        return [
            'owner' => $reviewer,
            'coach' => $coach->fresh(),
            'obligation_id' => $obligationId,
            'bank_id' => (int) $bank->id,
            'password' => $password,
        ];
    }

    private function earnedPayrollActorRequest(
        User $actor,
        string $role
    ): Request {
        $actor = $actor->fresh();

        $this->actingAs($actor, 'web');

        $request = $this->teachingLifecycleRequest(
            $actor,
            $role
        );

        $this->app->instance('request', $request);

        $request->setUserResolver(
            fn ($guard = null) => $actor
        );

        $this->assertSame(
            $request,
            app('request')
        );

        $this->assertSame(
            $actor->id,
            $request->user()->id
        );

        return $request;
    }

    private function earnedPayrollSubmit(
        array $fixture,
        int $amount = 5000
    ): int {

        $this->assertSame(
            0,
            DB::transactionLevel(),
            'Independent payment transaction required.'
        );

        $request = $this->earnedPayrollActorRequest(
            $fixture['owner'],
            'owner'
        );

        $id = app(
            AcademyOutgoingPaymentService::class
        )->submit(
            $request,
            (int) $this->academy->id,
            (int) $fixture['obligation_id'],
            (int) $fixture['bank_id'],
            $amount,
            '2027-01-10',
            'PAYROLL-'.Str::random(20),
            UploadedFile::fake()
                ->image('payroll-proof.png'),
            $fixture['password']
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'organization_id' => $this->academy->id,
                'obligation_id' => $fixture['obligation_id'],
                'payer_user_id' => $fixture['owner']->id,
                'recipient_user_id' => $fixture['coach']->id,
                'amount_minor' => $amount,
                'status' => 'pending',
            ]
        );

        $proof = DB::table('academy_outgoing_submissions')
            ->where('id', $id)
            ->where('organization_id', $this->academy->id)
            ->sole();

        Storage::disk('local')
            ->assertExists($proof->proof_path);

        return $id;
    }

    private function earnedPayrollConfirm(
        array $fixture,
        int $submissionId,
        int $amount = 5000,
        bool $verified = true,
        bool $asOwner = false
    ): ?int {

        $this->assertSame(
            0,
            DB::transactionLevel(),
            'Independent payment transaction required.'
        );

        $request = $this->earnedPayrollActorRequest(
            $fixture[$asOwner ? 'owner' : 'coach'],
            $asOwner ? 'owner' : 'coach'
        );

        return app(
            AcademyOutgoingPaymentService::class
        )->review(
            $request,
            (int) $this->academy->id,
            $submissionId,
            'confirm',
            $amount,
            '2027-01-10',
            'RECEIVED-'.Str::random(20),
            null,
            null,
            $verified
        );
    }

    private function assertEarnedPayrollPaymentDenied(
        callable $operation,
        int $status
    ): void {
        try {
            $operation();

            $this->fail(
                'Unauthorized payroll operation was accepted.'
            );
        } catch (
            HttpExceptionInterface $exception
        ) {
            $this->assertSame(
                $status,
                $exception->getStatusCode()
            );
        }
    }

    public function test_earned_payroll_e2e_full_payment(): void
    {
        $f = $this->earnedPayrollPaymentFixture();

        $id = $this->earnedPayrollSubmit($f);

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        $this->earnedPayrollConfirm($f, $id);

        $this->assertDatabaseHas(
            'academy_outgoing_payments',
            [
                'organization_id' => $this->academy->id,
                'obligation_id' => $f['obligation_id'],
                'submission_id' => $id,
                'amount_minor' => 5000,
                'confirmed_by' => $f['coach']->id,
            ]
        );

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $f['obligation_id'],
                'status' => 'paid',
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            1
        );

        $this->assertDatabaseCount(
            'academy_payroll_obligation_items',
            1
        );
    }

    public function test_earned_payroll_e2e_partial_and_remaining(): void
    {
        $f = $this->earnedPayrollPaymentFixture();

        $first = $this->earnedPayrollSubmit($f, 2000);

        $this->earnedPayrollConfirm($f, $first, 2000);

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $f['obligation_id'],
                'status' => 'partial',
            ]
        );

        $second = $this->earnedPayrollSubmit($f, 3000);

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            1
        );

        $this->earnedPayrollConfirm($f, $second, 3000);

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $f['obligation_id'],
                'status' => 'paid',
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            2
        );

        $this->assertSame(
            5000,
            (int) DB::table('academy_outgoing_payments')
                ->where('organization_id', $this->academy->id)
                ->where('obligation_id', $f['obligation_id'])
                ->sum('amount_minor')
        );
    }

    public function test_earned_payroll_e2e_owner_cannot_confirm(): void
    {
        $f = $this->earnedPayrollPaymentFixture();

        $id = $this->earnedPayrollSubmit($f);

        $this->assertEarnedPayrollPaymentDenied(
            fn () => $this->earnedPayrollConfirm(
                $f,
                $id,
                5000,
                true,
                true
            ),
            403
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'status' => 'pending',
            ]
        );

        $this->earnedPayrollConfirm($f, $id);

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            1
        );
    }

    public function test_earned_payroll_e2e_receipt_verification_required(): void
    {
        $f = $this->earnedPayrollPaymentFixture();

        $id = $this->earnedPayrollSubmit($f);

        $this->assertEarnedPayrollPaymentDenied(
            fn () => $this->earnedPayrollConfirm(
                $f,
                $id,
                5000,
                false
            ),
            422
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'status' => 'pending',
            ]
        );

        $this->earnedPayrollConfirm($f, $id);

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            1
        );
    }

    public function test_earned_payroll_e2e_confirmed_replay_denied(): void
    {
        $f = $this->earnedPayrollPaymentFixture();

        $id = $this->earnedPayrollSubmit($f);

        $this->earnedPayrollConfirm($f, $id);

        $before = DB::table('academy_outgoing_payments')
            ->orderBy('id')
            ->get()
            ->toJson();

        $this->assertEarnedPayrollPaymentDenied(
            fn () => $this->earnedPayrollConfirm($f, $id),
            403
        );

        $this->assertSame(
            $before,
            DB::table('academy_outgoing_payments')
                ->orderBy('id')
                ->get()
                ->toJson()
        );
    }

    public function test_earned_payroll_e2e_audit_failure_rolls_back(): void
    {
        $f = $this->earnedPayrollPaymentFixture();

        $id = $this->earnedPayrollSubmit($f);

        $tables = [
            'academy_outgoing_obligations',
            'academy_outgoing_submissions',
            'academy_outgoing_payments',
            'academy_outgoing_receipt_events',
            'academy_payroll_obligation_items',
            'academy_notifications',
        ];

        $before = [];

        foreach ($tables as $table) {
            $before[$table] = DB::table($table)
                ->orderBy('id')
                ->get()
                ->toJson();
        }

        $attempted = false;

        AuditLog::creating(
            function () use (&$attempted): never {
                $attempted = true;

                throw new \DomainException(
                    'Simulated earned payroll audit failure.'
                );
            }
        );

        try {
            $this->earnedPayrollConfirm($f, $id);

            $this->fail(
                'Payment survived an audit failure.'
            );
        } catch (\DomainException $exception) {
            $this->assertStringContainsString(
                'Simulated earned payroll audit failure',
                $exception->getMessage()
            );
        }

        $this->assertTrue($attempted);

        foreach ($tables as $table) {
            $this->assertSame(
                $before[$table],
                DB::table($table)
                    ->orderBy('id')
                    ->get()
                    ->toJson()
            );
        }

        $this->assertSame(
            0,
            DB::transactionLevel()
        );

        $proof = DB::table('academy_outgoing_submissions')
            ->where('id', $id)
            ->where('organization_id', $this->academy->id)
            ->sole();

        Storage::disk('local')
            ->assertExists($proof->proof_path);
    }
}
