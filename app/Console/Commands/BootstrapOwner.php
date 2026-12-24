<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\OrganizationPermissionSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Role;

class BootstrapOwner extends Command
{
    protected $signature = '1ma:bootstrap-owner';

    protected $description = 'Securely initialize the first owner account';

    public function handle(AuditLogService $audit): int
    {
        if (
            config('organization.authorization_enabled', false)
            || config('organization.switching_enabled', false)
            || Organization::count() !== 1
        ) {
            $this->error(
                'Legacy owner bootstrap is disabled.'
            );

            return self::FAILURE;
        }

        if (User::role('owner')->exists()) {
            $this->error('An owner account already exists.');

            return self::FAILURE;
        }

        $role = Role::findByName('owner', 'web');

        $this->info('1MA Digital — Owner Account Setup');
        $this->newLine();

        $name = trim((string) $this->ask('Owner name'));
        $email = strtolower(trim((string) $this->ask('Owner email')));

        $password = (string) $this->secret('Temporary password');
        $confirmation = (string) $this->secret('Confirm temporary password');

        $validator = Validator::make([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $confirmation,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => [
                'required',
                'confirmed',
                Password::min(12)->letters()->numbers(),
            ],
        ]);

        if ($validator->fails() || strlen($password) > 72) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            if (strlen($password) > 72) {
                $this->error('Password exceeds 72 bytes.');
            }

            return self::FAILURE;
        }

        $this->newLine();
        $this->line("Name: {$name}");
        $this->line("Email: {$email}");
        $this->line('Role: Owner');
        $this->line('Force password change: YES');

        if (! $this->confirm('Create the first owner account?', false)) {
            $this->warn('Cancelled.');

            return self::FAILURE;
        }

        $user = DB::transaction(function () use (
            $role, $name, $email, $password, $audit
        ) {
            Role::query()
                ->whereKey($role->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (User::role('owner')->exists()) {
                throw new \RuntimeException('Owner already exists.');
            }

            $user = new User;

            $user->forceFill([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make($password),
                'is_active' => true,
                'must_change_password' => true,
            ])->saveOrFail();

            $user->assignRole($role);

            app(OrganizationPermissionSyncService::class)
                ->sync($user);

            $audit->record(
                module: 'staff',
                action: 'created',
                subject: $user,
                newValues: [
                    'name' => $name,
                    'email' => $email,
                    'roles' => ['owner'],
                    'is_active' => true,
                    'must_change_password' => true,
                ]
            );

            return $user;
        }, 3);

        $this->newLine();
        $this->info('Owner account created successfully.');
        $this->line("User ID: {$user->id}");
        $this->line('Role: Owner');
        $this->line('Account status: Active');
        $this->line('Password change required: YES');
        $this->line('Audit log: Recorded');
        $this->line('Password: Hidden');

        return self::SUCCESS;
    }
}
