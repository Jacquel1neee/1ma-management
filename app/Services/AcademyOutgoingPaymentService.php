<?php

namespace App\Services;

use App\Models\AcademyOutgoingObligation;
use App\Models\AcademyOutgoingPayment;
use App\Models\AcademyOutgoingReceiptEvent;
use App\Models\AcademyOutgoingSubmission;
use App\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Throwable;

class AcademyOutgoingPaymentService
{
    public function __construct(
        private AcademyOutgoingAuthorization $authorization,
        private OrganizationWriteTransaction $transaction,
        private AcademyOutgoingObligationService $obligations,
        private AcademyPaymentProofStorage $storage,
        private AuditLogService $audit
    ) {}

    private function date(
        string $value,
        Organization $organization
    ): string {
        abort_unless(
            preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value),
            422
        );

        [$year, $month, $day] = array_map(
            'intval',
            explode('-', $value)
        );

        abort_unless(
            checkdate($month, $day, $year),
            422
        );

        abort_unless(
            $value <= CarbonImmutable::now(
                $organization->timezone
            )->format('Y-m-d'),
            422
        );

        return $value;
    }

    private function reference(string $reference): string
    {
        $reference = mb_strtoupper(trim($reference));

        abort_unless(
            $reference !== ''
            && mb_strlen($reference) <= 120
            && ! preg_match('/[\x00-\x1F\x7F]/', $reference),
            422
        );

        return $reference;
    }

    private function obligation(
        int $organizationId,
        int $obligationId
    ): AcademyOutgoingObligation {
        return AcademyOutgoingObligation::query()
            ->where('organization_id', $organizationId)
            ->whereKey($obligationId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function submission(
        int $organizationId,
        int $submissionId
    ): AcademyOutgoingSubmission {
        return AcademyOutgoingSubmission::query()
            ->where('organization_id', $organizationId)
            ->whereKey($submissionId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function event(
        Request $request,
        User $actor,
        AcademyOutgoingSubmission $submission,
        string $action,
        ?string $previousStatus = null,
        ?string $remarks = null
    ): void {
        $event = new AcademyOutgoingReceiptEvent;

        $event->forceFill([
            'organization_id' => $submission->organization_id,
            'submission_id' => $submission->id,
            'actor_id' => $actor->id,
            'event_type' => $action,
            'previous_status' => $previousStatus,
            'new_status' => $submission->status,
            'actual_received_minor' => $submission->actual_received_minor,
            'issue_code' => $submission->issue_code,
            'remarks' => $remarks,
            'occurred_at_utc' => now('UTC'),
        ])->saveOrFail();

        $notificationType = match ($action) {
            'proof_submitted' => 'proof_submitted',
            'proof_resubmitted' => 'proof_resubmitted',
            'receipt_confirmed' => 'payment_approved',
            'issue_reported' => 'payment_rejected',
            default => null,
        };

        if ($notificationType !== null) {
            app(AcademyPaymentNotificationService::class)
                ->record(
                    'outgoing',
                    (int) $submission->organization_id,
                    (int) $submission->id,
                    (int) $event->id,
                    $notificationType
                );
        }

        $this->audit->record(
            module: 'outgoing_payments',
            action: $action,
            actor: $actor,
            subject: $submission,
            newValues: [
                'obligation_id' => $submission->obligation_id,
                'submission_id' => $submission->id,
                'recipient_user_id' => $submission->recipient_user_id,
                'payer_user_id' => $submission->payer_user_id,
                'amount_minor' => $submission->amount_minor,
                'actual_received_minor' => $submission->actual_received_minor,
                'currency' => $submission->currency,
                'status' => $submission->status,
                'issue_code' => $submission->issue_code,
            ],
            request: $request,
            organizationId: (int) $submission->organization_id
        );
    }

    public function submit(
        Request $request,
        int $organizationId,
        int $obligationId,
        int $bankId,
        int $amountMinor,
        string $transferredOn,
        string $reference,
        UploadedFile $proof,
        string $password,
        ?int $previousSubmissionId = null
    ): int {
        $this->authorization->owner(
            $request,
            $organizationId
        );

        abort_unless(
            $amountMinor > 0
            && $amountMinor <= 99999999,
            422
        );

        abort_unless(
            DB::transactionLevel() === 0,
            409,
            'Payment proof requires an independent transaction.'
        );

        $reference = $this->reference($reference);

        $stored = null;

        try {
            return $this->authorization->ownerWrite(
                $request,
                $organizationId,
                function (
                    Organization $organization,
                    User $actor
                ) use (
                    $request,
                    $organizationId,
                    $obligationId,
                    $bankId,
                    $amountMinor,
                    $transferredOn,
                    $reference,
                    $proof,
                    $password,
                    $previousSubmissionId,
                    &$stored
                ) {
                    abort_unless(
                        Hash::check($password, $actor->password),
                        403
                    );

                    $obligation = $this->obligation(
                        $organizationId,
                        $obligationId
                    );

                    $recipientId = (int) $obligation->recipient_user_id;

                    abort_if(
                        (int) $actor->id === $recipientId,
                        403
                    );

                    $this->authorization->eligibleRecipient(
                        $organizationId,
                        $recipientId
                    );

                    $bank = $this->authorization->receivingAccount(
                        $organizationId,
                        $recipientId,
                        $bankId
                    );

                    abort_unless(
                        in_array(
                            $obligation->status,
                            ['issued', 'partial'],
                            true
                        ),
                        422
                    );

                    $balance = $this->obligations->outstanding(
                        $request,
                        $organizationId,
                        $obligationId
                    );

                    abort_if(
                        $amountMinor > $balance['outstanding_minor'],
                        422
                    );

                    $this->date($transferredOn, $organization);

                    abort_if(
                        $transferredOn <
                            $obligation->issued_on->format('Y-m-d'),
                        422
                    );

                    $history = AcademyOutgoingSubmission::query()
                        ->where('organization_id', $organizationId)
                        ->where('obligation_id', $obligationId);

                    abort_if(
                        (clone $history)
                            ->where('status', 'pending')
                            ->exists(),
                        422,
                        'A payment is already awaiting confirmation.'
                    );

                    $latest = (clone $history)
                        ->orderByDesc('id')
                        ->lockForUpdate()
                        ->first();

                    // A disputed transfer with reported funds received,
                    // or an unknown received amount, requires reconciliation.
                    // Never instruct the payer to repeat an uncertain transfer.
                    if ($latest && $latest->status === 'disputed') {
                        abort_unless(
                            $latest->actual_received_minor === 0
                            && in_array($latest->issue_code, ['not_received', 'wrong_proof'], true),
                            409,
                            'Reconcile the previous transfer before submitting another payment.'
                        );
                    }

                    if ($previousSubmissionId !== null) {
                        abort_unless(
                            $latest
                            && (int) $latest->id === $previousSubmissionId
                            && $latest->status === 'disputed'
                            && (int) $latest->payer_user_id ===
                                (int) $actor->id,
                            422
                        );

                        abort_if(
                            (clone $history)
                                ->where(
                                    'previous_submission_id',
                                    $previousSubmissionId
                                )->exists(),
                            422
                        );
                    } else {
                        abort_if(
                            $latest && $latest->status === 'disputed',
                            422,
                            'Resolve the disputed submission first.'
                        );
                    }

                    // A proof correction is not a new bank transfer.
                    if (
                        $previousSubmissionId !== null
                        && $latest->issue_code === 'wrong_proof'
                    ) {
                        abort_unless(
                            (int) $latest->amount_minor === $amountMinor
                            && $latest->transferred_on->format('Y-m-d') === $transferredOn
                            && (int) $latest->receiving_bank_account_id === (int) $bank->id
                            && (int) $latest->recipient_user_id === $recipientId
                            && $latest->currency === $obligation->currency
                            && $this->reference($latest->transfer_reference) === $reference,
                            422,
                            'A proof correction must preserve the original transfer details.'
                        );
                    }

                    $retryGrant = null;

                    if ($previousSubmissionId !== null) {
                        try {
                            // Optional legacy retry authorization.
                            // A rejected proof may be resubmitted without
                            // requesting a separate authorization.
                            app(AcademyRetryReservationGuard::class)
                                ->assertNoUnresolvedLocked(
                                    'outgoing',
                                    $organizationId,
                                    $previousSubmissionId
                                );

                            $legacyRetryExists = DB::table(
                                'academy_outgoing_retry_authorizations'
                            )
                                ->where('organization_id', $organizationId)
                                ->where('submission_id', $previousSubmissionId)
                                ->exists();

                            if ($legacyRetryExists) {
                                $retryGrant = app(
                                    AcademyPaymentRetryLifecycle::class
                                )->requireActiveLocked(
                                    'outgoing',
                                    $organizationId,
                                    $previousSubmissionId,
                                    (int) $actor->id,
                                    $recipientId,
                                    $obligation->currency,
                                    $amountMinor

                                );
                            }
                        } catch (DomainException $exception) {
                            abort(422, $exception->getMessage());
                        }
                    }

                    $duplicate = AcademyOutgoingSubmission::query()
                        ->where('organization_id', $organizationId)
                        ->where('transfer_reference', $reference);

                    if ($previousSubmissionId !== null) {
                        $ancestorIds = [];
                        $ancestor = $latest;

                        while ($ancestor !== null) {
                            $ancestorId = (int) $ancestor->id;

                            abort_if(
                                in_array($ancestorId, $ancestorIds, true)
                                || $ancestor->status !== 'disputed'
                                || (int) $ancestor->payer_user_id !== (int) $actor->id
                                || (int) $ancestor->recipient_user_id !== $recipientId,
                                409
                            );

                            $ancestorIds[] = $ancestorId;

                            if ($ancestor->previous_submission_id === null) {
                                break;
                            }

                            $ancestor = (clone $history)
                                ->where('id', $ancestor->previous_submission_id)
                                ->lockForUpdate()
                                ->first();

                            abort_unless($ancestor, 409);
                        }

                        $duplicate->whereNotIn('id', $ancestorIds);
                    }

                    abort_if($duplicate->exists(), 422);

                    // Do not create another file if a transaction retry
                    // follows a storage operation.
                    abort_if($stored !== null, 409);

                    try {
                        $stored = $this->storage->store(
                            $organizationId,
                            $proof
                        );
                    } catch (DomainException $exception) {
                        abort(422, $exception->getMessage());
                    }

                    $submission = new AcademyOutgoingSubmission;

                    $submission->forceFill([
                        'organization_id' => $organizationId,
                        'obligation_id' => $obligationId,
                        'payer_user_id' => $actor->id,
                        'recipient_user_id' => $recipientId,
                        'receiving_bank_account_id' => $bank->id,
                        'previous_submission_id' => $previousSubmissionId,
                        'amount_minor' => $amountMinor,
                        'currency' => $obligation->currency,
                        'transferred_on' => $transferredOn,
                        'transfer_reference' => $reference,
                        'proof_path' => $stored['proof_path'],
                        'proof_sha256' => $stored['proof_sha256'],
                        'bank_account_snapshot' => [
                            'bank_name' => $bank->bank_name,
                            'account_holder' => $bank->account_holder,
                            'account_number' => $bank->account_number,
                        ],
                        'status' => 'pending',
                    ])->save();

                    if ($retryGrant !== null) {
                        try {
                            app(AcademyPaymentRetryLifecycle::class)
                                ->consumeLocked(
                                    'outgoing',
                                    $organizationId,
                                    $previousSubmissionId,
                                    (int) $retryGrant->id,
                                    (int) $submission->id
                                );
                        } catch (DomainException $exception) {
                            abort(422, $exception->getMessage());
                        }
                    }

                    $this->event(
                        $request,
                        $actor,
                        $submission,
                        $previousSubmissionId === null
                            ? 'proof_submitted'
                            : 'proof_resubmitted'
                    );

                    return (int) $submission->id;
                }
            );
        } catch (Throwable $exception) {
            if ($stored !== null) {
                try {
                    // Retain the file if database commit state
                    // cannot be verified safely.
                    if (
                        DB::transactionLevel() === 0
                        && ! DB::table('academy_outgoing_submissions')
                            ->where('organization_id', $organizationId)
                            ->where('proof_path', $stored['proof_path'])
                            ->exists()
                    ) {
                        $this->storage->discardUncommitted(
                            $organizationId,
                            $stored['proof_path']
                        );
                    }
                } catch (Throwable) {
                    // Retain uncertain files for reconciliation.
                }
            }

            throw $exception;
        }
    }

    public function review(
        Request $request,
        int $organizationId,
        int $submissionId,
        string $operation,
        ?int $actualMinor,
        ?string $receivedOn,
        ?string $bankReference,
        ?string $issueCode,
        ?string $remarks,
        bool $receiptVerified = false,
        bool $finalSettlementVerified = false
    ): ?int {
        [$actor, $currentOrganization] =
            $this->authorization->context($request);

        abort_unless(
            $currentOrganization === $organizationId,
            403
        );

        abort_unless(
            in_array($operation, ['confirm', 'issue', 'reconcile'], true),
            422
        );

        abort_if(
            $operation === 'reconcile'
            && ! $finalSettlementVerified,
            422,
            'Final bank settlement must be verified.'
        );

        $remarks = trim($remarks ?? '');

        abort_if(mb_strlen($remarks) > 500, 422);

        return $this->transaction->run(
            $actor,
            function (
                Organization $organization,
                User $fresh
            ) use (
                $request,
                $organizationId,
                $submissionId,
                $operation,
                $actualMinor,
                $receivedOn,
                $bankReference,
                $issueCode,
                $remarks,
                $receiptVerified
            ) {
                abort_unless(
                    (int) $organization->id === $organizationId,
                    403
                );

                $submission = $this->submission(
                    $organizationId,
                    $submissionId
                );

                if ($submission) {
                    try {
                        app(AcademyRetryReservationGuard::class)
                            ->assertNoUnresolvedLocked(
                                'outgoing',
                                (int) $submission->organization_id,
                                (int) $submission->id
                            );
                    } catch (DomainException $exception) {
                        abort(409, $exception->getMessage());
                    }
                }

                $recipient = $this->authorization->recipient(
                    $request,
                    $organizationId,
                    (int) $submission->recipient_user_id,
                    (int) $submission->payer_user_id
                );

                abort_unless(
                    (int) $recipient->id === (int) $fresh->id,
                    403
                );

                abort_unless(
                    $submission->status === 'pending'
                    || (
                        $submission->status === 'disputed'
                        && in_array($operation, ['issue', 'reconcile'], true)
                    ),
                    422
                );

                abort_if(
                    $operation === 'reconcile'
                    && $submission->status !== 'disputed',
                    422
                );

                $previousReceiptStatus = $submission->status;

                if ($submission->status === 'disputed') {
                    abort_if(
                        AcademyOutgoingSubmission::query()
                            ->where('organization_id', $organizationId)
                            ->where('previous_submission_id', $submission->id)
                            ->exists(),
                        409,
                        'A replacement submission already exists.'
                    );

                    abort_if(
                        AcademyOutgoingPayment::query()
                            ->where('organization_id', $organizationId)
                            ->where('submission_id', $submission->id)
                            ->exists(),
                        409
                    );

                    abort_if(
                        $submission->actual_received_minor > 0
                        && (
                            $actualMinor === null
                            || $actualMinor < $submission->actual_received_minor
                        ),
                        422,
                        'Previously reported receipts require formal reconciliation.'
                    );
                }

                $obligation = $this->obligation(
                    $organizationId,
                    (int) $submission->obligation_id
                );

                abort_unless(
                    (int) $obligation->recipient_user_id ===
                        (int) $recipient->id
                    && $obligation->currency === $submission->currency
                    && in_array(
                        $obligation->status,
                        ['issued', 'partial'],
                        true
                    ),
                    422
                );

                if ($operation === 'issue') {
                    abort_unless(
                        in_array(
                            $issueCode,
                            [
                                'not_received',
                                'wrong_amount',
                                'wrong_account',
                                'wrong_proof',
                                'other',
                            ],
                            true
                        )
                        && $remarks !== '',
                        422
                    );

                    abort_if(
                        $actualMinor !== null
                        && (
                            $actualMinor < 0
                            || $actualMinor > 99999999
                        ),
                        422
                    );

                    $previousIssueStatus = $submission->status;

                    $submission->forceFill([
                        'status' => 'disputed',
                        'actual_received_minor' => $actualMinor,
                        'reviewed_by' => $recipient->id,
                        'reviewed_at_utc' => now('UTC'),
                        'issue_code' => $issueCode,
                        'review_reason' => $remarks,
                    ])->save();

                    $this->event(
                        $request,
                        $recipient,
                        $submission,
                        'issue_reported',
                        $previousIssueStatus,
                        $remarks
                    );

                    return null;
                }

                abort_unless(
                    $receiptVerified
                    && $actualMinor !== null
                    && $actualMinor > 0
                    && (
                        (
                            $operation === 'confirm'
                            && $actualMinor === $submission->amount_minor
                        )
                        || (
                            $operation === 'reconcile'
                            && $actualMinor <= $submission->amount_minor
                            && $submission->actual_received_minor !== null
                            && $submission->actual_received_minor > 0
                            && $actualMinor === $submission->actual_received_minor
                            && $submission->issue_code === 'wrong_amount'
                            && $remarks !== ''
                        )
                    )
                    && $receivedOn !== null
                    && $bankReference !== null,
                    422
                );

                $this->date($receivedOn, $organization);

                abort_if(
                    $receivedOn <
                        $submission->transferred_on->format('Y-m-d'),
                    422
                );

                $bankReference = $this->reference($bankReference);

                $bank = DB::table('receiving_bank_accounts')
                    ->where('organization_id', $organizationId)
                    ->where(
                        'recipient_user_id',
                        $recipient->id
                    )
                    ->where(
                        'id',
                        $submission->receiving_bank_account_id
                    )
                    ->first();

                abort_unless(
                    $bank && $submission->bank_account_snapshot,
                    422
                );

                try {
                    $this->storage->verify(
                        $organizationId,
                        $submission->proof_path,
                        $submission->proof_sha256
                    );
                } catch (DomainException) {
                    abort(422, 'Payment proof integrity check failed.');
                }

                $balance = $this->obligations->outstanding(
                    $request,
                    $organizationId,
                    (int) $obligation->id
                );

                abort_if(
                    $actualMinor > $balance['outstanding_minor'],
                    422
                );

                $duplicate = DB::table('academy_outgoing_payments as p')
                    ->join(
                        'academy_outgoing_submissions as s',
                        function ($join) {
                            $join->on('s.id', '=', 'p.submission_id')
                                ->on(
                                    's.organization_id',
                                    '=',
                                    'p.organization_id'
                                );
                        }
                    )
                    ->where('p.organization_id', $organizationId)
                    ->where('s.recipient_user_id', $recipient->id)
                    ->where('p.bank_reference', $bankReference)
                    ->exists();

                abort_if($duplicate, 422);

                $payment = new AcademyOutgoingPayment;

                $payment->forceFill([
                    'organization_id' => $organizationId,
                    'obligation_id' => $obligation->id,
                    'submission_id' => $submission->id,
                    'amount_minor' => $actualMinor,
                    'currency' => $submission->currency,
                    'received_on' => $receivedOn,
                    'bank_reference' => $bankReference,
                    'confirmed_by' => $recipient->id,
                ])->save();

                $submission->forceFill([
                    'status' => 'confirmed',
                    'actual_received_minor' => $actualMinor,
                    'reviewed_by' => $recipient->id,
                    'reviewed_at_utc' => now('UTC'),
                    'review_reason' => $remarks ?: null,
                ])->save();

                $obligation->forceFill([
                    'status' => $actualMinor === $balance['outstanding_minor']
                            ? 'paid'
                            : 'partial',
                ])->save();

                $this->event(
                    $request,
                    $recipient,
                    $submission,
                    'receipt_confirmed',
                    $previousReceiptStatus,
                    $remarks ?: null
                );

                return (int) $payment->id;
            }
        );
    }
}
