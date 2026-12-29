<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AcademyBillingPeriod;
use App\Services\AcademyPaymentBankAccessService;
use App\Services\AcademyPaymentSubmissionService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class AcademyPayerController extends Controller
{
    public function __construct(
        private AcademyPaymentSubmissionService $submissions,
        private AcademyBillingPeriod $periods,
    ) {}

    private function payer(Request $request): User
    {
        abort_unless(
            config('organization.authorization_enabled'),
            404
        );

        abort_unless(
            $request === app('request')
            && $request->hasSession()
            && $request->user() instanceof User
            && ! $request->session()->has('1ma.platform_context'),
            403
        );

        $payer = $request->user()->fresh();

        abort_unless(
            $payer instanceof User
            && $payer->is_active
            && ! $payer->must_change_password
            && ! $payer->isDeveloper(),
            403
        );

        abort_unless(
            Schema::hasTable('academy_payment_authorizations')
            && Schema::hasTable('academy_payment_receipt_events')
            && Schema::hasColumn(
                'academy_payment_submissions',
                'payment_authorization_id'
            ),
            503
        );

        return $payer;
    }

    private function payerNotificationQuery(Request $request)
    {
        $payer = $this->payer($request);

        abort_unless(
            Schema::hasTable('academy_notifications'),
            503
        );

        return DB::table('academy_notifications as n')
            ->where('n.user_id', $payer->id)
            ->where('n.module', 'payments')
            ->whereIn('n.event_type', [
                'payment_approved',
                'payment_rejected',
            ])
            ->where('n.event_key', 'like', 'payment:incoming:%')
            ->whereExists(function ($query) {
                $query->selectRaw('1')
                    ->from('organizations as o')
                    ->whereColumn('o.id', 'n.organization_id')
                    ->where('o.is_active', true);
            });
    }

    public function notifications(Request $request)
    {
        $query = $this->payerNotificationQuery($request);

        $unread = (clone $query)
            ->whereNull('n.read_at')
            ->count();

        $notifications = $query
            ->join('organizations as o', 'o.id', '=', 'n.organization_id')
            ->select([
                'n.id',
                'n.title',
                'n.message',
                'n.read_at',
                'n.created_at',
                'o.name as academy_name',
            ])
            ->orderByDesc('n.id')
            ->paginate(20);

        return response()
            ->view('academy.payer-notifications', [
                'notifications' => $notifications,
                'unread' => $unread,
            ])
            ->header('Cache-Control', 'private, no-store, max-age=0')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function readNotification(Request $request, int $notification)
    {
        $query = $this->payerNotificationQuery($request)
            ->where('n.id', $notification);

        abort_unless((clone $query)->exists(), 404);

        $query->whereNull('n.read_at')->update([
            'read_at' => now(),
            'updated_at' => now(),
        ]);

        return redirect()->route('academy.payer.notifications.index');
    }

    public function readAllNotifications(Request $request)
    {
        $this->payerNotificationQuery($request)
            ->whereNull('n.read_at')
            ->update([
                'read_at' => now(),
                'updated_at' => now(),
            ]);

        return redirect()->route('academy.payer.notifications.index');
    }

    public function index(Request $request)
    {
        $payer = $this->payer($request);

        $grants = DB::table('academy_payment_authorizations as a')
            ->join('organizations as o', 'o.id', '=', 'a.organization_id')
            ->join('academy_invoices as i', function ($join) {
                $join->on('i.id', '=', 'a.invoice_id')
                    ->on('i.organization_id', '=', 'a.organization_id');
            })
            ->join('receiving_bank_accounts as b', function ($join) {
                $join->on('b.id', '=', 'a.receiving_bank_account_id')
                    ->on('b.organization_id', '=', 'a.organization_id');
            })
            ->join('users as recipient', 'recipient.id', '=', 'a.recipient_user_id')
            ->where('a.payer_user_id', $payer->id)
            ->where('a.recipient_user_id', '!=', $payer->id)
            ->where('a.is_active', true)
            ->whereNull('a.revoked_at_utc')
            ->where('a.expires_at_utc', '>', now('UTC'))
            ->where('o.is_active', true)
            ->where('b.is_active', true)
            ->whereNull('b.recipient_user_id')
            ->where('recipient.is_active', true)
            ->where('recipient.must_change_password', false)
            ->whereIn('i.status', ['issued', 'partial'])
            ->whereExists(function ($query) {
                $query->selectRaw('1')
                    ->from('organization_memberships as m')
                    ->join('organization_user_roles as ur', 'ur.membership_id', '=', 'm.id')
                    ->join('roles as r', 'r.id', '=', 'ur.role_id')
                    ->whereColumn('m.organization_id', 'a.organization_id')
                    ->whereColumn('m.user_id', 'a.recipient_user_id')
                    ->where('m.is_active', true)
                    ->where('r.name', 'owner')
                    ->where('r.guard_name', 'web');
            })
            ->select([
                'a.id',
                'a.organization_id',
                'a.invoice_id',
                'a.expires_at_utc',
                'o.name as academy_name',
                'o.timezone',
                'i.invoice_number',
                'i.currency',
                'i.total_minor',
                'i.due_on',
                'b.bank_name',
                'b.account_last_four',
            ])
            ->orderByDesc('a.id')
            ->paginate(15, ['*'], 'invoice_page')
            ->withQueryString();

        foreach ($grants as $grant) {
            $confirmed = DB::table('academy_payment_allocations as al')
                ->join('academy_payments as p', function ($join) {
                    $join->on('p.id', '=', 'al.payment_id')
                        ->on('p.organization_id', '=', 'al.organization_id');
                })
                ->join('academy_payment_submissions as s', function ($join) {
                    $join->on('s.id', '=', 'p.submission_id')
                        ->on('s.organization_id', '=', 'p.organization_id')
                        ->on('s.invoice_id', '=', 'al.invoice_id');
                })
                ->where('al.organization_id', $grant->organization_id)
                ->where('al.invoice_id', $grant->invoice_id)
                ->where('p.currency', $grant->currency)
                ->where('s.status', 'confirmed')
                ->sum('al.amount_minor');

            $grant->outstanding_minor = max(
                0,
                (int) $grant->total_minor - (int) $confirmed
            );

            $grant->pending = DB::table('academy_payment_submissions')
                ->where('organization_id', $grant->organization_id)
                ->where('invoice_id', $grant->invoice_id)
                ->where('status', 'pending')
                ->exists();

            $grant->resubmissions = DB::table('academy_payment_submissions as s')
                ->where('s.organization_id', $grant->organization_id)
                ->where('s.invoice_id', $grant->invoice_id)
                ->where('s.submitted_by', $payer->id)
                ->where('s.status', 'disputed')
                ->whereNotExists(function ($query) {
                    $query->selectRaw('1')
                        ->from('academy_payment_submissions as child')
                        ->whereColumn('child.organization_id', 's.organization_id')
                        ->whereColumn('child.previous_submission_id', 's.id');
                })
                ->orderByDesc('s.id')
                ->get([
                    's.id',
                    's.transfer_reference',
                    's.amount_minor',
                    's.transferred_on',
                    's.issue_code',
                    's.actual_received_minor',
                ]);
        }

        $history = DB::table('academy_payment_submissions as s')
            ->join('organizations as o', 'o.id', '=', 's.organization_id')
            ->join('academy_invoices as i', function ($join) {
                $join->on('i.id', '=', 's.invoice_id')
                    ->on('i.organization_id', '=', 's.organization_id');
            })
            ->where('s.submitted_by', $payer->id)
            ->where('o.is_active', true)
            ->select([
                's.id',
                's.organization_id',
                's.amount_minor',
                's.currency',
                's.status',
                's.transferred_on',
                's.transfer_reference',
                's.previous_submission_id',
                's.actual_received_minor',
                's.issue_code',
                's.review_reason',
                'o.name as academy_name',
                'i.invoice_number',
            ])
            ->orderByDesc('s.id')
            ->paginate(20, ['*'], 'history_page')
            ->withQueryString();

        return response()
            ->view('academy.payer-payments', [
                'grants' => $grants,
                'history' => $history,
            ])
            ->header('Cache-Control', 'private, no-store, max-age=0')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function bankDetails(
        Request $request,
        AcademyPaymentBankAccessService $access
    ) {
        $this->payer($request);

        $data = $request->validate([
            'organization_id' => ['required', 'integer', 'min:1'],
            'authorization_id' => ['required', 'integer', 'min:1'],
            'password' => ['required', 'string', 'max:1024'],
        ]);

        $details = $access->reveal(
            $request,
            (int) $data['organization_id'],
            (int) $data['authorization_id'],
            $data['password']
        );

        return response()
            ->view('academy.payer-bank-details', [
                'details' => $details,
            ])
            ->header('Cache-Control', 'private, no-store, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('X-Frame-Options', 'DENY');
    }

    public function submit(Request $request)
    {
        $this->payer($request);

        $data = $request->validate([
            'organization_id' => ['required', 'integer', 'min:1'],
            'authorization_id' => ['required', 'integer', 'min:1'],
            'amount' => [
                'required',
                'regex:/\A[0-9]{1,6}(?:\.[0-9]{1,2})?\z/',
            ],
            'transferred_on' => ['required', 'date_format:Y-m-d'],
            'transfer_reference' => ['required', 'string', 'max:120'],
            'proof' => [
                'required',
                'file',
                'mimetypes:image/jpeg,image/png,application/pdf',
                'max:10240',
            ],
            'previous_submission_id' => ['nullable', 'integer', 'min:1'],
            'transfer_completed' => ['required', 'accepted'],
        ]);

        try {
            $this->submissions->submit(
                $request,
                (int) $data['organization_id'],
                (int) $data['authorization_id'],
                $this->periods->minor((string) $data['amount']),
                $data['transferred_on'],
                $data['transfer_reference'],
                $request->file('proof'),
                isset($data['previous_submission_id'])
                    ? (int) $data['previous_submission_id']
                    : null
            );
        } catch (DomainException|InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'payment' => $e->getMessage(),
            ]);
        }

        return redirect()
            ->route('academy.payer.index')
            ->with(
                'payer_payment_saved',
                'Payment proof submitted. Awaiting recipient verification.'
            );
    }
}
