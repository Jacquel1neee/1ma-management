<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Console\Command;

class CheckOrganizationPermissions extends Command
{
    protected $signature = '1ma:check-organization-permissions';

    protected $description = 'Check legacy and organization permission consistency';

    public function handle(): int
    {
        $organization = Organization::query()
            ->where('slug', config('organization.default_slug'))
            ->firstOrFail();

        $issues = 0;
        $checkedUsers = 0;
        $checkedRoles = 0;

        foreach (User::query()->orderBy('id')->get() as $user) {
            $checkedUsers++;

            $legacyRoles = $user->roles()
                ->where('guard_name', 'web')
                ->get();

            $membership = OrganizationMembership::query()
                ->where('organization_id', $organization->id)
                ->where('user_id', $user->id)
                ->first();

            if (! $membership) {
                if ($legacyRoles->isNotEmpty()) {
                    $this->error("User {$user->id}: Missing membership");
                    $issues++;
                }

                continue;
            }

            $assignments = $membership->assignedRoles()
                ->with(['role', 'customPermissions.permission'])
                ->get();

            $legacyNames = $legacyRoles
                ->pluck('name')->sort()->values()->all();

            $organizationNames = $assignments
                ->pluck('role.name')->sort()->values()->all();

            if ($legacyNames !== $organizationNames) {
                $this->error("User {$user->id}: Role mismatch");
                $issues++;
            }

            if ((bool) $membership->is_active !== (bool) $user->is_active) {
                $this->error("User {$user->id}: Status mismatch");
                $issues++;
            }

            foreach ($legacyRoles as $role) {
                $checkedRoles++;

                $assignment = $assignments
                    ->firstWhere('role_id', $role->id);

                if (! $assignment) {
                    $this->error("User {$user->id}: Missing role assignment");
                    $issues++;

                    continue;
                }

                $legacyPermissions = $user->rolePermissions()
                    ->where('role_id', $role->id)
                    ->with('permission')
                    ->get()
                    ->pluck('permission.name')
                    ->sort()
                    ->values()
                    ->all();

                $organizationPermissions = $assignment
                    ->customPermissions
                    ->pluck('permission.name')
                    ->sort()
                    ->values()
                    ->all();

                if ($legacyPermissions !== $organizationPermissions) {
                    $this->error(
                        "User {$user->id}: {$role->name} permission mismatch"
                    );

                    $issues++;
                }
            }

            $this->line(
                "User {$user->id}: ".$legacyRoles->pluck('name')->implode(', ')
            );
        }

        $this->newLine();

        $this->info("Users checked: {$checkedUsers}");
        $this->info("Roles checked: {$checkedRoles}");

        if ($issues > 0) {
            $this->error("Consistency issues: {$issues}");

            return self::FAILURE;
        }

        $this->info('Consistency issues: 0');
        $this->info('Permission consistency: PASS');

        return self::SUCCESS;
    }
}
