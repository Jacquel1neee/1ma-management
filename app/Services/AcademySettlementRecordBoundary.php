<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use stdClass;

class AcademySettlementRecordBoundary
{
    public function __construct(
        private AcademySettlementAccessPolicy $policy
    ) {}

    /**
     * A necessary record-level settlement condition.
     *
     * This service does not authenticate actors, grant
     * payment permissions, verify receipts or post ledger
     * entries.
     *
     * Callers must retain their existing authorization,
     * recipient checks, outstanding balance validation,
     * retry restrictions and transaction boundaries.
     */
    public function assertExistingLocked(
        int $organizationId,
        string $operation,
        int $recordId
    ): void {
        abort_unless(
            config('academy-modules.enforcement_enabled', false)
            && config('organization.authorization_enabled', false)
            && DB::transactionLevel() > 0
            && $organizationId > 0
            && $recordId > 0,
            403
        );

        abort_unless(
            Schema::hasTable('organizations'),
            503
        );

        $organization = DB::table('organizations')
            ->where('id', $organizationId)
            ->where('is_active', true)
            ->lockForUpdate()
            ->first();

        abort_unless($organization, 403);

        $mode = $this->policy->mode(
            $organizationId,
            'finance'
        );

        abort_unless(
            $this->policy->isSettlementOperation($operation)
            && $this->policy->permitsOperationClass(
                $mode,
                $operation
            ),
            403
        );

        match ($operation) {
            AcademySettlementAccessPolicy::SUBMIT_INCOMING => $this->incomingInvoice(
                $organizationId,
                $recordId
            ),

            AcademySettlementAccessPolicy::SUBMIT_OUTGOING => $this->outgoingObligation(
                $organizationId,
                $recordId
            ),

            AcademySettlementAccessPolicy::REVIEW_INCOMING => $this->incomingSubmission(
                $organizationId,
                $recordId,
                'pending'
            ),

            AcademySettlementAccessPolicy::RECONCILE_INCOMING => $this->incomingSubmission(
                $organizationId,
                $recordId,
                'disputed'
            ),

            AcademySettlementAccessPolicy::REVIEW_OUTGOING => $this->outgoingSubmission(
                $organizationId,
                $recordId,
                'pending'
            ),

            AcademySettlementAccessPolicy::RECONCILE_OUTGOING => $this->outgoingSubmission(
                $organizationId,
                $recordId,
                'disputed'
            ),

            // Retry authorization, earned payroll and
            // history require separate record contracts.
            default => abort(403),
        };
    }

    private function record(
        string $table,
        int $organizationId,
        int $recordId,
        array $columns
    ): stdClass {
        abort_unless(
            Schema::hasTable($table)
            && Schema::hasColumns(
                $table,
                array_merge(
                    ['id', 'organization_id'],
                    $columns
                )
            ),
            503
        );

        $record = DB::table($table)
            ->where('organization_id', $organizationId)
            ->where('id', $recordId)
            ->lockForUpdate()
            ->first();

        // Missing and cross-tenant records produce the
        // same response to avoid existence disclosure.
        abort_unless($record, 403);

        return $record;
    }

    private function validCurrency(
        string $currency
    ): bool {
        return preg_match(
            '/\A[A-Z]{3}\z/',
            $currency
        ) === 1;
    }

    private function incomingInvoice(
        int $organizationId,
        int $invoiceId
    ): stdClass {
        $invoice = $this->record(
            'academy_invoices',
            $organizationId,
            $invoiceId,
            ['status', 'currency', 'total_minor']
        );

        abort_unless(
            in_array(
                $invoice->status,
                ['issued', 'partial'],
                true
            )
            && (int) $invoice->total_minor > 0
            && $this->validCurrency(
                (string) $invoice->currency
            ),
            403
        );

        return $invoice;
    }

    private function outgoingObligation(
        int $organizationId,
        int $obligationId
    ): stdClass {
        $obligation = $this->record(
            'academy_outgoing_obligations',
            $organizationId,
            $obligationId,
            [
                'status',
                'currency',
                'total_minor',
                'recipient_user_id',
            ]
        );

        abort_unless(
            in_array(
                $obligation->status,
                ['issued', 'partial'],
                true
            )
            && (int) $obligation->total_minor > 0
            && (int) $obligation->recipient_user_id > 0
            && $this->validCurrency(
                (string) $obligation->currency
            ),
            403
        );

        return $obligation;
    }

    private function incomingSubmission(
        int $organizationId,
        int $submissionId,
        string $requiredStatus
    ): void {
        $submission = $this->record(
            'academy_payment_submissions',
            $organizationId,
            $submissionId,
            [
                'invoice_id',
                'status',
                'currency',
                'amount_minor',
                'recipient_user_id',
                'submitted_by',
            ]
        );

        abort_unless(
            $submission->status === $requiredStatus
            && (int) $submission->amount_minor > 0
            && (int) $submission->invoice_id > 0
            && (int) $submission->recipient_user_id > 0
            && (int) $submission->submitted_by > 0
            && (int) $submission->recipient_user_id
                !== (int) $submission->submitted_by,
            403
        );

        $invoice = $this->incomingInvoice(
            $organizationId,
            (int) $submission->invoice_id
        );

        abort_unless(
            $invoice->currency === $submission->currency,
            403
        );
    }

    private function outgoingSubmission(
        int $organizationId,
        int $submissionId,
        string $requiredStatus
    ): void {
        $submission = $this->record(
            'academy_outgoing_submissions',
            $organizationId,
            $submissionId,
            [
                'obligation_id',
                'status',
                'currency',
                'amount_minor',
                'recipient_user_id',
                'payer_user_id',
            ]
        );

        abort_unless(
            $submission->status === $requiredStatus
            && (int) $submission->amount_minor > 0
            && (int) $submission->obligation_id > 0
            && (int) $submission->recipient_user_id > 0
            && (int) $submission->payer_user_id > 0
            && (int) $submission->recipient_user_id
                !== (int) $submission->payer_user_id,
            403
        );

        $obligation = $this->outgoingObligation(
            $organizationId,
            (int) $submission->obligation_id
        );

        abort_unless(
            $obligation->currency === $submission->currency
            && (int) $obligation->recipient_user_id
                === (int) $submission->recipient_user_id,
            403
        );
    }
}
