<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class AcademyFinancialModuleBoundary
{
    public function __construct(
        private AcademyModuleRuntime $runtime
    ) {}

    public function assertLocked(
        int $organizationId,
        array $modules = ['finance']
    ): void {
        if (! config('academy-modules.enforcement_enabled', false)) {
            return;
        }

        abort_unless(
            config('organization.authorization_enabled', false)
            && $organizationId > 0
            && DB::transactionLevel() > 0
            && $modules !== [],
            403
        );

        $organization = DB::table('organizations')
            ->where('id', $organizationId)
            ->where('is_active', true)
            ->lockForUpdate()
            ->first();

        abort_unless($organization, 403);

        foreach (array_unique($modules) as $module) {
            $this->runtime->requireEnabled(
                $organizationId,
                $module
            );
        }
    }
}
