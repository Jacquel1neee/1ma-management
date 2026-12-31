<?php

namespace App\Services;

use App\Models\AcademyPaymentReceiptEvent;
use App\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AcademyPaymentReceiptService
{
    public function __construct(
        private AcademyFinanceAuthorization $authorization,
        private AuditLogService $audit,
    ) {}

    private function query(string $table, int $organizationId)
    {
        return DB::table($table)
            ->where('organization_id', $organizationId);
    }

    private function pendingSubmission(
        int $organizationId,
        int $submissionId,
        User $actor,
        bool $allowDisputed = false
    ): object {
        $submission = $this->query(
            'academy_payment_submissions',
            $organizationId
        )->where('id', $submissionId)
            ->lockForUpdate()
            ->first();

        abort_unless($submission, 404);

        abort_unless(
            $submission->recipient_user_id !== null
            && (int) $submission->recipient_user_id === (int) $actor->id
            && (int) $submission->submitted_by !== (int) $actor->id,
            403
        );

        if (
            $submission->status !== 'pending'
            && ! (
                $allowDisputed
                && $submission->status === 'disputed'
            )
        ) {
            throw new DomainException(
                'This payment submission has already been reviewed.'
            );
        }

        if ($submission->status === 'disputed') {
            if (
                $this->query(
                    'academy_payment_submissions',
                    $organizationId
                )->where(
                    'previous_submission_id',
                    $submissionId
                )->exists()
            ) {
                throw new DomainException(
                    'A replacement submission already exists.'
                );
            }
        }

        return $submission;
    }

    private function event(
        int $organizationId,
        int $submissionId,
        User $actor,
        string $event,
        string $status,
        ?int $actualAmount = null,
        ?string $issueCode = null,
        ?string $remarks = null,
        string $previousStatus = 'pending'
    ): void {
        $record = new AcademyPaymentReceiptEvent;

        $record->forceFill([
            'organization_id' => $organizationId,
            'submission_id' => $submissionId,
            'actor_id' => $actor->id,
            'event_type' => $event,
            'previous_status' => $previousStatus,
            'new_status' => $status,
            'actual_received_minor' => $actualAmount,
            'issue_code' => $issueCode,
            'remarks' => $remarks,
            'occurred_at_utc' => CarbonImmutable::now('UTC'),
        ])->saveOrFail();

        $notificationType = match ($event) {
            'receipt_confirmed' => 'payment_approved',
            'issue_reported' => 'payment_rejected',
            default => null,
        };

        if ($notificationType !== null) {
            app(AcademyPaymentNotificationService::class)
                ->record(
                    'incoming',
                    $organizationId,
                    $submissionId,
                    (int) $record->id,
                    $notificationType
                );
        }
    }

    public function confirm(
        Request $request,
        int $organizationId,
        int $submissionId,
        int $actualAmount,
        string $receivedOn,
        string $bankReference,
        ?string $remarks = null,
        bool $reconcile = false,
        bool $finalSettlementVerified = false,
        bool $receiptVerified = false
    ): int {
        if ($reconcile && ! $finalSettlementVerified) {
            throw new DomainException(
                'Final bank settlement must be verified.'
            );
        }

        return app(AcademyIncomingSettlementAuthorization::class)
            ->writeReceipt(
                $request,
                $organizationId,
                $submissionId,
                function (
                    Organization $organization,
                    User $actor
                ) use (
                    $request,
                    $submissionId,
                    $actualAmount,
                    $receivedOn,
                    $bankReference,
                    $remarks,
                    $reconcile,
                    $receiptVerified
                ): int {
                    $organizationId = (int) $organization->id;

                    if (
                        ! config('academy-modules.enforcement_enabled', false)
                        || ! config('academy-modules.settlement_integration_enabled', false)
                        || app(AcademySettlementAccessPolicy::class)->mode(
                            $organizationId,
                            'finance'
                        ) !== AcademySettlementAccessPolicy::SETTLEMENT_ONLY
                    ) {
                        app(AcademyFinancialModuleBoundary::class)
                            ->assertLocked($organizationId);
                    } else {
                        $settlementSource = DB::table('academy_payment_submissions')
                            ->where('organization_id', $organizationId)
                            ->where('id', $submissionId)
                            ->lockForUpdate()
                            ->first();

                        abort_unless($settlementSource, 403);

                        app(AcademySettlementServiceBoundary::class)
                            ->assertLocked(
                                $organizationId,
                                $settlementSource->status === 'disputed'
                                    ? AcademySettlementAccessPolicy::RECONCILE_INCOMING
                                    : AcademySettlementAccessPolicy::REVIEW_INCOMING,
                                $submissionId
                            );
                    }

                    $submission = $this->pendingSubmission(
                        $organizationId,
                        $submissionId,
                        $actor,
                        $reconcile
                    );

                    if ($submission) {
                        try {
                            app(AcademyRetryReservationGuard::class)
                                ->assertNoUnresolvedLocked(
                                    'incoming',
                                    (int) $submission->organization_id,
                                    (int) $submission->id
                                );
                        } catch (DomainException $exception) {
                            abort(409, $exception->getMessage());
                        }
                    }

                    if (! $reconcile && ! $receiptVerified) {
                        throw new DomainException(
                            'Actual bank receipt must be verified.'
                        );
                    }

                    if ($reconcile) {
                        if (
                            $submission->status !== 'disputed'
                            || $submission->issue_code !== 'wrong_amount'
                            || $submission->actual_received_minor === null
                            || (int) $submission->actual_received_minor <= 0
                            || $actualAmount !== (int) $submission->actual_received_minor
                            || $actualAmount > (int) $submission->amount_minor
                            || trim($remarks ?? '') === ''
                        ) {
                            throw new DomainException(
                                'Receipt is not eligible for formal reconciliation.'
                            );
                        }

                    }

                    app(AcademyPaymentProofStorage::class)->verify(
                        $organizationId,
                        $submission->proof_path,
                        $submission->proof_sha256
                    );

                    $bankReference = trim($bankReference);

                    $today = CarbonImmutable::now(
                        $organization->timezone
                    )->toDateString();

                    if (
                        $actualAmount <= 0
                        || $bankReference === ''
                        || mb_strlen($bankReference) > 120
                        || mb_strlen($remarks ?? '') > 500
                    ) {
                        throw new DomainException(
                            'Invalid receipt details.'
                        );
                    }

                    if (
                        ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $receivedOn)
                    ) {
                        throw new DomainException(
                            'Invalid receipt date.'
                        );
                    }

                    [$year, $month, $day] = array_map(
                        'intval',
                        explode('-', $receivedOn)
                    );

                    if (
                        ! checkdate($month, $day, $year)
                        || $receivedOn > $today
                        || $receivedOn < $submission->transferred_on
                    ) {
                        throw new DomainException(
                            'Invalid receipt date.'
                        );
                    }

                    if ((! $reconcile && $actualAmount !== (int) $submission->amount_minor)) {
                        throw new DomainException(
                            'Received amount differs from submitted amount. Report an issue first.'
                        );
                    }

                    $invoice = $this->query(
                        'academy_invoices',
                        $organizationId
                    )->where('id', $submission->invoice_id)
                        ->lockForUpdate()
                        ->first();

                    abort_unless($invoice, 404);

                    if (
                        ! in_array(
                            $invoice->status,
                            ['issued', 'partial'],
                            true
                        )
                        || $invoice->currency !== $submission->currency
                    ) {
                        throw new DomainException(
                            'Invoice cannot receive this payment.'
                        );
                    }

                    $account = $this->query(
                        'receiving_bank_accounts',
                        $organizationId
                    )->where(
                        'id',
                        $submission->receiving_bank_account_id
                    )->first();

                    if (
                        ! $account
                        || $account->recipient_user_id !== null
                        || ! $submission->bank_account_snapshot
                    ) {
                        throw new DomainException(
                            'Invalid academy receiving account.'
                        );
                    }

                    $received = (int) DB::table(
                        'academy_payment_allocations as a'
                    )->join(
                        'academy_payments as p',
                        function ($join) {
                            $join->on('p.id', '=', 'a.payment_id')
                                ->on(
                                    'p.organization_id',
                                    '=',
                                    'a.organization_id'
                                );
                        }
                    )->join(
                        'academy_payment_submissions as s',
                        function ($join) {
                            $join->on('s.id', '=', 'p.submission_id')
                                ->on(
                                    's.organization_id',
                                    '=',
                                    'p.organization_id'
                                )
                                ->on(
                                    's.invoice_id',
                                    '=',
                                    'a.invoice_id'
                                );
                        }
                    )->where('a.organization_id', $organizationId)
                        ->where('a.invoice_id', $invoice->id)
                        ->where('s.status', 'confirmed')
                        ->where('p.currency', $invoice->currency)
                        ->sum('a.amount_minor');

                    $remaining = (int) $invoice->total_minor - $received;

                    if ($actualAmount > $remaining) {
                        throw new DomainException(
                            'Payment exceeds the outstanding invoice balance.'
                        );
                    }

                    if (
                        $this->query(
                            'academy_payments',
                            $organizationId
                        )->where(
                            'bank_reference',
                            $bankReference
                        )->exists()
                    ) {
                        throw new DomainException(
                            'This bank reference has already been recorded.'
                        );
                    }

                    $paymentId = DB::table('academy_payments')
                        ->insertGetId([
                            'organization_id' => $organizationId,
                            'submission_id' => $submissionId,
                            'amount_minor' => $actualAmount,
                            'currency' => $invoice->currency,
                            'received_on' => $receivedOn,
                            'bank_reference' => $bankReference,
                            'confirmed_by' => $actor->id,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);

                    DB::table('academy_payment_allocations')->insert([
                        'organization_id' => $organizationId,
                        'payment_id' => $paymentId,
                        'invoice_id' => $invoice->id,
                        'amount_minor' => $actualAmount,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    $this->query(
                        'academy_payment_submissions',
                        $organizationId
                    )->where('id', $submissionId)->update([
                        'status' => 'confirmed',
                        'actual_received_minor' => $actualAmount,
                        'reviewed_by' => $actor->id,
                        'reviewed_at_utc' => CarbonImmutable::now('UTC'),
                        'review_reason' => $remarks,
                        'updated_at' => now(),
                    ]);

                    $invoiceStatus = $actualAmount === $remaining
                        ? 'paid'
                        : 'partial';

                    $this->query(
                        'academy_invoices',
                        $organizationId
                    )->where('id', $invoice->id)->update([
                        'status' => $invoiceStatus,
                        'updated_at' => now(),
                    ]);

                    $this->event(
                        $organizationId,
                        $submissionId,
                        $actor,
                        'receipt_confirmed',
                        'confirmed',
                        $actualAmount,
                        null,
                        $remarks,
                        previousStatus: $submission->status
                    );

                    $this->audit->record(
                        module: 'payment_receipts',
                        action: 'receipt_confirmed',
                        actor: $actor,
                        oldValues: [
                            'status' => $submission->status,
                            'invoice_status' => $invoice->status,
                        ],
                        newValues: [
                            'submission_id' => $submissionId,
                            'payment_id' => $paymentId,
                            'invoice_id' => $invoice->id,
                            'status' => 'confirmed',
                            'invoice_status' => $invoiceStatus,
                            'actual_received_minor' => $actualAmount,
                            'currency' => $invoice->currency,
                            'receipt_verified' => $receiptVerified || $reconcile,
                        ],
                        request: $request,
                        organizationId: $organizationId
                    );

                    app(AcademyEquipmentFinance::class)->receiptConfirmed(
                        $request,
                        $organizationId,
                        (int) $invoice->id,
                        $submissionId,
                        $actor
                    );

                    return (int) $paymentId;
                }
            );
    }

    public function reportIssue(
        Request $request,
        int $organizationId,
        int $submissionId,
        string $issueCode,
        string $remarks,
        ?int $actualAmount = null
    ): void {
        app(AcademyIncomingSettlementAuthorization::class)
            ->writeReceipt(
                $request,
                $organizationId,
                $submissionId,
                function (
                    Organization $organization,
                    User $actor
                ) use (
                    $request,
                    $submissionId,
                    $issueCode,
                    $remarks,
                    $actualAmount
                ): void {
                    $organizationId = (int) $organization->id;

                    if (
                        ! config('academy-modules.enforcement_enabled', false)
                        || ! config('academy-modules.settlement_integration_enabled', false)
                        || app(AcademySettlementAccessPolicy::class)->mode(
                            $organizationId,
                            'finance'
                        ) !== AcademySettlementAccessPolicy::SETTLEMENT_ONLY
                    ) {
                        app(AcademyFinancialModuleBoundary::class)
                            ->assertLocked($organizationId);
                    } else {
                        $settlementSource = DB::table('academy_payment_submissions')
                            ->where('organization_id', $organizationId)
                            ->where('id', $submissionId)
                            ->lockForUpdate()
                            ->first();

                        abort_unless($settlementSource, 403);

                        app(AcademySettlementServiceBoundary::class)
                            ->assertLocked(
                                $organizationId,
                                $settlementSource->status === 'disputed'
                                    ? AcademySettlementAccessPolicy::RECONCILE_INCOMING
                                    : AcademySettlementAccessPolicy::REVIEW_INCOMING,
                                $submissionId
                            );
                    }

                    $submission = $this->pendingSubmission(
                        $organizationId,
                        $submissionId,
                        $actor,
                        true
                    );

                    if ($submission) {
                        try {
                            app(AcademyRetryReservationGuard::class)
                                ->assertNoUnresolvedLocked(
                                    'incoming',
                                    (int) $submission->organization_id,
                                    (int) $submission->id
                                );
                        } catch (DomainException $exception) {
                            abort(409, $exception->getMessage());
                        }
                    }

                    $previousStatus = $submission->status;

                    if (
                        $this->query(
                            'academy_payments',
                            $organizationId
                        )->where(
                            'submission_id',
                            $submissionId
                        )->exists()
                    ) {
                        throw new DomainException(
                            'A confirmed payment cannot be reassessed.'
                        );
                    }

                    if (
                        $previousStatus === 'disputed'
                        && $submission->actual_received_minor !== null
                        && (int) $submission->actual_received_minor > 0
                        && (
                            $actualAmount === null
                            || $actualAmount < (int) $submission->actual_received_minor
                        )
                    ) {
                        throw new DomainException(
                            'Previously reported funds cannot be reduced without formal resolution.'
                        );
                    }

                    if (
                        $actualAmount !== null
                        && $actualAmount > 99999999
                    ) {
                        throw new DomainException(
                            'Invalid actual receipt amount.'
                        );
                    }

                    if (
                        $issueCode === 'not_received'
                        && $actualAmount !== null
                        && $actualAmount > 0
                    ) {
                        throw new DomainException(
                            'Positive receipts cannot be reported as not received.'
                        );
                    }

                    $remarks = trim($remarks);

                    if (
                        ! in_array($issueCode, [
                            'not_received',
                            'wrong_amount',
                            'wrong_account',
                            'wrong_proof',
                            'other',
                        ], true)
                        || $remarks === ''
                        || mb_strlen($remarks) > 500
                        || ($actualAmount !== null && $actualAmount < 0)
                    ) {
                        throw new DomainException(
                            'Invalid payment issue details.'
                        );
                    }

                    $this->query(
                        'academy_payment_submissions',
                        $organizationId
                    )->where('id', $submissionId)->update([
                        'status' => 'disputed',
                        'issue_code' => $issueCode,
                        'actual_received_minor' => $actualAmount,
                        'reviewed_by' => $actor->id,
                        'reviewed_at_utc' => CarbonImmutable::now('UTC'),
                        'review_reason' => $remarks,
                        'updated_at' => now(),
                    ]);

                    $this->event(
                        $organizationId,
                        $submissionId,
                        $actor,
                        'issue_reported',
                        'disputed',
                        $actualAmount,
                        $issueCode,
                        $remarks,
                        $previousStatus
                    );

                    $this->audit->record(
                        module: 'payment_receipts',
                        action: 'issue_reported',
                        actor: $actor,
                        oldValues: [
                            'status' => $previousStatus,
                        ],
                        newValues: [
                            'submission_id' => $submissionId,
                            'invoice_id' => $submission->invoice_id,
                            'status' => 'disputed',
                            'issue_code' => $issueCode,
                            'actual_received_minor' => $actualAmount,
                            'currency' => $submission->currency,
                        ],
                        request: $request,
                        organizationId: $organizationId
                    );
                }
            );
    }
}
