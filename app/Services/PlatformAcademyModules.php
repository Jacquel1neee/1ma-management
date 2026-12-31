<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PlatformAcademyModules
{
    public function __construct(
        private PlatformContext $context,
        private PlatformDeveloperAuthorization $authorization,
        private AcademyModuleRegistry $registry
    ) {}

    private function authorize(Request $request): User
    {
        abort_unless(
            config('academy-modules.management_enabled', false)
                === true,
            404
        );

        abort_unless(
            $request === app('request')
            && $request->hasSession()
            && $request->user() instanceof User
            && $request->attributes->get('platform_active') === true,
            403
        );

        $actor = User::query()
            ->find($request->user()->getKey());

        $allowed = config(
            'academy-modules.authorized_user_ids',
            []
        );

        abort_unless(
            $actor
            && $this->authorization->eligible($actor)
            && $this->context->resolve(
                $actor,
                $request->session()
            )
            && is_array($allowed)
            && in_array((int) $actor->id, $allowed, true),
            403
        );

        return $actor;
    }

    public function overview(
        Request $request,
        int $organizationId
    ): array {
        $this->authorize($request);

        abort_unless(
            DB::table('organizations')
                ->where('id', $organizationId)
                ->exists(),
            404
        );

        $current = $this->registry->current($organizationId);

        return [
            'organization_id' => $organizationId,
            'configured' => $current !== null,
            'version' => $current['version'] ?? 0,
            'modules' => $current['modules'] ?? [],
            'catalog' => $this->registry->catalog(),
        ];
    }

    public function replace(
        Request $request,
        int $organizationId,
        array $modules,
        int $expectedVersion,
        #[\SensitiveParameter] string $password
    ): array {
        $actor = $this->authorize($request);

        if ($expectedVersion < 0) {
            throw ValidationException::withMessages([
                'version' => 'Invalid configuration version.',
            ]);
        }

        $normalized = $this->registry->normalize($modules);

        if (config('academy-modules.enforcement_enabled', false)) {
            $normalized = app(AcademyModuleRuntime::class)
                ->validateDependencies($normalized);
        }

        return DB::transaction(function () use (
            $request,
            $actor,
            $organizationId,
            $normalized,
            $expectedVersion,
            $password
        ) {
            $organization = DB::table('organizations')
                ->where('id', $organizationId)
                ->lockForUpdate()
                ->first();

            abort_unless($organization, 404);

            $fresh = User::query()
                ->whereKey($actor->id)
                ->lockForUpdate()
                ->first();

            abort_unless(
                $fresh
                && $this->authorize($request)->is($fresh)
                && $password !== ''
                && strlen($password) <= 72
                && Hash::check($password, $fresh->password),
                403
            );

            $previous = DB::table('academy_module_revisions')
                ->where('organization_id', $organizationId)
                ->orderByDesc('version')
                ->lockForUpdate()
                ->first();

            $version = (int) ($previous->version ?? 0);

            abort_unless($expectedVersion === $version, 409);

            $before = $previous
                ? $this->registry->normalize(
                    json_decode(
                        $previous->enabled_modules,
                        true,
                        512,
                        JSON_THROW_ON_ERROR
                    )
                )
                : [];

            if ($previous && $before === $normalized) {
                return [
                    'organization_id' => $organizationId,
                    'version' => $version,
                    'modules' => $before,
                    'changed' => false,
                ];
            }

            if (config('academy-modules.enforcement_enabled', false)) {
                $effectiveBefore = $before;

                if (
                    ! $previous
                    && $organization->is_active
                    && config(
                        'academy-modules.legacy_unconfigured_enabled',
                        true
                    )
                ) {
                    $effectiveBefore = array_keys(
                        $this->registry->catalog()
                    );
                }

                app(AcademyModuleFinancialProtection::class)
                    ->assertRemovalAllowed(
                        $organizationId,
                        $effectiveBefore,
                        $normalized
                    );
            }

            $added = array_values(
                array_diff($normalized, $before)
            );

            $removed = array_values(
                array_diff($before, $normalized)
            );

            DB::table('academy_module_revisions')->insert([
                'uuid' => (string) Str::uuid(),
                'organization_id' => $organizationId,
                'changed_by' => $fresh->id,
                'version' => $version + 1,
                'enabled_modules' => json_encode(
                    $normalized,
                    JSON_THROW_ON_ERROR
                ),
                'added_modules' => json_encode(
                    $added,
                    JSON_THROW_ON_ERROR
                ),
                'removed_modules' => json_encode(
                    $removed,
                    JSON_THROW_ON_ERROR
                ),
                'created_at' => now(),
            ]);

            return [
                'organization_id' => $organizationId,
                'version' => $version + 1,
                'modules' => $normalized,
                'changed' => true,
            ];
        }, 3);
    }
}
