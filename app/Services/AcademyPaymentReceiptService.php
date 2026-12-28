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
        User $actor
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

        if ($submission->status !== 'pending') {
            throw new DomainException(
                'This payment submission has already been reviewed.'
            );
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
        ?string $remarks = null
    ): void {
        $record = new AcademyPaymentReceiptEvent;

        $record->forceFill([
            'organization_id' => $organizationId,
            'submission_id' => $submissionId,
            'actor_id' => $actor->id,
            'event_type' => $event,
            'previous_status' => 'pending',
            'new_status' => $status,
            'actual_received_minor' => $actualAmount,
            'issue_code' => $issueCode,
            'remarks' => $remarks,
            'occurred_at_utc' => CarbonImmutable::now('UTC'),
        ])->saveOrFail();
    }

    public function confirm(
        Request $request,
        int $organizationId,
        int $submissionId,
        int $actualAmount,
        string $receivedOn,
        string $bankReference,
        ?string $remarks = null
    ): int {
        return $this->authorization->write(
            $request,
            $organizationId,
            function (
                Organization $organization,
                User $actor
            ) use (
                $request,
                $submissionId,
                $actualAmount,
                $receivedOn,
                $bankReference,
                $remarks
            ): int {
                $organizationId = (int) $organization->id;

                $submission = $this->pendingSubmission(
                    $organizationId,
                    $submissionId,
                    $actor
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

                if ($actualAmount !== (int) $submission->amount_minor) {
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
                    $remarks
                );

                $this->audit->record(
                    module: 'payment_receipts',
                    action: 'receipt_confirmed',
                    actor: $actor,
                    oldValues: [
                        'status' => 'pending',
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
                    ],
                    request: $request,
                    organizationId: $organizationId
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
        $this->authorization->write(
            $request,
            $organizationId,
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

                $submission = $this->pendingSubmission(
                    $organizationId,
                    $submissionId,
                    $actor
                );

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
                    $remarks
                );

                $this->audit->record(
                    module: 'payment_receipts',
                    action: 'issue_reported',
                    actor: $actor,
                    oldValues: [
                        'status' => 'pending',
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
