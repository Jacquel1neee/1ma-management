<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AcademyOutgoingReconciliationOverview
{
    public function forRecipient(Request $request): array
    {
        [$actor, $organizationId] = app(
            AcademyOutgoingAuthorization::class
        )->context($request);

        $items = DB::table('academy_outgoing_submissions as s')
            ->join(
                'academy_outgoing_obligations as o',
                function ($join) {
                    $join->on('o.id', '=', 's.obligation_id')
                        ->on(
                            'o.organization_id',
                            '=',
                            's.organization_id'
                        )
                        ->on(
                            'o.recipient_user_id',
                            '=',
                            's.recipient_user_id'
                        );
                }
            )
            ->where('s.organization_id', $organizationId)
            ->where('s.recipient_user_id', $actor->id)
            ->where('s.payer_user_id', '!=', $actor->id)
            ->where('s.status', 'disputed')
            ->whereIn('o.status', ['issued', 'partial'])
            ->whereColumn('s.currency', 'o.currency')
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('academy_outgoing_submissions as child')
                    ->whereColumn(
                        'child.organization_id',
                        's.organization_id'
                    )
                    ->whereColumn(
                        'child.previous_submission_id',
                        's.id'
                    );
            })
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('academy_outgoing_payments as p')
                    ->whereColumn(
                        'p.organization_id',
                        's.organization_id'
                    )
                    ->whereColumn('p.submission_id', 's.id');
            })
            ->select([
                's.id',
                's.organization_id',
                's.obligation_id',
                's.amount_minor',
                's.actual_received_minor',
                's.currency',
                's.transferred_on',
                's.issue_code',
                's.review_reason',
                'o.obligation_number',
                'o.description',
            ])
            ->orderByDesc('s.id')
            ->paginate(10, ['*'], 'reconciliation_page')
            ->withQueryString();

        return [
            'organization_id' => $organizationId,
            'items' => $items,
        ];
    }
}
