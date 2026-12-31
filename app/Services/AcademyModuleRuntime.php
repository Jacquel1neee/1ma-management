<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use JsonException;

class AcademyModuleRuntime
{
    public function __construct(
        private AcademyModuleRegistry $registry
    ) {}

    public function modulesForPermission(
        string $permission
    ): array {
        $prefix = explode('.', $permission, 2)[0];

        return match ($prefix) {
            'students', 'guardians' => ['students'],
            'coaches', 'classes', 'coaching' => ['coaching'],
            'attendance' => ['attendance'],
            'teaching' => ['teaching'],
            'membership', 'memberships' => ['membership'],
            'payments', 'invoices', 'finance' => ['finance'],
            'payroll' => ['payroll'],
            'grading' => ['grading'],
            'competitions' => ['competitions'],
            'store', 'equipment' => ['equipment'],
            'family', 'profile', 'member_portal' => ['member_portal'],
            'website' => ['website'],
            'pwa' => ['pwa'],
            default => [],
        };
    }

    public function enabled(
        int $organizationId,
        string $module
    ): bool {
        if (
            $organizationId < 1
            || ! array_key_exists(
                $module,
                $this->registry->catalog()
            )
        ) {
            return false;
        }

        if (! config('academy-modules.enforcement_enabled', false)) {
            return true;
        }

        if (
            ! Schema::hasTable('organizations')
            || ! Schema::hasTable('academy_module_revisions')
        ) {
            return false;
        }

        $active = DB::table('organizations')
            ->where('id', $organizationId)
            ->where('is_active', true)
            ->exists();

        if (! $active) {
            return false;
        }

        try {
            $current = $this->registry->current(
                $organizationId
            );
        } catch (JsonException|ValidationException|\TypeError) {
            return false;
        }

        if ($current === null) {
            return config(
                'academy-modules.legacy_unconfigured_enabled',
                false
            ) === true;
        }

        return $this->availableIn(
            $module,
            $current['modules']
        );
    }

    public function availableIn(
        string $module,
        array $modules
    ): bool {
        return $this->resolveDependencies(
            $module,
            $modules,
            []
        );
    }

    private function resolveDependencies(
        string $module,
        array $modules,
        array $visiting
    ): bool {
        if (
            ! array_key_exists(
                $module,
                $this->registry->catalog()
            )
            || ! in_array($module, $modules, true)
            || in_array($module, $visiting, true)
        ) {
            return false;
        }

        $visiting[] = $module;

        $dependencies = config(
            'academy-modules.dependencies.'.$module,
            []
        );

        if (! is_array($dependencies)) {
            return false;
        }

        foreach ($dependencies as $dependency) {
            if (
                ! is_string($dependency)
                || ! $this->resolveDependencies(
                    $dependency,
                    $modules,
                    $visiting
                )
            ) {
                return false;
            }
        }

        return true;
    }

    public function validateDependencies(
        array $modules
    ): array {
        $modules = $this->registry->normalize($modules);

        foreach ($modules as $module) {
            if (! $this->availableIn($module, $modules)) {
                throw ValidationException::withMessages([
                    'modules' => "Missing or invalid dependencies for {$module}.",
                ]);
            }
        }

        return $modules;
    }

    public function allowsPermission(
        int $organizationId,
        string $permission
    ): bool {
        foreach ($this->modulesForPermission($permission) as $module) {
            if (! $this->enabled($organizationId, $module)) {
                return false;
            }
        }

        return true;
    }

    public function requireEnabled(
        int $organizationId,
        string $module
    ): void {
        abort_unless(
            $this->enabled($organizationId, $module),
            403,
            'This academy module is unavailable.'
        );
    }
}
