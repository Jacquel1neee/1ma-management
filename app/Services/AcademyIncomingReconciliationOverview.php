<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AcademyIncomingReconciliationOverview
{
    public function __construct(
        private AcademyFinanceAuthorization $authorization
    ) {}

    public function forRecipient(Request $request): array
    {
        [$actor, $organizationId] =
            app(AcademyIncomingSettlementAuthorization::class)->receiptContext($request);

        $items = DB::table(
            'academy_payment_submissions as s'
        )->join(
            'academy_invoices as i',
            function ($join) {
                $join->on('i.id', '=', 's.invoice_id')
                    ->on(
                        'i.organization_id',
                        '=',
                        's.organization_id'
                    );
            }
        )->where(
            's.organization_id',
            $organizationId
        )->where(
            's.recipient_user_id',
            $actor->id
        )->where(
            's.submitted_by',
            '!=',
            $actor->id
        )->where(
            's.status',
            'disputed'
        )->whereIn(
            'i.status',
            ['issued', 'partial']
        )->whereColumn(
            's.currency',
            'i.currency'
        )->whereNotExists(
            function ($query) {
                $query->selectRaw('1')
                    ->from(
                        'academy_payment_submissions as replacement'
                    )->whereColumn(
                        'replacement.organization_id',
                        's.organization_id'
                    )->whereColumn(
                        'replacement.previous_submission_id',
                        's.id'
                    );
            }
        )->whereNotExists(
            function ($query) {
                $query->selectRaw('1')
                    ->from('academy_payments as p')
                    ->whereColumn(
                        'p.organization_id',
                        's.organization_id'
                    )->whereColumn(
                        'p.submission_id',
                        's.id'
                    );
            }
        )->select([
            's.id',
            's.organization_id',
            's.invoice_id',
            's.amount_minor',
            's.actual_received_minor',
            's.currency',
            's.transferred_on',
            's.issue_code',
            's.review_reason',
            'i.invoice_number',
        ])->orderByDesc('s.id')
            ->paginate(
                10,
                ['*'],
                'reconciliation_page'
            )->withQueryString();

        return [
            'organization_id' => (int) $organizationId,
            'items' => $items,
        ];
    }
}
