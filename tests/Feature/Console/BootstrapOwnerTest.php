<?php

namespace Tests\Feature\Console;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class BootstrapOwnerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function bootstrap(
        string $password = 'TestingOwner123!',
        bool $confirm = true
    ) {
        $command = $this->artisan('1ma:bootstrap-owner')
            ->expectsQuestion('Owner name', 'Test Owner')
            ->expectsQuestion('Owner email', 'owner@example.test')
            ->expectsQuestion('Temporary password', $password)
            ->expectsQuestion('Confirm temporary password', $password);

        if (strlen($password) >= 12) {
            $command->expectsConfirmation(
                'Create the first owner account?',
                $confirm ? 'yes' : 'no'
            );
        }

        return $command;
    }

    public function test_first_owner_can_be_created(): void
    {
        $this->bootstrap()->assertExitCode(0);

        $owner = User::role('owner')->firstOrFail();

        $this->assertTrue($owner->is_active);
        $this->assertTrue($owner->must_change_password);
        $this->assertTrue(
            Hash::check('TestingOwner123!', $owner->password)
        );

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'staff',
            'action' => 'created',
            'subject_id' => $owner->id,
        ]);
    }

    public function test_duplicate_owner_is_blocked(): void
    {
        $owner = User::factory()->create();
        $owner->assignRole('owner');

        $this->artisan('1ma:bootstrap-owner')
            ->expectsOutput('An owner account already exists.')
            ->assertExitCode(1);

        $this->assertSame(1, User::role('owner')->count());
    }

    public function test_weak_password_is_rejected(): void
    {
        $this->bootstrap('123')->assertExitCode(1);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_cancelled_setup_creates_no_account(): void
    {
        $this->bootstrap(confirm: false)->assertExitCode(1);

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }
}
