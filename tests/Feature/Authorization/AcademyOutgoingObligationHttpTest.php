<?php

namespace Tests\Feature\Authorization;

use App\Models\Organization;
use App\Models\User;
use App\Services\AcademyOutgoingAuthorization;
use App\Services\AcademyOutgoingObligationService;
use App\Services\OrganizationContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AcademyOutgoingObligationHttpTest extends TestCase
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

        Route::middleware(['web', 'auth'])
            ->post('/__tests/outgoing-obligation', function (
                Request $request,
                AcademyOutgoingObligationService $service
            ) {
                $data = $request->validate([
                    'organization_id' => 'required|integer',
                    'recipient_id' => 'required|integer',
                    'category' => 'required|string',
                    'description' => 'required|string',
                    'amount_minor' => 'required|integer',
                    'due_on' => 'nullable|string',
                ]);

                $id = $service->create(
                    $request,
                    (int) $data['organization_id'],
                    (int) $data['recipient_id'],
                    $data['category'],
                    $data['description'],
                    (int) $data['amount_minor'],
                    $data['due_on'] ?? null
                );

                return response()->json(['id' => $id], 201);
            });

        Route::middleware(['web', 'auth'])
            ->get('/__tests/outgoing-obligation/{org}/{id}', function (
                Request $request,
                AcademyOutgoingObligationService $service,
                int $org,
                int $id
            ) {
                return response()->json(
                    $service->outstanding($request, $org, $id)
                );
            });
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $user->assignRole($role);

        $membership = DB::table('organization_memberships')
            ->insertGetId([
                'organization_id' => $this->academy->id,
                'user_id' => $user->id,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        DB::table('organization_user_roles')->insert([
            'membership_id' => $membership,
            'role_id' => Role::findByName($role, 'web')->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }

    private function loginAs(User $user, string $role): void
    {
        $this->actingAs($user)->withSession([
            OrganizationContext::SESSION_KEY => [
                'user_id' => $user->id,
                'organization_id' => (int) $this->academy->id,
            ],
            config('active-role.session_key') => [
                'user_id' => $user->id,
                'role' => $role,
            ],
        ]);
    }

    private function payload(User $recipient): array
    {
        return [
            'organization_id' => $this->academy->id,
            'recipient_id' => $recipient->id,
            'category' => 'allowance',
            'description' => 'Management allowance',
            'amount_minor' => 20000,
        ];
    }

    private function createObligation(): array
    {
        $owner = $this->staff('owner');
        $coach = $this->staff('coach');

        $this->loginAs($owner, 'owner');

        $id = $this->postJson(
            '/__tests/outgoing-obligation',
            $this->payload($coach)
        )->assertCreated()->json('id');

        return [$owner, $coach, $id];
    }

    public function test_outgoing_owner_can_create_obligation(): void
    {
        [$owner, $coach, $id] = $this->createObligation();

        $this->assertDatabaseHas('academy_outgoing_obligations', [
            'id' => $id,
            'organization_id' => $this->academy->id,
            'recipient_user_id' => $coach->id,
            'created_by' => $owner->id,
            'total_minor' => 20000,
            'currency' => $this->academy->currency,
            'status' => 'issued',
        ]);

        $this->assertDatabaseCount('academy_outgoing_payments', 0);
        $this->assertDatabaseCount('academy_outgoing_submissions', 0);
    }

    public function test_outgoing_obligation_is_audited(): void
    {
        $this->createObligation();

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->academy->id,
            'module' => 'outgoing_payments',
            'action' => 'obligation_created',
        ]);
    }

    public function test_outgoing_admin_cannot_create_obligation(): void
    {
        $admin = $this->staff('admin');
        $coach = $this->staff('coach');

        $this->loginAs($admin, 'admin');

        $this->postJson(
            '/__tests/outgoing-obligation',
            $this->payload($coach)
        )->assertForbidden();
    }

    public function test_outgoing_coach_cannot_create_obligation(): void
    {
        $coach = $this->staff('coach');
        $other = $this->staff('coach');

        $this->loginAs($coach, 'coach');

        $this->postJson(
            '/__tests/outgoing-obligation',
            $this->payload($other)
        )->assertForbidden();
    }

    public function test_outgoing_self_payment_is_rejected(): void
    {
        $owner = $this->staff('owner');

        $this->loginAs($owner, 'owner');

        $this->postJson(
            '/__tests/outgoing-obligation',
            $this->payload($owner)
        )->assertStatus(422);
    }

    public function test_outgoing_unrelated_recipient_is_rejected(): void
    {
        $owner = $this->staff('owner');

        $recipient = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $this->loginAs($owner, 'owner');

        $this->postJson(
            '/__tests/outgoing-obligation',
            $this->payload($recipient)
        )->assertForbidden();
    }

    public function test_outgoing_inactive_recipient_is_rejected(): void
    {
        $owner = $this->staff('owner');
        $coach = $this->staff('coach');

        $coach->forceFill(['is_active' => false])->save();

        $this->loginAs($owner, 'owner');

        $this->postJson(
            '/__tests/outgoing-obligation',
            $this->payload($coach)
        )->assertForbidden();
    }

    public function test_outgoing_wrong_organization_is_rejected(): void
    {
        $owner = $this->staff('owner');
        $coach = $this->staff('coach');

        $this->loginAs($owner, 'owner');

        $data = $this->payload($coach);
        $data['organization_id'] = $this->academy->id + 999;

        $this->postJson(
            '/__tests/outgoing-obligation',
            $data
        )->assertForbidden();
    }

    public function test_outgoing_invalid_amount_is_rejected(): void
    {
        $owner = $this->staff('owner');
        $coach = $this->staff('coach');

        $this->loginAs($owner, 'owner');

        foreach ([0, -100, 100000000] as $amount) {
            $data = $this->payload($coach);
            $data['amount_minor'] = $amount;

            $this->postJson(
                '/__tests/outgoing-obligation',
                $data
            )->assertStatus(422);
        }

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            0
        );
    }

    public function test_outgoing_manual_payroll_creation_is_rejected(): void
    {
        $owner = $this->staff('owner');
        $coach = $this->staff('coach');

        $this->loginAs($owner, 'owner');

        $data = $this->payload($coach);
        $data['category'] = 'payroll';

        $this->postJson(
            '/__tests/outgoing-obligation',
            $data
        )->assertStatus(422);
    }

    public function test_outgoing_invalid_due_date_is_rejected(): void
    {
        $owner = $this->staff('owner');
        $coach = $this->staff('coach');

        $this->loginAs($owner, 'owner');

        foreach (['2020-01-01', '2099-02-30'] as $date) {
            $data = $this->payload($coach);
            $data['due_on'] = $date;

            $this->postJson(
                '/__tests/outgoing-obligation',
                $data
            )->assertStatus(422);
        }
    }

    public function test_outgoing_recipient_can_view_own_balance(): void
    {
        [, $coach, $id] = $this->createObligation();

        $this->loginAs($coach, 'coach');

        $this->getJson(
            "/__tests/outgoing-obligation/{$this->academy->id}/{$id}"
        )->assertOk()
            ->assertJsonPath('confirmed_minor', 0)
            ->assertJsonPath('outstanding_minor', 20000);
    }

    public function test_outgoing_other_coach_cannot_view_balance(): void
    {
        [, , $id] = $this->createObligation();

        $other = $this->staff('coach');

        $this->loginAs($other, 'coach');

        $this->getJson(
            "/__tests/outgoing-obligation/{$this->academy->id}/{$id}"
        )->assertNotFound();
    }

    public function test_outgoing_audit_failure_rolls_back_obligation(): void
    {
        $owner = $this->staff('owner');
        $coach = $this->staff('coach');

        $this->loginAs($owner, 'owner');

        config(['audit.modules.outgoing_payments.actions' => []]);

        $this->postJson(
            '/__tests/outgoing-obligation',
            $this->payload($coach)
        )->assertStatus(500);

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            0
        );
    }

    public function test_outgoing_feature_locked(): void
    {
        $owner = $this->staff('owner');
        $coach = $this->staff('coach');

        $this->loginAs($owner, 'owner');

        config(['organization.authorization_enabled' => false]);

        $this->postJson(
            '/__tests/outgoing-obligation',
            $this->payload($coach)
        )->assertForbidden();
    }

    public function test_outgoing_authorization_can_be_resolved(): void
    {
        $this->assertInstanceOf(
            AcademyOutgoingAuthorization::class,
            app(AcademyOutgoingAuthorization::class)
        );
    }

    public function test_outgoing_production_workspace_owner(): void
    {
        [$owner, $coach, $id] = $this->createObligation();

        $this->loginAs($owner, 'owner');

        $this->get(
            route('academy.operations.outgoing.index')
        )->assertOk()
            ->assertSee('Outgoing Payments')
            ->assertSee('Create payment obligation')
            ->assertSee('Only actual receipt confirmation')
            ->assertViewHas(
                'items',
                fn ($items) => $items->total() === 1
                    && (int) $items->first()->id === $id
            );
    }

    public function test_outgoing_production_workspace_recipient_privacy(): void
    {
        [$owner, $coach, $id] = $this->createObligation();

        $this->loginAs($coach, 'coach');

        $this->get(
            route('academy.operations.outgoing.index')
        )->assertOk()
            ->assertViewHas(
                'items',
                fn ($items) => $items->total() === 1
            )->assertDontSee('Create payment obligation');

        $other = $this->staff('coach');

        $this->loginAs($other, 'coach');

        $this->get(
            route('academy.operations.outgoing.index')
        )->assertOk()
            ->assertViewHas(
                'items',
                fn ($items) => $items->total() === 0
            );
    }

    public function test_outgoing_production_create_obligation(): void
    {
        $owner = $this->staff('owner');
        $coach = $this->staff('coach');

        $this->loginAs($owner, 'owner');

        $data = $this->payload($coach);

        $data['recipient_user_id'] = $coach->id;

        unset($data['amount_minor']);

        $data['amount'] = '200.50';

        $this->post(
            route('academy.operations.outgoing.create'),
            $data
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'recipient_user_id' => $coach->id,
                'total_minor' => 20050,
                'category' => 'allowance',
            ]
        );
    }

    public function test_outgoing_production_create_denies_coach(): void
    {
        $coach = $this->staff('coach');
        $other = $this->staff('coach');

        $this->loginAs($coach, 'coach');

        $data = $this->payload($other);

        $data['recipient_user_id'] = $other->id;
        $data['amount'] = '200.00';

        $this->postJson(
            route('academy.operations.outgoing.create'),
            $data
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            0
        );
    }

    public function test_outgoing_production_rejects_fractional_minor_units(): void
    {
        $owner = $this->staff('owner');
        $coach = $this->staff('coach');

        $this->loginAs($owner, 'owner');

        $data = $this->payload($coach);

        $data['recipient_user_id'] = $coach->id;
        $data['amount'] = '200.001';

        $this->postJson(
            route('academy.operations.outgoing.create'),
            $data
        )->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            0
        );
    }

    public function test_outgoing_production_rejects_manual_payroll_creation(): void
    {
        $owner = $this->staff('owner');
        $coach = $this->staff('coach');

        $this->loginAs($owner, 'owner');

        $data = $this->payload($coach);

        $data['recipient_user_id'] = $coach->id;
        $data['category'] = 'payroll';
        $data['amount'] = '200.00';

        $this->postJson(
            route('academy.operations.outgoing.create'),
            $data
        )->assertUnprocessable()
            ->assertJsonValidationErrors('category');

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            0
        );
    }

    public function test_outgoing_production_rejects_self_payment(): void
    {
        $owner = $this->staff('owner');

        $this->loginAs($owner, 'owner');

        $data = $this->payload($owner);

        $data['recipient_user_id'] = $owner->id;
        $data['amount'] = '200.00';

        $this->postJson(
            route('academy.operations.outgoing.create'),
            $data
        )->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            0
        );
    }

    public function test_outgoing_production_workspace_remains_feature_locked(): void
    {
        $owner = $this->staff('owner');

        $this->loginAs($owner, 'owner');

        config([
            'organization.authorization_enabled' => false,
        ]);

        $this->get(
            route('academy.operations.outgoing.index')
        )->assertNotFound();
    }
}
