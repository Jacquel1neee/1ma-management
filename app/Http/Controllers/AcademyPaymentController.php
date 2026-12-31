<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Services\AcademyBillingPeriod;
use App\Services\AcademyIncomingSettlementAuthorization;
use App\Services\AcademyPaymentReceiptService;
use App\Services\AcademySettlementAccessPolicy;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class AcademyPaymentController extends Controller
{
    public function __construct(
        private AcademyIncomingSettlementAuthorization $authorization,
        private AcademyPaymentReceiptService $receipts,
    ) {}

    private function context(Request $request): array
    {
        $context = $this->authorization->receiptContext($request);

        abort_unless(
            Schema::hasTable('academy_payment_receipt_events')
            && Schema::hasTable('academy_payment_authorizations')
            && Schema::hasColumn(
                'academy_payment_submissions',
                'recipient_user_id'
            ),
            503
        );

        return $context;
    }

    public function index(Request $request)
    {
        [$actor, $organizationId] = $this->context($request);

        $filters = $request->validate([
            'status' => [
                'nullable',
                Rule::in([
                    'pending',
                    'confirmed',
                    'disputed',
                ]),
            ],
        ]);

        $organization = Organization::query()
            ->findOrFail($organizationId);

        $query = DB::table('academy_payment_submissions as s')
            ->join('academy_invoices as i', function ($join) {
                $join->on('i.id', '=', 's.invoice_id')
                    ->on(
                        'i.organization_id',
                        '=',
                        's.organization_id'
                    );
            })
            ->join('students as st', function ($join) {
                $join->on('st.id', '=', 'i.student_id')
                    ->on(
                        'st.organization_id',
                        '=',
                        'i.organization_id'
                    );
            })
            ->where('s.organization_id', $organizationId)
            ->where('s.recipient_user_id', $actor->id)
            ->where('s.submitted_by', '!=', $actor->id);

        $counts = (clone $query)
            ->selectRaw('s.status, COUNT(*) as total')
            ->groupBy('s.status')
            ->pluck('total', 'status');

        $status = $filters['status'] ?? 'pending';

        $submissions = $query
            ->where('s.status', $status)
            ->select([
                's.id',
                's.invoice_id',
                's.amount_minor',
                's.currency',
                's.status',
                's.transferred_on',
                's.transfer_reference',
                's.previous_submission_id',
                's.actual_received_minor',
                's.issue_code',
                's.review_reason',
                's.reviewed_at_utc',
                'i.invoice_number',
                'i.total_minor as invoice_total_minor',
                'i.status as invoice_status',
                'st.name as student_name',
                'st.student_code',
            ])
            ->orderByDesc('s.id')
            ->paginate(20)
            ->withQueryString();

        return response()
            ->view('academy.payments', [
                'organization' => $organization,
                'submissions' => $submissions,
                'counts' => $counts,
                'status' => $status,
                'settlementOnly' => config(
                    'academy-modules.settlement_integration_enabled',
                    false
                ) && app(
                    AcademySettlementAccessPolicy::class
                )->mode(
                    $organizationId,
                    'finance'
                ) === AcademySettlementAccessPolicy::SETTLEMENT_ONLY,
                'today' => now(
                    $organization->timezone
                )->toDateString(),
            ])
            ->header(
                'Cache-Control',
                'private, no-store, max-age=0'
            );
    }

    public function review(Request $request)
    {
        [, $organizationId] = $this->context($request);

        if ($request->input('operation') === 'reconcile') {
            $reconciliation = $request->validate([
                'organization_id' => ['required', 'integer', 'min:1'],
                'submission_id' => ['required', 'integer', 'min:1'],
                'actual_amount' => [
                    'required',
                    'regex:/\A[0-9]{1,6}(?:\.[0-9]{1,2})?\z/',
                ],
                'received_on' => ['required', 'date_format:Y-m-d'],
                'bank_reference' => ['required', 'string', 'max:120'],
                'remarks' => ['required', 'string', 'max:500'],
                'receipt_verified' => ['required', 'accepted'],
                'final_settlement_verified' => ['required', 'accepted'],
            ]);

            abort_unless(
                (int) $reconciliation['organization_id'] === $organizationId,
                403
            );

            try {
                app(
                    AcademyPaymentReceiptService::class
                )->confirm(
                    $request,
                    (int) $reconciliation['organization_id'],
                    (int) $reconciliation['submission_id'],
                    app(AcademyBillingPeriod::class)->minor(
                        (string) $reconciliation['actual_amount']
                    ),
                    $reconciliation['received_on'],
                    $reconciliation['bank_reference'],
                    $reconciliation['remarks'],
                    true,
                    $request->boolean('final_settlement_verified')
                );
            } catch (DomainException|InvalidArgumentException $e) {
                throw ValidationException::withMessages([
                    'reconciliation' => $e->getMessage(),
                ]);
            }

            return back()->with(
                'status',
                'Actual receipt reconciled and confirmed.'
            );
        }

        $data = $request->validate([
            'organization_id' => ['required', 'integer', 'min:1'],
            'submission_id' => ['required', 'integer', 'min:1'],
            'operation' => [
                'required',
                Rule::in(['confirm', 'issue']),
            ],
            'actual_amount' => [
                'nullable',
                'required_if:operation,confirm',
                'regex:/\A[0-9]{1,6}(?:\.[0-9]{1,2})?\z/',
            ],
            'receipt_verified' => [
                'exclude_unless:operation,confirm',
                'required',
                'accepted',
            ],
            'received_on' => [
                'nullable',
                'required_if:operation,confirm',
                'date_format:Y-m-d',
            ],
            'bank_reference' => [
                'nullable',
                'required_if:operation,confirm',
                'string',
                'max:120',
            ],
            'issue_code' => [
                'nullable',
                'required_if:operation,issue',
                Rule::in([
                    'not_received',
                    'wrong_amount',
                    'wrong_account',
                    'wrong_proof',
                    'other',
                ]),
            ],
            'remarks' => [
                'nullable',
                'required_if:operation,issue',
                'string',
                'max:500',
            ],
        ]);

        abort_unless(
            (int) $data['organization_id'] === $organizationId,
            403
        );

        $submissionId = (int) $data['submission_id'];

        $actualAmount = null;

        if (isset($data['actual_amount'])) {
            $actualAmount = app(
                AcademyBillingPeriod::class
            )->minor((string) $data['actual_amount']);
        }

        try {
            if ($data['operation'] === 'confirm') {
                $this->receipts->confirm(
                    $request,
                    $organizationId,
                    $submissionId,
                    (int) $actualAmount,
                    $data['received_on'],
                    $data['bank_reference'],
                    $data['remarks'] ?? null,
                    receiptVerified: $request->boolean('receipt_verified')
                );
            } else {
                $this->receipts->reportIssue(
                    $request,
                    $organizationId,
                    $submissionId,
                    $data['issue_code'],
                    $data['remarks'],
                    $actualAmount
                );
            }
        } catch (DomainException|InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'payment' => $e->getMessage(),
            ]);
        }

        return redirect()
            ->route('academy.payments.index')
            ->with(
                'payment_saved',
                $data['operation'] === 'confirm'
                    ? 'Payment receipt confirmed.'
                    : 'Payment issue recorded.'
            );
    }
}
