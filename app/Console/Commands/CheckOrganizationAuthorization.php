<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\User;
use App\Services\ActiveRoleContext;
use App\Services\OrganizationContext;
use Illuminate\Console\Command;

class CheckOrganizationAuthorization extends Command
{
    protected $signature = '1ma:check-organization-authorization';

    protected $description = 'Compare effective legacy and organization permissions';

    public function handle(
        ActiveRoleContext $legacy,
        OrganizationContext $context
    ): int {
        $organization = Organization::query()
            ->where('slug', config('organization.default_slug'))
            ->firstOrFail();

        $issues = 0;
        $checked = 0;

        if (
            Organization::query()->count() !== 1
            || config('organization.switching_enabled', false)
        ) {
            $this->error('Single organization safety check failed.');

            return self::FAILURE;
        }

        foreach (User::query()->orderBy('id')->get() as $user) {
            $legacyRoles = $legacy->availableRoles($user)
                ->sort()->values();

            $organizationRoles = $context->availableRoles(
                $user,
                $organization->id
            )->sort()->values();

            if (! $user->is_active || $user->must_change_password) {
                if ($organizationRoles->isNotEmpty()) {
                    $issues++;

                    $this->error(
                        "User {$user->id}: Locked account has organization access"
                    );
                }

                $this->line("User {$user->id}: Account restricted");

                continue;
            }

            if ($legacyRoles->all() !== $organizationRoles->all()) {
                $issues++;

                $this->error("User {$user->id}: Role mismatch");
            }

            foreach ($legacyRoles as $role) {
                $checked++;

                $old = $legacy->permissionsFor($user, $role)
                    ->unique()->sort()->values();

                $new = $context->permissionsFor(
                    $user,
                    $organization->id,
                    $role
                )->unique()->sort()->values();

                $missing = $old->diff($new);
                $unexpected = $new->diff($old);

                if ($missing->isNotEmpty() || $unexpected->isNotEmpty()) {
                    $issues++;

                    $this->error(
                        "User {$user->id} / {$role}: MISMATCH"
                    );

                    $this->line(
                        'Missing: '.$missing->implode(', ')
                    );

                    $this->line(
                        'Unexpected: '.$unexpected->implode(', ')
                    );

                    continue;
                }

                $this->info(
                    "User {$user->id} / {$role}: PASS ({$new->count()} permissions)"
                );
            }

            if ($context->permissionsFor(
                $user,
                PHP_INT_MAX,
                'owner'
            )->isNotEmpty()) {
                $issues++;

                $this->error(
                    "User {$user->id}: Invalid organization access"
                );
            }
        }

        $this->newLine();

        $this->info("Role contexts checked: {$checked}");
        $this->info("Authorization mismatches: {$issues}");

        if ($issues !== 0) {
            return self::FAILURE;
        }

        $this->info('Authorization shadow check: PASS');

        return self::SUCCESS;
    }
}
