<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\User;
use App\Services\AcademyBillingPeriod;
use App\Services\AcademyOutgoingAuthorization;
use App\Services\AcademyOutgoingObligationService;
use App\Services\AcademyOutgoingPaymentService;
use App\Services\AcademySettlementAccessPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AcademyOutgoingPaymentController extends Controller
{
    public function index(
        Request $request,
        AcademyOutgoingAuthorization $authorization,
        AcademyOutgoingObligationService $obligations
    ) {
        [$actor, $organizationId, $role] =
            $authorization->context($request);

        $settlementOnly =
            config('academy-modules.settlement_integration_enabled', false)
            && app(AcademySettlementAccessPolicy::class)->mode(
                $organizationId,
                'finance'
            ) === AcademySettlementAccessPolicy::SETTLEMENT_ONLY;

        $academy = Organization::query()
            ->whereKey($organizationId)
            ->firstOrFail();

        $query = DB::table(
            'academy_outgoing_obligations as obligations'
        )->join(
            'users as recipients',
            'recipients.id',
            '=',
            'obligations.recipient_user_id'
        )->where(
            'obligations.organization_id',
            $organizationId
        );

        if ($role !== 'owner') {
            $query->where(
                'obligations.recipient_user_id',
                $actor->id
            );
        }

        if ($settlementOnly) {
            $query->whereExists(function ($history) use (
                $actor,
                $role
            ) {
                $history->selectRaw('1')
                    ->from('academy_outgoing_submissions as history')
                    ->whereColumn(
                        'history.organization_id',
                        'obligations.organization_id'
                    )
                    ->whereColumn(
                        'history.obligation_id',
                        'obligations.id'
                    )
                    ->whereColumn(
                        'history.recipient_user_id',
                        'obligations.recipient_user_id'
                    )
                    ->whereColumn(
                        'history.payer_user_id',
                        '!=',
                        'history.recipient_user_id'
                    )
                    ->whereIn(
                        'history.status',
                        ['pending', 'confirmed', 'disputed']
                    )
                    ->where(function ($participant) use ($actor, $role) {
                        $participant->where(
                            'history.recipient_user_id',
                            $actor->id
                        );

                        if ($role === 'owner') {
                            $participant->orWhere(
                                'history.payer_user_id',
                                $actor->id
                            );
                        }
                    });
            });
        }

        $items = $query->orderByDesc('obligations.id')
            ->paginate(15, [
                'obligations.id',
                'obligations.obligation_number',
                'obligations.category',
                'obligations.description',
                'obligations.recipient_user_id',
                'obligations.currency',
                'obligations.status',
                'recipients.name as recipient_name',
            ]);

        $items->through(function ($item) use (
            $request,
            $organizationId,
            $actor,
            $role,
            $obligations,
            $settlementOnly
        ) {
            $item->balance = $obligations->outstanding(
                $request,
                $organizationId,
                (int) $item->id
            );

            $item->latest = DB::table(
                'academy_outgoing_submissions'
            )->where(
                'organization_id',
                $organizationId
            )->where(
                'obligation_id',
                $item->id
            )->when(
                $settlementOnly,
                function ($history) use ($actor, $role, $item) {
                    $history->where(
                        'recipient_user_id',
                        $item->recipient_user_id
                    )->whereColumn(
                        'payer_user_id',
                        '!=',
                        'recipient_user_id'
                    )->whereIn(
                        'status',
                        ['pending', 'confirmed', 'disputed']
                    )->where(function ($participant) use ($actor, $role) {
                        $participant->where(
                            'recipient_user_id',
                            $actor->id
                        );

                        if ($role === 'owner') {
                            $participant->orWhere(
                                'payer_user_id',
                                $actor->id
                            );
                        }
                    });
                }
            )->orderByDesc('id')->first([
                'id',
                'payer_user_id',
                'recipient_user_id',
                'amount_minor',
                'transferred_on',
                'status',
                'actual_received_minor',
                'issue_code',
                'review_reason',
            ]);

            $item->banks = collect();

            $item->can_pay = ! $settlementOnly
                && $role === 'owner'
                && (int) $item->recipient_user_id !== (int) $actor->id
                && in_array($item->status, ['issued', 'partial'], true)
                && $item->balance['outstanding_minor'] > 0
                && $item->latest?->status !== 'pending';

            $item->previous_submission_id = null;

            if ($item->latest?->status === 'disputed') {
                $item->can_pay = $item->can_pay
                    && (int) $item->latest->payer_user_id === (int) $actor->id
                    && in_array($item->latest->issue_code, ['not_received', 'wrong_proof'], true)
                    && $item->latest->actual_received_minor !== null
                    && (int) $item->latest->actual_received_minor === 0;

                if ($item->can_pay) {
                    $item->previous_submission_id =
                        $item->latest->id;
                }
            }

            if ($item->can_pay) {
                $item->banks = DB::table(
                    'receiving_bank_accounts'
                )->where(
                    'organization_id',
                    $organizationId
                )->where(
                    'recipient_user_id',
                    $item->recipient_user_id
                )->where(
                    'is_active',
                    true
                )->get([
                    'id',
                    'account_last_four',
                ]);
            }

            $item->can_review =
                (int) $item->recipient_user_id === (int) $actor->id
                && $item->latest?->status === 'pending'
                && (int) $item->latest->payer_user_id !== (int) $actor->id;

            return $item;
        });

        $recipients = collect();

        if ($role === 'owner' && ! $settlementOnly) {
            $recipients = DB::table(
                'organization_memberships as memberships'
            )->join(
                'users',
                'users.id',
                '=',
                'memberships.user_id'
            )->join(
                'organization_user_roles as assignments',
                'assignments.membership_id',
                '=',
                'memberships.id'
            )->join(
                'roles',
                'roles.id',
                '=',
                'assignments.role_id'
            )->where(
                'memberships.organization_id',
                $organizationId
            )->where(
                'memberships.is_active',
                true
            )->where(
                'users.is_active',
                true
            )->where(
                'users.must_change_password',
                false
            )->where(
                'users.id',
                '!=',
                $actor->id
            )->where(
                'roles.guard_name',
                'web'
            )->whereIn(
                'roles.name',
                ['owner', 'admin', 'coach']
            )->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('model_has_roles as global_roles')
                    ->join(
                        'roles as global_role',
                        'global_role.id',
                        '=',
                        'global_roles.role_id'
                    )->whereColumn(
                        'global_roles.model_id',
                        'users.id'
                    )->where(
                        'global_roles.model_type',
                        (new User)->getMorphClass()
                    )->where(
                        'global_role.name',
                        'developer'
                    );
            })->distinct()
                ->orderBy('users.name')
                ->get([
                    'users.id',
                    'users.name',
                ]);
        }

        return response()->view(
            'academy.operations.outgoing',
            compact(
                'academy',
                'role',
                'items',
                'recipients',
                'settlementOnly'
            )
        )->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function create(
        Request $request,
        AcademyOutgoingObligationService $service
    ) {
        $data = $request->validate([
            'organization_id' => ['required', 'integer', 'min:1'],
            'recipient_user_id' => ['required', 'integer', 'min:1'],
            'category' => ['required', 'in:allowance,bonus,reimbursement'],
            'description' => ['required', 'string', 'max:200'],
            'amount' => [
                'required',
                'regex:/\A[0-9]{1,6}(?:\.[0-9]{1,2})?\z/',
            ],
            'due_on' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $service->create(
            $request,
            (int) $data['organization_id'],
            (int) $data['recipient_user_id'],
            $data['category'],
            $data['description'],
            app(AcademyBillingPeriod::class)->minor((string) $data['amount']),
            $data['due_on'] ?? null
        );

        return back()->with(
            'status',
            'Outgoing payment obligation created.'
        );
    }

    public function submit(
        Request $request,
        AcademyOutgoingPaymentService $service
    ) {
        $data = $request->validate([
            'organization_id' => ['required', 'integer', 'min:1'],
            'obligation_id' => ['required', 'integer', 'min:1'],
            'bank_id' => ['required', 'integer', 'min:1'],
            'amount' => [
                'required',
                'regex:/\A[0-9]{1,6}(?:\.[0-9]{1,2})?\z/',
            ],
            'transferred_on' => ['required', 'date_format:Y-m-d'],
            'transfer_reference' => ['required', 'string', 'max:120'],
            'proof' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:10240'],
            'password' => ['required', 'string', 'max:255'],
            'previous_submission_id' => ['nullable', 'integer', 'min:1'],
            'transfer_completed' => ['required', 'accepted'],
        ]);

        $service->submit(
            $request,
            (int) $data['organization_id'],
            (int) $data['obligation_id'],
            (int) $data['bank_id'],
            app(AcademyBillingPeriod::class)->minor((string) $data['amount']),
            $data['transferred_on'],
            $data['transfer_reference'],
            $request->file('proof'),
            $data['password'],
            isset($data['previous_submission_id'])
                ? (int) $data['previous_submission_id']
                : null
        );

        return back()->with(
            'status',
            'Payment proof submitted. Awaiting recipient confirmation.'
        );
    }

    public function review(
        Request $request,
        AcademyOutgoingPaymentService $service
    ) {
        if ($request->input('operation') === 'reconcile') {
            $request->validate([
                'final_settlement_verified' => ['required', 'accepted'],
                'receipt_verified' => ['required', 'accepted'],
                'actual_amount' => ['required', 'string'],
                'received_on' => ['required', 'date_format:Y-m-d'],
                'bank_reference' => ['required', 'string', 'max:120'],
                'remarks' => ['required', 'string', 'max:500'],
            ]);
        }

        $data = $request->validate([
            'organization_id' => ['required', 'integer', 'min:1'],
            'submission_id' => ['required', 'integer', 'min:1'],
            'operation' => ['required', 'in:confirm,issue,reconcile'],
            'actual_amount' => [
                'required_if:operation,confirm,reconcile',
                'nullable',
                'regex:/\A[0-9]{1,6}(?:\.[0-9]{1,2})?\z/',
            ],
            'received_on' => [
                'exclude_unless:operation,confirm,reconcile',
                'required',
                'date_format:Y-m-d',
            ],
            'bank_reference' => [
                'exclude_unless:operation,confirm,reconcile',
                'required',
                'string',
                'max:120',
            ],
            'receipt_verified' => [
                'exclude_unless:operation,confirm,reconcile',
                'required',
                'accepted',
            ],
            'issue_code' => [
                'exclude_unless:operation,issue',
                'required',
                'in:not_received,wrong_amount,wrong_account,wrong_proof,other',
            ],
            'remarks' => [
                'required_if:operation,issue',
                'nullable',
                'string',
                'max:500',
            ],
        ]);

        $service->review(
            $request,
            (int) $data['organization_id'],
            (int) $data['submission_id'],
            $data['operation'],
            isset($data['actual_amount'])
                ? app(AcademyBillingPeriod::class)->minor((string) $data['actual_amount'])
                : null,
            $data['received_on'] ?? null,
            $data['bank_reference'] ?? null,
            $data['issue_code'] ?? null,
            $data['remarks'] ?? null,
            in_array($data['operation'], ['confirm', 'reconcile'], true)
                && $request->boolean('receipt_verified'),
            $request->boolean('final_settlement_verified')
        );

        return back()->with(
            'status',
            in_array($data['operation'], ['confirm', 'reconcile'], true)
                ? 'Actual receipt confirmed.'
                : 'Payment issue reported.'
        );
    }
}
