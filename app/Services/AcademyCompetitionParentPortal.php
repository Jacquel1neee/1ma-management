<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AcademyCompetitionParentPortal
{
    private function parentUser(Request $request, int $org, string $permission): User
    {
        abort_unless(
            config('competitions.registration_enabled', false),
            404
        );

        abort_unless(config('organization.authorization_enabled') && $request === app('request')
            && $request->hasSession() && $request->user() instanceof User
            && ! $request->session()->exists(config('platform.session_key'))
            && $request->attributes->get('organization_id', $org) === $org
            && $request->attributes->get('active_role', 'parent') === 'parent', 403);
        $user = User::query()->whereKey($request->user()->getKey())->lockForUpdate()->first();
        $roles = app(OrganizationAuthorization::class);
        $session = $request->session();
        abort_unless($user && $user->is_active && ! $user->must_change_password && ! $user->isDeveloper()
          && (int) app(OrganizationContext::class)->resolve($user, $session)?->organization_id === $org
          && $roles->role($user, $session) === 'parent' && $roles->allows($user, $session, $permission), 403);

        return $user;
    }

    private function linked(int $org, int $user)
    {
        return DB::table('academy_competition_registrations as ga')
            ->join('guardians as g', 'g.id', '=', 'ga.guardian_id')
            ->join('guardian_student as gs', 'gs.guardian_id', '=', 'g.id')
            ->join('students as st', 'st.id', '=', 'ga.student_id')
            ->where('ga.organization_id', $org)->where('gs.organization_id', $org)
            ->where('g.organization_id', $org)->where('st.organization_id', $org)
            ->where('ga.submitted_by', $user)->where('g.user_id', $user)
            ->where('g.is_active', true)->whereColumn('gs.student_id', 'ga.student_id')
            ->where('gs.portal_access_enabled', true)->whereNull('st.deleted_at')
            ->where('st.status', 'active');
    }

    // Shared by the existing payer grant, bank, submission and private proof paths.
    public function checkInvoice(int $org, int $invoiceId, User $payer, bool $useSession): void
    {
        $invoice = DB::table('academy_invoices')->where('organization_id', $org)->where('id', $invoiceId)->first();
        abort_unless($invoice, 403);
        $tagged = str_starts_with(strtolower($invoice->billing_key), 'competition:');
        $linked = Schema::hasTable('academy_competition_registrations') && DB::table('academy_competition_registrations')
            ->where('organization_id', $org)->where('invoice_id', $invoiceId)->exists();
        if (! $tagged && ! $linked) {
            return;
        }
        abort_unless($linked && $tagged, 403);
        abort_unless(
            config('competitions.registration_enabled', false),
            403
        );

        if ($useSession) {
            $actor = $this->parentUser(app('request'), $org, 'payments.submit');
            abort_unless($actor->is($payer), 403);
        }
        // resolve() is called before upload and again inside its independent transaction.
        $verify = function () use ($org, $invoiceId, $payer, $invoice) {
            $a = $this->linked($org, $payer->id)->where('ga.invoice_id', $invoiceId)
                ->where('ga.status', 'approved')->select('ga.*')->lockForUpdate()->first();
            abort_unless($a && $invoice->billing_key === 'competition:'.$a->id &&
                (int) $invoice->student_id === (int) $a->student_id && $invoice->currency === $a->currency
                && (int) $a->fee_minor > 0 && (int) $invoice->total_minor === (int) $a->fee_minor, 403);
            $items = DB::table('academy_invoice_items')
                ->where('organization_id', $org)
                ->where('invoice_id', $invoiceId)
                ->lockForUpdate()
                ->get();

            abort_unless(
                $items->count() === 1
                && $items[0]->item_type === 'competition'
                && (int) $items[0]->amount_minor === (int) $a->fee_minor,
                403
            );

            app(AcademyGradingGuardianAccess::class)->requireLinkedStudent($payer, $org, (int) $a->student_id);
        };
        if (DB::transactionLevel() > 0) {
            $verify();
        } else {
            DB::transaction($verify);
        }
    }

    public function submit(Request $request, int $org, int $applicationId, int $grantId, int $amountMinor, string $date, string $reference, UploadedFile $proof, ?int $previous = null): int
    {
        $u = $this->parentUser($request, $org, 'payments.submit');
        $grant = app(AcademyPaymentPayerAuthorization::class)->resolve($org, $grantId, $u);
        abort_unless($this->linked($org, $u->id)->where('ga.id', $applicationId)
            ->where('ga.status', 'approved')->where('ga.invoice_id', $grant->invoice_id)->exists(), 403);

        return app(AcademyPaymentSubmissionService::class)->submit($request, $org, $grantId, $amountMinor, $date, $reference, $proof, $previous);
    }

    private function notices(Request $request, int $org, ?int $studentId = null)
    {
        $u = $this->parentUser($request, $org, 'competitions.view');
        $base = $this->linked($org, $u->id);

        if ($studentId !== null) {
            $base->where('ga.student_id', $studentId);
        }

        $paymentAllowed = app(OrganizationAuthorization::class)->allows($u, $request->session(), 'payments.submit');
        $mysql = DB::getDriverName() === 'mysql';
        $g = $mysql ? "concat('competition:',ga.id,':',n.event_type)" : "'competition:' || ga.id || ':' || n.event_type";
        $p = $mysql ? "concat('payment:incoming:',s.id,':',e.id,':',n.event_type)" : "'payment:incoming:' || s.id || ':' || e.id || ':' || n.event_type";

        return DB::table('academy_notifications as n')->where('n.organization_id', $org)->where('n.user_id', $u->id)
            ->where(function ($q) use ($base, $g, $p, $paymentAllowed, $org, $u) {
                $q->where(function ($x) use ($base, $g) {
                    $x->where('n.module', 'competitions')->whereExists((clone $base)->selectRaw('1')->whereRaw("n.event_key = $g"));
                });
                if ($paymentAllowed) {
                    $q->orWhere(function ($x) use ($base, $p, $org, $u) {
                        $x->where('n.module', 'payments')->whereIn('n.event_type', ['payment_approved', 'payment_rejected'])
                            ->whereExists((clone $base)->join('academy_payment_submissions as s', 's.invoice_id', '=', 'ga.invoice_id')
                                ->join('academy_payment_receipt_events as e', 'e.submission_id', '=', 's.id')
                                ->where('s.organization_id', $org)->where('e.organization_id', $org)->where('s.submitted_by', $u->id)
                                ->selectRaw('1')->whereRaw("n.event_key = $p"));
                    });
                }
            });
    }

    public function unreadForMemberStudent(
        Request $request,
        int $org,
        int $studentId
    ): int {
        abort_unless($studentId > 0, 404);

        return $this->notices($request, $org, $studentId)
            ->where('n.module', 'competitions')
            ->whereNull('n.read_at')
            ->count();
    }

    public function inbox(Request $request, int $org): array
    {
        $q = $this->notices($request, $org);

        return ['unread' => (clone $q)->whereNull('n.read_at')->count(),
            'notifications' => $q->orderByDesc('n.id')->paginate(20, ['n.id', 'n.event_type', 'n.title', 'n.message', 'n.read_at', 'n.created_at'])];
    }

    public function markRead(Request $request, int $org, int $id): void
    {
        DB::transaction(function () use ($request, $org, $id) {
            $row = $this->notices($request, $org)->where('n.id', $id)->lockForUpdate()->first(['n.id', 'n.user_id']);
            abort_unless($row, 404);
            DB::table('academy_notifications')->where('organization_id', $org)->where('user_id', $row->user_id)
                ->where('id', $id)->whereNull('read_at')->update(['read_at' => now(), 'updated_at' => now()]);
        });
    }
}
