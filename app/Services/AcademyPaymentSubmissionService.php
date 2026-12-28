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
        ?int $previousSubmissionId = null
    ): int {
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
                    &$stored
                ): int {
                    $organization = Organization::query()
                        ->whereKey($organizationId)
                        ->where('is_active', true)
                        ->lockForUpdate()
                        ->first();

                    abort_unless($organization, 403);

                    $grant = $this->authorization->resolve(
                        $organizationId,
                        $authorizationId,
                        $payer
                    );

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
                        ->where('is_active', true)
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

                    $previous = null;

                    if ($previousSubmissionId !== null) {
                        $previous = (clone $submissions)
                            ->where('id', $previousSubmissionId)
                            ->where('submitted_by', $payer->id)
                            ->where('status', 'disputed')
                            ->lockForUpdate()
                            ->first();

                        abort_unless($previous, 403);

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
                            'bank_name' => $bank->bank_name,
                            'account_holder' => $bank->account_holder,
                            'account_number' => $bank->account_number,
                        ],
                    ])->saveOrFail();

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

                    return (int) $submission->id;
                },
                1
            );
        } catch (Throwable $exception) {
            if ($stored !== null) {
                try {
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
