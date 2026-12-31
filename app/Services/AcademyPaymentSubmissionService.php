<?php

namespace App\Services;

use App\Models\AcademyPaymentReceiptEvent;
use App\Models\AcademyPaymentSubmission;
use App\Models\Organization;
use App\Models\ReceivingBankAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

class AcademyPaymentSubmissionService
{
    public function __construct(
        private AcademyPaymentPayerAuthorization $authorization,
        private AcademyPaymentProofStorage $storage,
    ) {}

    public function submit(
        Request $request,
        int $organizationId,
        int $authorizationId,
        int $amount,
        string $transferredOn,
        string $reference,
        UploadedFile $proof,
        ?int $previousSubmissionId = null,
        ?int $reservationId = null
    ): int {

        abort_if(
            $reservationId !== null
            && (
                $reservationId < 1
                || $previousSubmissionId === null
                || $previousSubmissionId < 1
                || ! config('organization.authorization_enabled', false)
                || ! config('academy-modules.settlement_integration_enabled', false)
            ),
            403
        );

        $payer = $request->user();

        abort_unless(
            $request === app('request')
            && $request->hasSession()
            && $payer instanceof User
            && ! $request->session()->has('1ma.platform_context')
            && config('organization.authorization_enabled'),
            403
        );

        $reference = trim($reference);

        if (
            $amount <= 0
            || $amount > 99999999
            || $reference === ''
            || mb_strlen($reference) > 120
        ) {
            throw new DomainException(
                'Invalid payment submission details.'
            );
        }

        if (
            ! preg_match(
                '/\A\d{4}-\d{2}-\d{2}\z/',
                $transferredOn
            )
        ) {
            throw new DomainException(
                'Invalid transfer date.'
            );
        }

        [$year, $month, $day] = array_map(
            'intval',
            explode('-', $transferredOn)
        );

        if (! checkdate($month, $day, $year)) {
            throw new DomainException(
                'Invalid transfer date.'
            );
        }

        // This service owns the transaction and file lifecycle.
        if (DB::transactionLevel() !== 0) {
            throw new LogicException(
                'Payment submission requires an independent transaction.'
            );
        }

        $this->authorization->resolve(
            $organizationId,
            $authorizationId,
            $payer
        );

        $stored = null;

        try {
            return DB::transaction(
                function () use (
                    $payer,
                    $organizationId,
                    $authorizationId,
                    $amount,
                    $transferredOn,
                    $reference,
                    $proof,
                    $previousSubmissionId,
                    $reservationId,
                    &$stored
                ): int {
                    $organization = Organization::query()
                        ->whereKey($organizationId)
                        ->where('is_active', true)
                        ->lockForUpdate()
                        ->first();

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
                    }

                    abort_unless($organization, 403);

                    $grant = $this->authorization->resolve(
                        $organizationId,
                        $authorizationId,
                        $payer
                    );

                    if (
                        config('academy-modules.enforcement_enabled', false)
                        && config('academy-modules.settlement_integration_enabled', false)
                        && app(AcademySettlementAccessPolicy::class)->mode(
                            $organizationId,
                            'finance'
                        ) === AcademySettlementAccessPolicy::SETTLEMENT_ONLY
                    ) {
                        app(AcademySettlementServiceBoundary::class)
                            ->assertLocked(
                                $organizationId,
                                AcademySettlementAccessPolicy::SUBMIT_INCOMING,
                                (int) $grant->invoice_id
                            );
                    }

                    $today = CarbonImmutable::now(
                        $organization->timezone
                    )->toDateString();

                    if ($transferredOn > $today) {
                        throw new DomainException(
                            'Transfer date cannot be in the future.'
                        );
                    }

                    $recipient = User::query()
                        ->whereKey($grant->recipient_user_id)
                        ->where('is_active', true)
                        ->first();

                    abort_unless(
                        $recipient
                        && ! $recipient->isDeveloper()
                        && ! $recipient->must_change_password,
                        403
                    );

                    $recipientMembership = DB::table(
                        'organization_memberships as m'
                    )->join(
                        'organization_user_roles as ur',
                        'ur.membership_id',
                        '=',
                        'm.id'
                    )->join(
                        'roles as r',
                        'r.id',
                        '=',
                        'ur.role_id'
                    )->where(
                        'm.organization_id',
                        $organizationId
                    )->where(
                        'm.user_id',
                        $recipient->id
                    )->where(
                        'm.is_active',
                        true
                    )->where(
                        'r.name',
                        'owner'
                    )->where(
                        'r.guard_name',
                        'web'
                    )->exists();

                    abort_unless($recipientMembership, 403);

                    $invoice = DB::table('academy_invoices')
                        ->where('organization_id', $organizationId)
                        ->where('id', $grant->invoice_id)
                        ->lockForUpdate()
                        ->first();

                    abort_unless($invoice, 404);

                    if (
                        ! in_array(
                            $invoice->status,
                            ['issued', 'partial'],
                            true
                        )
                        || $amount > (int) $invoice->total_minor
                    ) {
                        throw new DomainException(
                            'Invoice cannot accept this submission.'
                        );
                    }

                    $confirmedAmount = (int) DB::table(
                        'academy_payment_allocations as a'
                    )->join(
                        'academy_payments as p',
                        function ($join) {
                            $join->on('p.id', '=', 'a.payment_id')
                                ->on('p.organization_id', '=', 'a.organization_id');
                        }
                    )->join(
                        'academy_payment_submissions as s',
                        function ($join) {
                            $join->on('s.id', '=', 'p.submission_id')
                                ->on('s.organization_id', '=', 'p.organization_id')
                                ->on('s.invoice_id', '=', 'a.invoice_id');
                        }
                    )->where('a.organization_id', $organizationId)
                        ->where('a.invoice_id', $invoice->id)
                        ->where('s.status', 'confirmed')
                        ->where('p.currency', $invoice->currency)
                        ->sum('a.amount_minor');

                    $remainingBalance = (int) $invoice->total_minor
                        - $confirmedAmount;

                    if ($amount > $remainingBalance) {
                        throw new DomainException(
                            'Submitted amount exceeds the outstanding invoice balance.'
                        );
                    }

                    $bank = ReceivingBankAccount::query()
                        ->where('organization_id', $organizationId)
                        ->whereKey(
                            $grant->receiving_bank_account_id
                        )
                        ->whereNull('recipient_user_id')
                        ->when(
                            $reservationId === null,
                            fn ($query) => $query->where('is_active', true)
                        )
                        ->lockForUpdate()
                        ->first();

                    abort_unless($bank, 403);

                    $submissions = DB::table(
                        'academy_payment_submissions'
                    )->where(
                        'organization_id',
                        $organizationId
                    )->where(
                        'invoice_id',
                        $invoice->id
                    );

                    if (
                        (clone $submissions)
                            ->where('status', 'pending')
                            ->exists()
                    ) {
                        throw new DomainException(
                            'This invoice already has a pending payment.'
                        );
                    }

                    // Resolve every unresolved dispute for this invoice.
                    // Do not permit a different payer or a fresh submission
                    // to bypass an existing disputed transfer.

                    $unresolved = (clone $submissions)
                        ->where('status', 'disputed')
                        ->whereNotExists(function ($query) {
                            $query->selectRaw('1')
                                ->from(
                                    'academy_payment_submissions as replacement'
                                )->whereColumn(
                                    'replacement.organization_id',
                                    'academy_payment_submissions.organization_id'
                                )->whereColumn(
                                    'replacement.invoice_id',
                                    'academy_payment_submissions.invoice_id'
                                )->whereColumn(
                                    'replacement.previous_submission_id',
                                    'academy_payment_submissions.id'
                                );
                        })->lockForUpdate()->get();

                    if ($unresolved->isNotEmpty()) {
                        if (
                            $unresolved->count() !== 1
                            || $previousSubmissionId === null
                            || (int) $unresolved->first()->id !== $previousSubmissionId
                        ) {
                            throw new DomainException(
                                'Resolve the existing disputed payment first.'
                            );
                        }

                        $dispute = $unresolved->first();

                        if (
                            $dispute->actual_received_minor === null
                            || (int) $dispute->actual_received_minor !== 0
                        ) {
                            throw new DomainException(
                                'Reconcile the actual receipt before resubmission.'
                            );
                        }

                        if (! in_array(
                            $dispute->issue_code,
                            ['not_received', 'wrong_proof'],
                            true
                        )) {
                            throw new DomainException(
                                'This payment issue requires further reconciliation.'
                            );
                        }

                        abort_unless(
                            (int) $dispute->submitted_by === (int) $payer->id,
                            403
                        );
                    }

                    $previous = null;

                    if ($previousSubmissionId !== null) {
                        $previous = (clone $submissions)
                            ->where('id', $previousSubmissionId)
                            ->where('submitted_by', $payer->id)
                            ->where('status', 'disputed')
                            ->lockForUpdate()
                            ->first();

                        abort_unless($previous, 403);

                        if ($previous->issue_code === 'wrong_proof') {
                            if (
                                (int) $previous->amount_minor !== $amount
                                || (string) $previous->transferred_on !== $transferredOn
                                || (int) $previous->receiving_bank_account_id !== (int) $bank->id
                                || (int) $previous->recipient_user_id !== (int) $grant->recipient_user_id
                            ) {
                                throw new DomainException(
                                    'A proof correction must preserve the original transfer details.'
                                );
                            }
                        }

                        if (
                            (clone $submissions)
                                ->where(
                                    'previous_submission_id',
                                    $previousSubmissionId
                                )->exists()
                        ) {
                            throw new DomainException(
                                'This payment has already been resubmitted.'
                            );
                        }
                    } elseif (
                        (clone $submissions)
                            ->where('submitted_by', $payer->id)
                            ->where('transfer_reference', $reference)
                            ->exists()
                    ) {
                        throw new DomainException(
                            'This transfer reference was already submitted.'
                        );
                    }

                    $reservedSnapshot = null;

                    if ($reservationId !== null) {
                        try {
                            [$reservedTransfer, , $reservedSnapshot] = app(
                                AcademyRetryTransferReservationLifecycle::class
                            )->requireReservedProofLocked(
                                'incoming',
                                $organizationId,
                                $reservationId,
                                $previousSubmissionId,
                                (int) $payer->id,
                                (int) $grant->recipient_user_id,
                                (int) $bank->id,
                                $invoice->currency,
                                $amount
                            );

                            // The transfer date is a calendar date,
                            // interpreted in the academy's timezone.
                            // The proof upload itself may occur later.
                            $reservedFrom = CarbonImmutable::parse(
                                $reservedTransfer->reserved_at_utc,
                                'UTC'
                            )->setTimezone(
                                $organization->timezone
                            )->toDateString();

                            $reservedUntil = CarbonImmutable::parse(
                                $reservedTransfer->transfer_deadline_at_utc,
                                'UTC'
                            )->setTimezone(
                                $organization->timezone
                            )->toDateString();

                            if (
                                $transferredOn < $reservedFrom
                                || $transferredOn > $reservedUntil
                            ) {
                                throw new DomainException(
                                    'Transfer date is outside the reserved transfer window.'
                                );
                            }
                        } catch (DomainException $exception) {
                            abort(422, $exception->getMessage());
                        }
                    }

                    $retryGrant = null;

                    if ($reservationId === null && $previous && $previous->issue_code === 'not_received') {
                        // Optional legacy retry authorization.
                        // A rejected proof may be resubmitted without
                        // requesting a separate authorization.
                        app(AcademyRetryReservationGuard::class)
                            ->assertNoUnresolvedLocked(
                                'incoming',
                                $organizationId,
                                (int) $previous->id
                            );

                        $legacyRetryExists = DB::table(
                            'academy_incoming_retry_authorizations'
                        )
                            ->where('organization_id', $organizationId)
                            ->where('submission_id', (int) $previous->id)
                            ->exists();

                        if ($legacyRetryExists) {
                            $retryGrant = app(
                                AcademyPaymentRetryLifecycle::class
                            )->requireActiveLocked(
                                'incoming',
                                $organizationId,
                                (int) $previous->id,
                                (int) $payer->id,
                                (int) $grant->recipient_user_id,
                                $invoice->currency,
                                $amount

                            );
                        }

                    }

                    $stored = $this->storage->store(
                        $organizationId,
                        $proof
                    );

                    $submission = new AcademyPaymentSubmission;

                    $submission->forceFill([
                        'organization_id' => $organizationId,
                        'invoice_id' => $invoice->id,
                        'payment_authorization_id' => $grant->id,
                        'previous_submission_id' => $previousSubmissionId,
                        'amount_minor' => $amount,
                        'currency' => $invoice->currency,
                        'transferred_on' => $transferredOn,
                        'transfer_reference' => $reference,
                        'proof_path' => $stored['proof_path'],
                        'proof_sha256' => $stored['proof_sha256'],
                        'status' => 'pending',
                        'submitted_by' => $payer->id,
                        'recipient_user_id' => $grant->recipient_user_id,
                        'receiving_bank_account_id' => $bank->id,
                        'bank_account_snapshot' => [
                            'bank_name' => $reservedSnapshot['bank_name'] ?? $bank->bank_name,
                            'account_holder' => $reservedSnapshot['account_holder'] ?? $bank->account_holder,
                            'account_number' => $reservedSnapshot['account_number'] ?? $bank->account_number,
                        ],
                    ])->saveOrFail();

                    if ($reservationId !== null) {
                        try {
                            app(
                                AcademyRetryTransferReservationLifecycle::class
                            )->completeReservedProofLocked(
                                'incoming',
                                $organizationId,
                                $reservationId,
                                $previousSubmissionId,
                                (int) $submission->id,
                                (int) $payer->id
                            );
                        } catch (DomainException $exception) {
                            abort(422, $exception->getMessage());
                        }
                    } elseif ($retryGrant !== null) {
                        app(AcademyPaymentRetryLifecycle::class)
                            ->consumeLocked(
                                'incoming',
                                $organizationId,
                                (int) $previous->id,
                                (int) $retryGrant->id,
                                (int) $submission->id
                            );
                    }

                    $event = new AcademyPaymentReceiptEvent;

                    $event->forceFill([
                        'organization_id' => $organizationId,
                        'submission_id' => $submission->id,
                        'actor_id' => $payer->id,
                        'event_type' => $previous
                            ? 'proof_resubmitted'
                            : 'proof_submitted',
                        'previous_status' => null,
                        'new_status' => 'pending',
                        'occurred_at_utc' => CarbonImmutable::now('UTC'),
                    ])->saveOrFail();

                    app(AcademyPaymentNotificationService::class)
                        ->record(
                            'incoming',
                            $organizationId,
                            (int) $submission->id,
                            (int) $event->id,
                            $event->event_type
                        );

                    return (int) $submission->id;
                },
                1
            );
        } catch (Throwable $exception) {
            if ($stored !== null) {
                try {

                    if (
                        DB::transactionLevel() !== 0
                        || DB::table('academy_payment_submissions')
                            ->where('organization_id', $organizationId)
                            ->where('proof_path', $stored['proof_path'])
                            ->exists()
                    ) {
                        throw $exception;
                    }

                    $this->storage->discardUncommitted(
                        $organizationId,
                        $stored['proof_path']
                    );
                } catch (Throwable $cleanupException) {
                    report($cleanupException);
                }
            }

            throw $exception;
        }
    }
}
