<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class AcademyEarnedPayrollCutoff
{
    private const REQUIRED_MODULES = [
        'coaching',
        'teaching',
        'payroll',
        'finance',
    ];

    public function __construct(
        private AcademyModuleRuntime $runtime,
        private AcademySettlementAccessPolicy $policy
    ) {}

    public function restrictLocked(
        Builder $query,
        int $organizationId
    ): Builder {
        if (
            ! config('academy-modules.enforcement_enabled', false)
            || ! config('academy-modules.settlement_integration_enabled', false)
        ) {
            return $query;
        }

        abort_unless(
            config('organization.authorization_enabled', false)
            && $organizationId > 0
            && DB::transactionLevel() > 0,
            403
        );

        abort_unless(
            Schema::hasTable('academy_module_revisions')
            && Schema::hasColumn(
                'academy_module_revisions',
                'created_at'
            )
            && Schema::hasColumn(
                'academy_teaching_records',
                'reviewed_at_utc'
            ),
            503
        );

        $organization = DB::table('organizations')
            ->where('id', $organizationId)
            ->where('is_active', true)
            ->lockForUpdate()
            ->first();

        abort_unless($organization, 403);

        $settlementOnly = false;

        foreach (self::REQUIRED_MODULES as $module) {
            $mode = $this->policy->mode(
                $organizationId,
                $module
            );

            abort_unless(
                in_array(
                    $mode,
                    [
                        AcademySettlementAccessPolicy::OPERATIONAL,
                        AcademySettlementAccessPolicy::SETTLEMENT_ONLY,
                    ],
                    true
                ),
                403
            );

            if (
                $mode ===
                AcademySettlementAccessPolicy::SETTLEMENT_ONLY
            ) {
                $settlementOnly = true;
            }
        }

        // Preserve existing operational payroll behavior.
        if (! $settlementOnly) {
            return $query;
        }

        $revisions = DB::table('academy_module_revisions')
            ->where('organization_id', $organizationId)
            ->orderBy('version')
            ->lockForUpdate()
            ->get([
                'version',
                'enabled_modules',
                'created_at',
            ]);

        $windows = [];

        $openedAt = null;
        $previousAt = null;
        $expectedVersion = 1;

        foreach ($revisions as $revision) {
            abort_unless(
                (int) $revision->version === $expectedVersion,
                409,
                'Payroll module history is incomplete.'
            );

            $expectedVersion++;

            abort_unless(
                is_string($revision->created_at)
                && trim($revision->created_at) !== '',
                409,
                'Payroll module history timestamp is missing.'
            );

            try {
                $modules = $this->runtime->validateDependencies(
                    json_decode(
                        $revision->enabled_modules,
                        true,
                        512,
                        JSON_THROW_ON_ERROR
                    )
                );

                $changedAt = CarbonImmutable::parse(
                    $revision->created_at,
                    config('app.timezone', 'UTC')
                )->utc();
            } catch (
                \JsonException
                |ValidationException
                |\TypeError
                |\InvalidArgumentException $exception
            ) {
                abort(
                    409,
                    'Payroll module history is invalid.'
                );
            }

            abort_if(
                $previousAt !== null
                && $changedAt->lessThan($previousAt),
                409,
                'Payroll module history is out of order.'
            );

            $previousAt = $changedAt;

            $operational = true;

            foreach (self::REQUIRED_MODULES as $module) {
                if (
                    ! $this->runtime->availableIn(
                        $module,
                        $modules
                    )
                ) {
                    $operational = false;

                    break;
                }
            }

            if ($operational && $openedAt === null) {
                $openedAt = $changedAt;
            }

            if (! $operational && $openedAt !== null) {
                $windows[] = [
                    $openedAt->format('Y-m-d H:i:s'),
                    $changedAt->format('Y-m-d H:i:s'),
                ];

                $openedAt = null;
            }
        }

        // Settlement-only must have a closed operational period.
        abort_unless(
            $openedAt === null,
            409,
            'Payroll module history is inconsistent.'
        );

        if ($windows === []) {
            return $query->whereRaw('1 = 0');
        }

        $now = CarbonImmutable::now('UTC')
            ->format('Y-m-d H:i:s');

        return $query
            ->whereNotNull('teaching.reviewed_at_utc')
            ->where('teaching.reviewed_at_utc', '<=', $now)
            ->where(function (Builder $eligible) use ($windows) {
                foreach ($windows as [$start, $end]) {
                    $eligible->orWhere(
                        function (Builder $window) use ($start, $end) {
                            $window
                                ->whereBetween(
                                    'sessions.ends_at_utc',
                                    [$start, $end]
                                )
                                ->whereBetween(
                                    'teaching.reviewed_at_utc',
                                    [$start, $end]
                                );
                        }
                    );
                }
            });
    }
}
