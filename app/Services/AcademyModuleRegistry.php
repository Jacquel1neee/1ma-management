<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AcademyModuleRegistry
{
    public function catalog(): array
    {
        return config('academy-modules.catalog', []);
    }

    public function normalize(array $modules): array
    {
        $catalog = $this->catalog();

        if (! array_is_list($modules)) {
            throw ValidationException::withMessages([
                'modules' => 'A module list is required.',
            ]);
        }

        $result = [];

        foreach ($modules as $module) {
            if (
                ! is_string($module)
                || ! array_key_exists($module, $catalog)
                || in_array($module, $result, true)
            ) {
                throw ValidationException::withMessages([
                    'modules' => 'Invalid or duplicate module.',
                ]);
            }

            $result[] = $module;
        }

        sort($result, SORT_STRING);

        return $result;
    }

    public function current(int $organizationId): ?array
    {
        abort_unless($organizationId > 0, 404);

        $row = DB::table('academy_module_revisions')
            ->where('organization_id', $organizationId)
            ->orderByDesc('version')
            ->first();

        if (! $row) {
            return null;
        }

        $modules = json_decode(
            $row->enabled_modules,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        return [
            'version' => (int) $row->version,
            'modules' => $this->normalize($modules),
        ];
    }

    public function enabled(
        int $organizationId,
        string $module
    ): bool {
        if (
            $organizationId < 1
            || ! array_key_exists($module, $this->catalog())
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

        $current = $this->current($organizationId);

        return $current !== null
            && in_array(
                $module,
                $current['modules'],
                true
            );
    }
}
