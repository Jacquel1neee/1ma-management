<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class AcademySettlementAccessPolicy
{
    public const OPERATIONAL = 'operational';

    public const SETTLEMENT_ONLY = 'settlement_only';

    public const DENIED = 'denied';

    public const LEGACY = 'legacy';

    public const CREATE_INVOICE = 'create_invoice';

    public const CREATE_OBLIGATION = 'create_obligation';

    public const SUBMIT_INCOMING = 'submit_incoming';

    public const REVIEW_INCOMING = 'review_incoming';

    public const RECONCILE_INCOMING = 'reconcile_incoming';

    public const SUBMIT_OUTGOING = 'submit_outgoing';

    public const REVIEW_OUTGOING = 'review_outgoing';

    public const RECONCILE_OUTGOING = 'reconcile_outgoing';

    public const GENERATE_EARNED_PAYROLL = 'generate_earned_payroll';

    public const READ_HISTORY = 'read_history';

    public const AUTHORIZE_INCOMING_RETRY = 'authorize_incoming_retry';

    public const AUTHORIZE_OUTGOING_RETRY = 'authorize_outgoing_retry';

    public function __construct(
        private AcademyModuleRuntime $runtime,
        private AcademyModuleRegistry $registry
    ) {}

    /**
     * Module lifecycle classification only.
     *
     * This is not actor authorization and must never
     * independently authorize a financial operation.
     */
    public function mode(
        int $organizationId,
        string $module
    ): string {
        if (
            $organizationId <= 0
            || ! array_key_exists(
                $module,
                $this->registry->catalog()
            )
        ) {
            return self::DENIED;
        }

        if (! config('academy-modules.enforcement_enabled', false)) {
            return self::LEGACY;
        }

        if (
            ! config('organization.authorization_enabled', false)
            || ! Schema::hasTable('organizations')
            || ! Schema::hasTable('academy_module_revisions')
        ) {
            return self::DENIED;
        }

        if (
            ! DB::table('organizations')
                ->where('id', $organizationId)
                ->where('is_active', true)
                ->exists()
        ) {
            return self::DENIED;
        }

        try {
            $revision = $this->registry->current(
                $organizationId
            );

            if ($revision === null) {
                return self::DENIED;
            }

            $modules = $revision['modules'] ?? null;

            if (! is_array($modules)) {
                return self::DENIED;
            }

            $normalized = $this->runtime
                ->validateDependencies($modules);

            if (
                $normalized !== $this->registry
                    ->normalize($modules)
            ) {
                return self::DENIED;
            }

            if (in_array($module, $modules, true)) {
                return $this->runtime->enabled(
                    $organizationId,
                    $module
                )
                    ? self::OPERATIONAL
                    : self::DENIED;
            }

            // An explicitly configured disabled module
            // is a settlement candidate, not a grant.

            return self::SETTLEMENT_ONLY;
        } catch (
            \JsonException
            |ValidationException
            |\TypeError $exception
        ) {
            return self::DENIED;
        }
    }

    /**
     * Classify known operations. Unknown operations
     * always fail closed.
     */
    public function isKnownOperation(
        string $operation
    ): bool {
        return in_array(
            $operation,
            [
                self::CREATE_INVOICE,
                self::CREATE_OBLIGATION,
                self::SUBMIT_INCOMING,
                self::REVIEW_INCOMING,
                self::RECONCILE_INCOMING,
                self::SUBMIT_OUTGOING,
                self::REVIEW_OUTGOING,
                self::RECONCILE_OUTGOING,
                self::GENERATE_EARNED_PAYROLL,
                self::READ_HISTORY,
                self::AUTHORIZE_INCOMING_RETRY,
                self::AUTHORIZE_OUTGOING_RETRY,
            ],
            true
        );
    }

    public function isSettlementOperation(
        string $operation
    ): bool {
        return in_array(
            $operation,
            [
                self::SUBMIT_INCOMING,
                self::REVIEW_INCOMING,
                self::RECONCILE_INCOMING,
                self::SUBMIT_OUTGOING,
                self::REVIEW_OUTGOING,
                self::RECONCILE_OUTGOING,
                self::GENERATE_EARNED_PAYROLL,
                self::READ_HISTORY,
                self::AUTHORIZE_INCOMING_RETRY,
                self::AUTHORIZE_OUTGOING_RETRY,
            ],
            true
        );
    }

    /**
     * Necessary lifecycle condition, not sufficient
     * permission to perform an operation.
     *
     * Record ownership, actor authorization, existing
     * obligations and receipt verification must be
     * checked independently by the relevant service.
     */
    public function permitsOperationClass(
        string $mode,
        string $operation
    ): bool {
        if (! $this->isKnownOperation($operation)) {
            return false;
        }

        return match ($mode) {
            self::OPERATIONAL => true,
            self::SETTLEMENT_ONLY => $this
                ->isSettlementOperation($operation),
            default => false,
        };
    }
}
