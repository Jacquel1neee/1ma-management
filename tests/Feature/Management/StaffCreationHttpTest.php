<?php

namespace Tests\Feature\Management;

use App\Models\AuditLog;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class StaffCreationHttpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function account(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'New Coach',
            'email' => 'new-coach@example.test',
            'role' => 'coach',
        ], $overrides);
    }

    public function test_guest_cannot_open_creation_page(): void
    {
        $this->get('/admin/staff/create')
            ->assertRedirect(route('login'));
    }

    public function test_admin_can_open_creation_page(): void
    {
        $this->actingAs($this->account('admin'))
            ->get('/admin/staff/create')
            ->assertOk()
            ->assertSee('Add staff');
    }

    public function test_default_coach_cannot_create_staff(): void
    {
        $this->actingAs($this->account('coach'))
            ->get('/admin/staff/create')
            ->assertForbidden();

        $this->postJson('/admin/staff', $this->payload())
            ->assertForbidden();

        $this->assertDatabaseCount('users', 1);
    }

    public function test_admin_can_create_coach(): void
    {
        $actor = $this->account('admin');

        $response = $this->actingAs($actor)
            ->post('/admin/staff', $this->payload());

        $response->assertStatus(201)
            ->assertSee('Account created');

        $staff = User::where(
            'email',
            'new-coach@example.test'
        )->sole();

        $this->assertTrue($staff->hasRole('coach'));
        $this->assertTrue($staff->must_change_password);
        $this->assertTrue($staff->is_active);
        $this->assertEquals($actor->id, $staff->created_by);

        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_temporary_password_is_not_persisted_in_plaintext(): void
    {
        $response = $this->actingAs($this->account('admin'))
            ->post('/admin/staff', $this->payload());

        $response->assertStatus(201);

        $password = $response->viewData('temporaryPassword');

        $staff = User::where(
            'email',
            'new-coach@example.test'
        )->sole();

        $this->assertTrue(Hash::check(
            $password,
            $staff->password
        ));

        $this->assertNotSame($password, $staff->password);

        $this->assertStringNotContainsString(
            $password,
            AuditLog::query()->sole()->toJson()
        );

        $this->assertStringNotContainsString(
            $password,
            serialize(session()->all())
        );

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );
    }

    public function test_protected_role_cannot_be_created(): void
    {
        $this->actingAs($this->account('admin'))
            ->postJson('/admin/staff', $this->payload([
                'role' => 'developer',
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role');

        $this->assertDatabaseCount('users', 1);
    }

    public function test_duplicate_email_is_rejected(): void
    {
        $actor = $this->account('admin');

        $this->actingAs($actor)
            ->postJson('/admin/staff', $this->payload([
                'email' => $actor->email,
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_member_cannot_create_staff(): void
    {
        $this->actingAs($this->account('parent'))
            ->postJson('/admin/staff', $this->payload())
            ->assertForbidden();
    }

    public function test_coach_context_cannot_borrow_admin_access(): void
    {
        $user = $this->account('coach');
        $user->assignRole('admin');

        $this->actingAs($user)
            ->postJson('/admin/staff', $this->payload())
            ->assertForbidden();

        $this->assertDatabaseCount('users', 1);
    }

    public function test_untrusted_fields_are_ignored(): void
    {
        $actor = $this->account('admin');

        $this->actingAs($actor)
            ->post('/admin/staff', $this->payload([
                'is_active' => false,
                'must_change_password' => false,
                'created_by' => 999,
                'password' => 'InjectedPassword123!',
            ]))
            ->assertStatus(201);

        $staff = User::where(
            'email',
            'new-coach@example.test'
        )->sole();

        $this->assertTrue($staff->is_active);
        $this->assertTrue($staff->must_change_password);
        $this->assertEquals($actor->id, $staff->created_by);

        $this->assertFalse(Hash::check(
            'InjectedPassword123!',
            $staff->password
        ));
    }
}
