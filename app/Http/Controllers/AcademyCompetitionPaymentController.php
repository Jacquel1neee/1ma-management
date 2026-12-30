<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AcademyCompetitionParentPortal;
use App\Services\AcademyCompetitionTeamFinance;
use App\Services\AcademyCompetitionTeamPortal;
use App\Services\AcademyPaymentPayerAuthorization;
use App\Services\AcademyPaymentSubmissionService;
use App\Services\OrganizationAuthorization;
use App\Services\OrganizationContext;
use App\Services\OrganizationStaffAuthorization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class AcademyCompetitionPaymentController extends Controller
{
    public function __construct(
        private AcademyCompetitionParentPortal $individual,
        private AcademyCompetitionTeamPortal $teamPortal,
        private AcademyCompetitionTeamFinance $teamFinance,
        private AcademyPaymentPayerAuthorization $payers,
        private AcademyPaymentSubmissionService $submissions,
        private OrganizationAuthorization $permissions,
        private OrganizationContext $organizations,
        private OrganizationStaffAuthorization $staff
    ) {}

    private function context(
        Request $request,
        array $roles,
        string $permission
    ): array {
        abort_unless(
            config('competitions.registration_enabled', false),
            404
        );

        abort_unless(
            config('organization.authorization_enabled', false)
            && $request === app('request')
            && $request->hasSession()
            && $request->user() instanceof User
            && ! $request->session()->exists(
                config('platform.session_key')
            ),
            403
        );

        $actor = User::query()->find(
            $request->user()->getKey()
        );

        abort_unless(
            $actor
            && $actor->is_active
            && ! $actor->must_change_password
            && ! $actor->isDeveloper(),
            403
        );

        $membership = $this->organizations->resolve(
            $actor,
            $request->session()
        );

        $role = $this->permissions->role(
            $actor,
            $request->session()
        );

        abort_unless(
            $membership
            && $membership->is_active
            && in_array($role, $roles, true)
            && $request->attributes->get('active_role') === $role
            && $request->attributes->get('organization_id')
                === (int) $membership->organization_id
            && $this->staff->organizationId($actor)
                === (int) $membership->organization_id
            && $this->permissions->allows(
                $actor,
                $request->session(),
                $permission
            ),
            403
        );

        $organization = $membership->organization;

        abort_unless(
            $organization && $organization->is_active,
            403
        );

        abort_unless(
            Schema::hasTable('academy_competitions')
            && Schema::hasTable('academy_competition_divisions')
            && Schema::hasTable('academy_competition_registrations'),
            503
        );

        if (config('competitions.results_enabled', false)) {
            abort_unless(
                Schema::hasTable('academy_competition_results'),
                503
            );
        }

        if (! $request->isMethod('GET')) {
            $request->validate([
                'organization_id' => [
                    'required', 'integer', 'min:1',
                ],
            ]);

            abort_unless(
                (int) $request->input('organization_id')
                    === (int) $organization->id,
                403
            );
        }

        return [$actor, $organization, $role];
    }

    private function teamsEnabled(): bool
    {
        return config('competitions.teams_enabled', false)
            && config('competitions.team_finance_enabled', false);
    }

    private function individualBills(int $org, int $actor)
    {
        return DB::table('academy_competition_registrations as r')
            ->join('guardians as g', 'g.id', '=', 'r.guardian_id')
            ->join('guardian_student as gs', function ($join) {
                $join->on('gs.guardian_id', '=', 'g.id')
                    ->on('gs.student_id', '=', 'r.student_id');
            })
            ->join('students as s', 's.id', '=', 'r.student_id')
            ->join('academy_competitions as c', 'c.id', '=', 'r.competition_id')
            ->join('academy_competition_divisions as d', 'd.id', '=', 'r.division_id')
            ->join('academy_invoices as i', 'i.id', '=', 'r.invoice_id')
            ->where('r.organization_id', $org)
            ->where('g.organization_id', $org)
            ->where('gs.organization_id', $org)
            ->where('s.organization_id', $org)
            ->where('c.organization_id', $org)
            ->where('d.organization_id', $org)
            ->where('i.organization_id', $org)
            ->whereColumn('d.competition_id', 'r.competition_id')
            ->whereColumn('i.student_id', 'r.student_id')
            ->whereColumn('i.total_minor', 'r.fee_minor')
            ->whereColumn('i.currency', 'r.currency')
            ->where('r.submitted_by', $actor)
            ->where('g.user_id', $actor)
            ->where('g.is_active', true)
            ->where('gs.portal_access_enabled', true)
            ->where('s.status', 'active')
            ->whereNull('s.deleted_at')
            ->where('r.status', 'approved')
            ->where('r.fee_minor', '>', 0)
            ->where('r.currency', 'MYR')
            ->whereNotIn('d.discipline', [
                'team_pattern',
                'team_sparring',
            ]);
    }

    private function teamBills(int $org, int $actor)
    {
        return DB::table('academy_competition_team_charges as ch')
            ->join('academy_competition_team_members as tm', 'tm.id', '=', 'ch.team_member_id')
            ->join('academy_competition_teams as t', 't.id', '=', 'ch.team_id')
            ->join('academy_competitions as c', 'c.id', '=', 't.competition_id')
            ->join('academy_competition_divisions as d', 'd.id', '=', 't.division_id')
            ->join('students as s', 's.id', '=', 'ch.student_id')
            ->join('academy_invoices as i', 'i.id', '=', 'ch.invoice_id')
            ->where('ch.organization_id', $org)
            ->where('tm.organization_id', $org)
            ->where('t.organization_id', $org)
            ->where('c.organization_id', $org)
            ->where('d.organization_id', $org)
            ->where('s.organization_id', $org)
            ->where('i.organization_id', $org)
            ->whereColumn('tm.team_id', 'ch.team_id')
            ->whereColumn('tm.student_id', 'ch.student_id')
            ->whereColumn('tm.division_id', 't.division_id')
            ->whereColumn('d.competition_id', 't.competition_id')
            ->whereColumn('i.student_id', 'ch.student_id')
            ->whereColumn('i.total_minor', 'ch.fee_minor')
            ->whereColumn('i.currency', 'ch.currency')
            ->where('ch.currency', 'MYR')
            ->where('ch.fee_minor', '>', 0)
            ->where('ch.payer_user_id', $actor)
            ->where('tm.confirmed_by', $actor)
            ->where('tm.status', 'confirmed')
            ->where('t.status', 'locked')
            ->where('s.status', 'active')
            ->whereNull('s.deleted_at')
            ->whereExists(function ($query) use ($org, $actor) {
                $query->selectRaw('1')
                    ->from('guardians as g')
                    ->join('guardian_student as gs', 'gs.guardian_id', '=', 'g.id')
                    ->where('g.organization_id', $org)
                    ->where('gs.organization_id', $org)
                    ->where('g.user_id', $actor)
                    ->where('g.is_active', true)
                    ->where('gs.portal_access_enabled', true)
                    ->whereColumn('gs.student_id', 'ch.student_id');
            });
    }

    private function verifyBill(
        int $org,
        User $actor,
        object $bill
    ): void {
        if ($bill->kind === 'team') {
            abort_unless($this->teamsEnabled(), 404);

            $this->teamFinance->checkInvoice(
                $org,
                (int) $bill->invoice_id,
                $actor,
                true
            );

            return;
        }

        $this->individual->checkInvoice(
            $org,
            (int) $bill->invoice_id,
            $actor,
            true
        );
    }

    private function paymentState(
        int $org,
        User $actor,
        object $bill
    ): array {
        $this->verifyBill($org, $actor, $bill);

        $invoice = (int) $bill->invoice_id;

        $received = (int) DB::table('academy_payment_allocations as a')
            ->join('academy_payments as p', 'p.id', '=', 'a.payment_id')
            ->join('academy_payment_submissions as s', 's.id', '=', 'p.submission_id')
            ->where('a.organization_id', $org)
            ->where('p.organization_id', $org)
            ->where('s.organization_id', $org)
            ->where('a.invoice_id', $invoice)
            ->where('s.invoice_id', $invoice)
            ->where('s.status', 'confirmed')
            ->where('s.currency', 'MYR')
            ->where('p.currency', 'MYR')
            ->whereNotNull('s.reviewed_at_utc')
            ->whereColumn('s.reviewed_by', 'p.confirmed_by')
            ->whereColumn('s.recipient_user_id', 'p.confirmed_by')
            ->whereColumn('s.actual_received_minor', 'p.amount_minor')
            ->whereColumn('a.amount_minor', 'p.amount_minor')
            ->whereColumn('s.submitted_by', '<>', 's.recipient_user_id')
            ->whereExists(function ($query) use ($org) {
                $query->selectRaw('1')
                    ->from('academy_payment_receipt_events as e')
                    ->where('e.organization_id', $org)
                    ->whereColumn('e.submission_id', 's.id')
                    ->whereColumn('e.actor_id', 'p.confirmed_by')
                    ->where('e.event_type', 'receipt_confirmed')
                    ->where('e.new_status', 'confirmed')
                    ->whereColumn('e.actual_received_minor', 'p.amount_minor');
            })
            ->sum('a.amount_minor');

        $fee = (int) $bill->fee_minor;

        $data = [
            'remaining' => max(0, $fee - $received),
            'authorization_id' => null,
            'status' => 'unavailable',
        ];

        if ($bill->invoice_status === 'paid') {
            if ($received === $fee) {
                $data['status'] = 'paid';
            }

            return $data;
        }

        if (
            ! in_array($bill->invoice_status, ['issued', 'partial'], true)
            || $data['remaining'] <= 0
        ) {
            return $data;
        }

        $pending = DB::table('academy_payment_submissions')
            ->where('organization_id', $org)
            ->where('invoice_id', $invoice)
            ->where('status', 'pending')
            ->exists();

        if ($pending) {
            $data['status'] = 'pending';

            return $data;
        }

        $latest = DB::table('academy_payment_submissions')
            ->where('organization_id', $org)
            ->where('invoice_id', $invoice)
            ->where('submitted_by', $actor->id)
            ->orderByDesc('id')
            ->first();

        if ($latest && $latest->status === 'disputed') {
            $data['status'] = 'disputed';

            return $data;
        }

        $grant = DB::table('academy_payment_authorizations as a')
            ->join(
                'receiving_bank_accounts as b',
                'b.id',
                '=',
                'a.receiving_bank_account_id'
            )
            ->where('a.organization_id', $org)
            ->where('b.organization_id', $org)
            ->where('a.invoice_id', $invoice)
            ->where('a.payer_user_id', $actor->id)
            ->where('a.is_active', true)
            ->whereNull('a.revoked_at_utc')
            ->where('a.expires_at_utc', '>', now('UTC'))
            ->where('b.is_active', true)
            ->whereNull('b.recipient_user_id')
            ->orderByDesc('a.id')
            ->value('a.id');

        if (! $grant) {
            $data['status'] = 'awaiting_authorization';

            return $data;
        }

        try {
            $resolved = $this->payers->resolve(
                $org,
                (int) $grant,
                $actor
            );

            if ((int) $resolved->invoice_id !== $invoice) {
                return $data;
            }
        } catch (HttpExceptionInterface $exception) {
            if (! in_array($exception->getStatusCode(), [403, 404, 409], true)) {
                throw $exception;
            }

            return $data;
        } catch (\DomainException $exception) {
            return $data;
        }

        $data['authorization_id'] = (int) $grant;
        $data['status'] = $received > 0 ? 'partial' : 'unpaid';

        return $data;
    }

    private function teamNotices(int $org, int $actor)
    {
        $invoiceKey = DB::getDriverName() === 'mysql'
            ? "concat('team-fee:',ch.invoice_id,':issued')"
            : "'team-fee:' || ch.invoice_id || ':issued'";

        $paymentKey = DB::getDriverName() === 'mysql'
            ? "concat('payment:incoming:',ps.id,':',pe.id,':',n.event_type)"
            : "'payment:incoming:' || ps.id || ':' || pe.id || ':' || n.event_type";

        return DB::table('academy_notifications as n')
            ->where('n.organization_id', $org)
            ->where('n.user_id', $actor)
            ->where(function ($query) use (
                $org,
                $actor,
                $invoiceKey,
                $paymentKey
            ) {
                $query->where(function ($invoice) use (
                    $org,
                    $actor,
                    $invoiceKey
                ) {
                    $invoice->where('n.module', 'competitions')
                        ->where('n.event_type', 'team_invoice_issued')
                        ->whereExists(
                            $this->teamBills($org, $actor)
                                ->selectRaw('1')
                                ->whereRaw("n.event_key = $invoiceKey")
                        );
                })->orWhere(function ($payment) use (
                    $org,
                    $actor,
                    $paymentKey
                ) {
                    $payment->where('n.module', 'payments')
                        ->whereIn('n.event_type', [
                            'payment_approved',
                            'payment_rejected',
                        ])
                        ->whereExists(
                            $this->teamBills($org, $actor)
                                ->join(
                                    'academy_payment_submissions as ps',
                                    'ps.invoice_id',
                                    '=',
                                    'ch.invoice_id'
                                )
                                ->join(
                                    'academy_payment_receipt_events as pe',
                                    'pe.submission_id',
                                    '=',
                                    'ps.id'
                                )
                                ->where('ps.organization_id', $org)
                                ->where('pe.organization_id', $org)
                                ->where('ps.submitted_by', $actor)
                                ->selectRaw('1')
                                ->whereRaw("n.event_key = $paymentKey")
                        );
                });
            });
    }

    public function index(Request $request): View
    {
        [$actor, $organization] = $this->context(
            $request,
            ['parent'],
            'competitions.view'
        );

        $org = (int) $organization->id;

        $canPay = $this->permissions->allows(
            $actor,
            $request->session(),
            'payments.submit'
        );

        $individualInbox = $this->individual->inbox(
            $request,
            $org
        );

        $teamInbox = null;
        $billingInbox = null;

        if (config('competitions.teams_enabled', false)) {
            $teamInbox = $this->teamPortal->inbox(
                $request,
                $org
            );
        }

        $individualBills = null;
        $teamBills = null;
        $states = [];

        if ($canPay) {
            $individualBills = $this->individualBills($org, $actor->id)
                ->orderByDesc('r.id')
                ->paginate(10, [
                    'r.id',
                    'r.student_id',
                    'r.invoice_id',
                    'r.fee_minor',
                    's.name as student_name',
                    'c.title',
                    'd.name as division_name',
                    'i.status as invoice_status',
                ], 'individual_bills');

            foreach ($individualBills as $bill) {
                $bill->kind = 'individual';

                $states[$bill->invoice_id] = $this->paymentState(
                    $org,
                    $actor,
                    $bill
                );
            }

            if ($this->teamsEnabled()) {
                abort_unless(
                    Schema::hasTable('academy_competition_team_charges'),
                    503
                );

                $teamBills = $this->teamBills($org, $actor->id)
                    ->orderByDesc('ch.id')
                    ->paginate(10, [
                        'ch.id',
                        'ch.student_id',
                        'ch.invoice_id',
                        'ch.fee_minor',
                        'ch.fee_mode',
                        's.name as student_name',
                        'c.title',
                        'd.name as division_name',
                        't.name as team_name',
                        'i.status as invoice_status',
                    ], 'team_bills');

                foreach ($teamBills as $bill) {
                    $bill->kind = 'team';

                    $states[$bill->invoice_id] = $this->paymentState(
                        $org,
                        $actor,
                        $bill
                    );
                }

                $notices = $this->teamNotices($org, $actor->id);

                $billingInbox = [
                    'unread' => (clone $notices)
                        ->whereNull('n.read_at')->count(),
                    'notifications' => $notices->orderByDesc('n.id')
                        ->paginate(20, [
                            'n.id',
                            'n.title',
                            'n.message',
                            'n.read_at',
                            'n.event_type',
                            'n.created_at',
                        ], 'team_billing_notifications'),
                ];
            }
        }

        return view('academy.competitions.payments', compact(
            'organization',
            'canPay',
            'individualBills',
            'teamBills',
            'individualInbox',
            'teamInbox',
            'billingInbox',
            'states'
        ));
    }

    public function submit(
        Request $request,
        int $invoice
    ): RedirectResponse {
        [$actor, $organization] = $this->context(
            $request,
            ['parent'],
            'payments.submit'
        );

        abort_unless(
            $this->permissions->allows(
                $actor,
                $request->session(),
                'competitions.view'
            ),
            403
        );

        $org = (int) $organization->id;

        $data = $request->validate([
            'kind' => ['required', 'in:individual,team'],
            'authorization_id' => ['required', 'integer', 'min:1'],
            'amount' => [
                'required',
                'string',
                'regex:/\A[0-9]{1,6}(?:\.[0-9]{1,2})?\z/',
            ],
            'transferred_on' => [
                'required',
                'date_format:Y-m-d',
                'before_or_equal:'.now($organization->timezone)->toDateString(),
            ],
            'reference' => ['required', 'string', 'max:120'],
            'proof' => [
                'required',
                'file',
                'mimes:jpg,jpeg,png,pdf',
                'max:10240',
            ],
        ]);

        if ($data['kind'] === 'team') {
            abort_unless($this->teamsEnabled(), 404);

            $bill = $this->teamBills($org, $actor->id)
                ->where('ch.invoice_id', $invoice)
                ->first([
                    'ch.id',
                    'ch.invoice_id',
                    'ch.fee_minor',
                    'i.status as invoice_status',
                ]);
        } else {
            $bill = $this->individualBills($org, $actor->id)
                ->where('r.invoice_id', $invoice)
                ->first([
                    'r.id',
                    'r.invoice_id',
                    'r.fee_minor',
                    'i.status as invoice_status',
                ]);
        }

        abort_unless($bill, 403);

        $bill->kind = $data['kind'];

        $state = $this->paymentState($org, $actor, $bill);

        abort_unless(
            $state['authorization_id'] !== null
            && $state['authorization_id']
                === (int) $data['authorization_id'],
            403
        );

        $parts = explode('.', $data['amount'], 2);

        $minor = ((int) $parts[0] * 100)
            + (int) str_pad($parts[1] ?? '', 2, '0');

        if ($minor <= 0 || $minor > $state['remaining']) {
            throw ValidationException::withMessages([
                'amount' => 'Check the outstanding balance.',
            ]);
        }

        try {
            if ($bill->kind === 'individual') {
                $this->individual->submit(
                    $request,
                    $org,
                    (int) $bill->id,
                    (int) $data['authorization_id'],
                    $minor,
                    $data['transferred_on'],
                    $data['reference'],
                    $request->file('proof')
                );
            } else {
                $this->submissions->submit(
                    $request,
                    $org,
                    (int) $data['authorization_id'],
                    $minor,
                    $data['transferred_on'],
                    $data['reference'],
                    $request->file('proof')
                );
            }
        } catch (\DomainException $exception) {
            throw ValidationException::withMessages([
                'proof' => 'Unable to submit the payment. Check the payment details.',
            ]);
        }

        return redirect()
            ->route('academy.competitions.payments.index')
            ->with('competition_payment', 'submitted');
    }

    public function read(
        Request $request,
        string $source,
        int $notification
    ): RedirectResponse {
        [$actor, $organization] = $this->context(
            $request,
            ['parent'],
            'competitions.view'
        );

        $org = (int) $organization->id;

        if ($source === 'individual') {
            $this->individual->markRead(
                $request,
                $org,
                $notification
            );
        } elseif ($source === 'team') {
            abort_unless(config('competitions.teams_enabled'), 404);

            $this->teamPortal->markRead(
                $request,
                $org,
                $notification
            );
        } else {
            abort_unless(
                $source === 'billing'
                && $this->teamsEnabled(),
                404
            );

            abort_unless(
                $this->permissions->allows(
                    $actor,
                    $request->session(),
                    'payments.submit'
                ),
                403
            );

            DB::transaction(function () use (
                $org,
                $actor,
                $notification
            ) {
                $notice = $this->teamNotices($org, $actor->id)
                    ->where('n.id', $notification)
                    ->lockForUpdate()
                    ->first(['n.id']);

                abort_unless($notice, 404);

                DB::table('academy_notifications')
                    ->where('organization_id', $org)
                    ->where('user_id', $actor->id)
                    ->where('id', $notification)
                    ->whereNull('read_at')
                    ->update([
                        'read_at' => now(),
                        'updated_at' => now(),
                    ]);
            });
        }

        return redirect()
            ->route('academy.competitions.payments.index');
    }
}
