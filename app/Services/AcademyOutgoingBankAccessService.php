<?php

namespace App\Services;

use App\Models\AcademyOutgoingObligation;
use App\Models\AcademyOutgoingSubmission;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AcademyOutgoingBankAccessService
{
    public function __construct(
        private AcademyOutgoingAuthorization $authorization,
        private AcademyOutgoingObligationService $obligations,
        private AuditLogService $audit
    ) {}

    public function reveal(
        Request $request,
        int $organizationId,
        int $obligationId,
        int $bankId,
        string $password
    ): array {
        $this->authorization->owner(
            $request,
            $organizationId
        );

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
                $password
            ) {
                abort_unless(
                    Hash::check($password, $actor->password),
                    403,
                    'Password verification failed.'
                );

                $obligation = AcademyOutgoingObligation::query()
                    ->where('organization_id', $organizationId)
                    ->whereKey($obligationId)
                    ->lockForUpdate()
                    ->firstOrFail();

                $recipientId = (int) $obligation->recipient_user_id;

                abort_if(
                    $recipientId === (int) $actor->id,
                    403
                );

                abort_unless(
                    in_array(
                        $obligation->status,
                        ['issued', 'partial'],
                        true
                    ),
                    409,
                    'This obligation is not payable.'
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

                $balance = $this->obligations->outstanding(
                    $request,
                    $organizationId,
                    $obligationId
                );

                abort_unless(
                    $balance['outstanding_minor'] > 0,
                    409
                );

                $latest = AcademyOutgoingSubmission::query()
                    ->where('organization_id', $organizationId)
                    ->where('obligation_id', $obligationId)
                    ->latest('id')
                    ->lockForUpdate()
                    ->first();

                $hasPending = AcademyOutgoingSubmission::query()
                    ->where('organization_id', $organizationId)
                    ->where('obligation_id', $obligationId)
                    ->where('status', 'pending')
                    ->exists();

                abort_if(
                    $hasPending,
                    409,
                    'Wait for receipt confirmation.'
                );

                if ($latest && $latest->status === 'disputed') {
                    abort(
                        409,
                        'Resolve the previous transfer before requesting bank details.'
                    );
                }

                $details = [
                    'organization_name' => $organization->name,
                    'obligation_number' => $obligation->obligation_number,
                    'currency' => $obligation->currency,
                    'outstanding_minor' => $balance['outstanding_minor'],
                    'bank_name' => (string) $bank->bank_name,
                    'account_holder' => (string) $bank->account_holder,
                    'account_number' => (string) $bank->account_number,
                ];

                abort_if(
                    $details['bank_name'] === ''
                    || $details['account_holder'] === ''
                    || $details['account_number'] === '',
                    409
                );

                $this->audit->record(
                    module: 'outgoing_payments',
                    action: 'bank_details_viewed',
                    actor: $actor,
                    subject: $obligation,
                    newValues: [
                        'obligation_id' => $obligationId,
                        'recipient_user_id' => $recipientId,
                        'payer_user_id' => (int) $actor->id,
                        'receiving_bank_account_id' => $bankId,
                    ],
                    request: $request,
                    organizationId: $organizationId
                );

                return $details;
            }
        );
    }
}
