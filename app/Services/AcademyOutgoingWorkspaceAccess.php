<?php

namespace App\Services;

use App\Models\AcademyOutgoingObligation;
use App\Models\AcademyOutgoingSubmission;
use App\Models\ReceivingBankAccount;
use Illuminate\Http\Request;

class AcademyOutgoingWorkspaceAccess
{
    public function __construct(
        private AcademyOutgoingAuthorization $authorization,
        private AcademyOutgoingObligationService $obligations
    ) {}

    public function overview(Request $request): array
    {
        [$actor, $organizationId, $role] =
            $this->authorization->context($request);

        $actorId = (int) $actor->id;

        $settlementOnly =
            config('academy-modules.settlement_integration_enabled', false)
            && app(AcademySettlementAccessPolicy::class)->mode(
                $organizationId,
                'finance'
            ) === AcademySettlementAccessPolicy::SETTLEMENT_ONLY;

        $payable = collect();

        if ($role === 'owner' && ! $settlementOnly) {
            $payable = AcademyOutgoingObligation::query()
                ->where('organization_id', $organizationId)
                ->where('recipient_user_id', '!=', $actorId)
                ->whereIn('status', ['issued', 'partial'])
                ->whereNotExists(function ($query) {
                    $query->selectRaw('1')
                        ->from('academy_outgoing_submissions as pending')
                        ->whereColumn(
                            'pending.organization_id',
                            'academy_outgoing_obligations.organization_id'
                        )
                        ->whereColumn(
                            'pending.obligation_id',
                            'academy_outgoing_obligations.id'
                        )
                        ->where('pending.status', 'pending');
                })
                ->latest('id')
                ->paginate(
                    10,
                    [
                        'id',
                        'organization_id',
                        'recipient_user_id',
                        'obligation_number',
                        'description',
                        'currency',
                        'status',
                    ],
                    'bank_access_page'
                );

            $payable->setCollection(
                $payable->getCollection()
                    ->map(function ($item) use (
                        $request,
                        $organizationId

                    ) {
                        $latest = AcademyOutgoingSubmission::query()
                            ->where('organization_id', $organizationId)
                            ->where('obligation_id', $item->id)
                            ->latest('id')
                            ->first([
                                'id',
                                'status',
                                'payer_user_id',
                                'actual_received_minor',
                                'issue_code',
                            ]);

                        $blocked = $latest
                            && $latest->status === 'disputed';

                        $balance = $this->obligations->outstanding(
                            $request,
                            $organizationId,
                            (int) $item->id
                        );

                        $banks = collect();

                        if (
                            ! $blocked
                            && $balance['outstanding_minor'] > 0
                        ) {
                            $banks = ReceivingBankAccount::query()
                                ->where('organization_id', $organizationId)
                                ->where(
                                    'recipient_user_id',
                                    $item->recipient_user_id
                                )
                                ->where('is_active', true)
                                ->orderByDesc('is_default')
                                ->orderBy('id')
                                ->get([
                                    'id',
                                    'account_last_four',
                                ]);
                        }

                        return [
                            'id' => (int) $item->id,
                            'number' => $item->obligation_number,
                            'description' => $item->description,
                            'currency' => $item->currency,
                            'outstanding_minor' => $balance['outstanding_minor'],
                            'blocked' => $blocked,
                            'banks' => $banks,
                        ];
                    })
            );
        }

        $history = AcademyOutgoingSubmission::query()
            ->where('organization_id', $organizationId)
            ->where(function ($query) use ($actorId, $role) {
                $query->where('recipient_user_id', $actorId);

                if ($role === 'owner') {
                    $query->orWhere('payer_user_id', $actorId);
                }
            })
            ->whereColumn('payer_user_id', '!=', 'recipient_user_id')
            ->latest('id')
            ->paginate(
                15,
                [
                    'id',
                    'organization_id',
                    'obligation_id',
                    'previous_submission_id',
                    'payer_user_id',
                    'recipient_user_id',
                    'amount_minor',
                    'currency',
                    'transferred_on',
                    'status',
                    'actual_received_minor',
                    'issue_code',
                    'review_reason',
                ],
                'proof_history_page'
            );

        return [
            'organization_id' => $organizationId,
            'is_owner' => $role === 'owner',
            'payable' => $payable,
            'history' => $history,
        ];
    }
}
