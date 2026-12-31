<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\User;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AcademyPaymentRetryAuthorizationService
{
    public function __construct(
        private AcademyFinanceAuthorization $finance,
        private AcademyOutgoingAuthorization $outgoing,
        private AcademyOutgoingObligationService $obligations,
        private OrganizationWriteTransaction $transaction,
        private AcademyPaymentRetryLifecycle $lifecycle,
        private AuditLogService $audit
    ) {}

    public function change(
        Request $request,
        string $direction,
        int $organizationId,
        int $submissionId,
        string $operation,
        ?int $authorizationId = null,
        ?string $resolution = null,
        ?string $reason = null,
        bool $finalTransferVerified = false,
        ?int $maximumMinor = null,
        int $validHours = 24
    ): int {
        abort_unless(
            in_array($direction, ['incoming', 'outgoing'], true),
            422
        );

        abort_unless(
            in_array($operation, ['issue', 'revoke'], true),
            422
        );

        $incoming = $direction === 'incoming';

        $authorization = $incoming
            ? app(AcademyIncomingSettlementAuthorization::class)
            : $this->outgoing;

        $resolveContext = static function () use (
            $authorization,
            $incoming,
            $request
        ): array {
            return $incoming
                ? $authorization->retryContext($request)
                : $authorization->context($request);
        };

        [$actor, $currentOrganization] =
            $resolveContext();

        abort_unless(
            (int) $currentOrganization === $organizationId,
            403
        );

        abort_unless(
            Schema::hasTable(
                'academy_'.$direction.'_retry_authorizations'
            ),
            503
        );

        return $this->transaction->run(
            $actor,
            function (
                Organization $organization,
                User $fresh
            ) use (
                $request,
                $resolveContext,
                $direction,
                $incoming,
                $organizationId,
                $submissionId,
                $operation,
                $authorizationId,
                $resolution,
                $reason,
                $finalTransferVerified,
                $maximumMinor,
                $validHours
            ): int {
                [$currentActor, $currentOrganization] =
                    $resolveContext();

                abort_unless(
                    (int) $organization->id === $organizationId
                    && (int) $currentOrganization === $organizationId
                    && (int) $currentActor->id === (int) $fresh->id,
                    403
                );

                if (
                    config('academy-modules.enforcement_enabled', false)
                ) {
                    $settlementEnabled = config(
                        'academy-modules.settlement_integration_enabled',
                        false
                    );

                    $mode = app(AcademySettlementAccessPolicy::class)
                        ->mode($organizationId, 'finance');

                    if (
                        $settlementEnabled
                        && $mode === AcademySettlementAccessPolicy::SETTLEMENT_ONLY
                    ) {
                        $recordOperation = $incoming
                            ? AcademySettlementAccessPolicy::RECONCILE_INCOMING
                            : AcademySettlementAccessPolicy::RECONCILE_OUTGOING;

                        app(AcademySettlementRecordBoundary::class)
                            ->assertExistingLocked(
                                $organizationId,
                                $recordOperation,
                                $submissionId
                            );
                    } else {
                        app(AcademyFinancialModuleBoundary::class)
                            ->assertLocked($organizationId);
                    }
                }

                $table = $incoming
                    ? 'academy_payment_submissions'
                    : 'academy_outgoing_submissions';

                $source = DB::table($table)
                    ->where('organization_id', $organizationId)
                    ->where('id', $submissionId)
                    ->lockForUpdate()
                    ->first();

                abort_unless($source, 404);

                $payerId = (int) (
                    $incoming
                        ? $source->submitted_by
                        : $source->payer_user_id
                );

                abort_unless(
                    (int) $source->recipient_user_id
                        === (int) $fresh->id
                    && $payerId !== (int) $fresh->id,
                    403
                );

                if (! $incoming) {
                    $this->outgoing->recipient(
                        $request,
                        $organizationId,
                        (int) $fresh->id,
                        $payerId
                    );
                }

                if ($operation === 'revoke') {
                    abort_unless($authorizationId, 422);

                    $this->lifecycle->revokeLocked(
                        $direction,
                        $organizationId,
                        $submissionId,
                        $authorizationId,
                        (int) $fresh->id
                    );

                    $id = $authorizationId;
                } else {
                    $payer = User::query()
                        ->whereKey($payerId)
                        ->lockForUpdate()
                        ->first();

                    abort_unless(
                        $payer
                        && $payer->is_active
                        && ! $payer->must_change_password
                        && ! $payer->isDeveloper(),
                        403
                    );

                    if ($incoming) {
                        $invoice = DB::table('academy_invoices')
                            ->where(
                                'organization_id',
                                $organizationId
                            )
                            ->where('id', $source->invoice_id)
                            ->whereIn(
                                'status',
                                ['issued', 'partial']
                            )
                            ->lockForUpdate()
                            ->first();

                        abort_unless($invoice, 422);

                        abort_unless(
                            $invoice->currency === $source->currency,
                            409
                        );

                        $confirmed = DB::table(
                            'academy_payment_allocations as allocation'
                        )
                            ->join(
                                'academy_payments as payment',
                                function ($join) {
                                    $join->on(
                                        'payment.id',
                                        '=',
                                        'allocation.payment_id'
                                    )->on(
                                        'payment.organization_id',
                                        '=',
                                        'allocation.organization_id'
                                    );
                                }
                            )
                            ->join(
                                'academy_payment_submissions as confirmed_source',
                                function ($join) {
                                    $join->on(
                                        'confirmed_source.id',
                                        '=',
                                        'payment.submission_id'
                                    )->on(
                                        'confirmed_source.organization_id',
                                        '=',
                                        'payment.organization_id'
                                    )->on(
                                        'confirmed_source.invoice_id',
                                        '=',
                                        'allocation.invoice_id'
                                    );
                                }
                            )
                            ->where('confirmed_source.status', 'confirmed')
                            ->whereColumn(
                                'confirmed_source.currency',
                                'payment.currency'
                            )
                            ->whereColumn(
                                'confirmed_source.recipient_user_id',
                                'payment.confirmed_by'
                            )
                            ->whereColumn(
                                'confirmed_source.submitted_by',
                                '!=',
                                'confirmed_source.recipient_user_id'
                            )
                            ->where(
                                'allocation.organization_id',
                                $organizationId
                            )
                            ->where(
                                'allocation.invoice_id',
                                $invoice->id
                            )

                            ->where(
                                'payment.currency',
                                $invoice->currency
                            )
                            ->sum('allocation.amount_minor');

                        $outstanding =
                            (int) $invoice->total_minor
                            - (int) $confirmed;
                    } else {
                        $balance = $this->obligations->outstanding(
                            $request,
                            $organizationId,
                            (int) $source->obligation_id
                        );

                        abort_unless(
                            in_array(
                                $balance['status'],
                                ['issued', 'partial'],
                                true
                            )
                            && $balance['currency']
                                === $source->currency,
                            422
                        );

                        $outstanding =
                            (int) $balance['outstanding_minor'];
                    }

                    if (
                        $maximumMinor === null
                        || $maximumMinor > (int) $source->amount_minor
                    ) {
                        throw new DomainException(
                            'Retry cannot exceed the original transfer amount.'
                        );
                    }

                    $grant = $this->lifecycle->issueLocked(
                        $direction,
                        $organizationId,
                        $submissionId,
                        (int) $fresh->id,
                        (string) $resolution,
                        (string) $reason,
                        $finalTransferVerified,
                        $maximumMinor,
                        $outstanding,
                        $validHours
                    );

                    $id = (int) $grant->id;
                }

                $this->audit->record(
                    module: 'payment_retries',
                    action: $operation === 'issue'
                        ? 'authorized'
                        : 'revoked',
                    actor: $fresh,
                    newValues: [
                        'direction' => $direction,
                        'submission_id' => $submissionId,
                        'authorization_id' => $id,
                        'payer_user_id' => $payerId,
                        'recipient_user_id' => (int) $fresh->id,
                    ],
                    request: $request,
                    organizationId: $organizationId
                );

                return $id;
            }
        );
    }
}
