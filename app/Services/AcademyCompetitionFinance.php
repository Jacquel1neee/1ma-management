<?php

namespace App\Services;

use App\Models\AcademyCompetition;
use App\Models\AcademyCompetitionRegistration as Application;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AcademyCompetitionFinance
{
    public function __construct(private AuditLogService $audit) {}

    // Only the owner can retry deferred billing. Never accept an invoice ID or amount.
    public function retry(Request $request, int $organizationId, int $applicationId): int
    {
        abort_unless(
            config('competitions.registration_enabled', false),
            404
        );

        abort_unless(
            $request->hasSession()
            && $request->user()
            && app(OrganizationAuthorization::class)->allows(
                $request->user(),
                $request->session(),
                'competitions.manage'
            ),
            403
        );

        return app(AcademyFinanceAuthorization::class)->write(
            $request, $organizationId, function ($org, $actor) use ($request, $applicationId) {
                abort_unless(
                    app(OrganizationAuthorization::class)->allows(
                        $actor,
                        $request->session(),
                        'competitions.manage'
                    ),
                    403
                );

                $a = Application::query()->forOrganization($org->id)->whereKey($applicationId)->lockForUpdate()->firstOrFail();
                abort_unless($a->status === 'approved' && (int) $a->fee_minor > 0, 409);
                if ($a->invoice_id !== null) {
                    $this->invoice($a);

                    return (int) $a->invoice_id;
                }
                $this->issue($request, $a, $actor);
                abort_unless($a->invoice_id !== null, 409, 'No eligible membership.');

                return (int) $a->invoice_id;
            }
        );
    }

    // Called after approval under the organization and application locks.
    public function approved(
        Request $request,
        Application $application
    ): void {
        abort_unless(
            DB::transactionLevel() > 0
            && config('competitions.registration_enabled', false)
            && config('organization.authorization_enabled', false)
            && $request === app('request')
            && $request->hasSession()
            && ! $request->session()->exists(
                config('platform.session_key')
            ),
            403
        );

        $orgId = (int) $application->organization_id;

        $actor = $request->user();

        abort_unless(
            $actor instanceof User
            && $request->attributes->get('organization_id') === $orgId,
            403
        );

        $actor = User::query()
            ->whereKey($actor->id)
            ->lockForUpdate()
            ->firstOrFail();

        $permissions = app(OrganizationAuthorization::class);

        $role = $permissions->role(
            $actor,
            $request->session()
        );

        abort_unless(
            $actor->is_active
            && ! $actor->must_change_password
            && ! $actor->isDeveloper()
            && in_array($role, ['owner', 'coach'], true)
            && $request->attributes->get('active_role') === $role
            && app(OrganizationStaffAuthorization::class)
                ->organizationId($actor) === $orgId
            && $permissions->allows(
                $actor,
                $request->session(),
                'competitions.approve'
            ),
            403
        );

        $a = Application::query()
            ->forOrganization($orgId)
            ->whereKey($application->id)
            ->lockForUpdate()
            ->firstOrFail();

        abort_unless(
            (int) $a->reviewed_by === (int) $actor->id,
            403
        );

        if ($role === 'coach') {
            $profile = DB::table('academy_coach_profiles')
                ->where('organization_id', $orgId)
                ->where('id', $a->assigned_coach_profile_id)
                ->where('user_id', $actor->id)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            abort_unless($profile, 403);
        }

        $this->issue($request, $a, $actor);

        $application->refresh();
    }

    private function issue(
        Request $request,
        Application $a,
        User $actor
    ): void {
        abort_unless(DB::transactionLevel() > 0, 403);

        $orgId = (int) $a->organization_id;
        $application = $a;

        abort_unless($a->status === 'approved' && $a->reviewed_by && $a->reviewed_at, 409);
        if ((int) $a->fee_minor === 0) {
            abort_unless($a->invoice_id === null, 409);

            return;
        }
        abort_unless($a->currency === 'MYR' && (int) $a->fee_minor > 0, 409);
        if ($a->invoice_id !== null) {
            $this->invoice($a);
            $application->refresh();

            return;
        }
        $zone = DB::table('organizations')->where('id', $orgId)->where('is_active', true)->value('timezone');
        abort_unless($zone, 403);
        $today = CarbonImmutable::now($zone)->toDateString();
        $event = AcademyCompetition::query()->forOrganization($orgId)->whereKey($a->competition_id)->lockForUpdate()->firstOrFail();
        abort_unless(in_array($event->status, ['published', 'registration_closed'], true), 409);
        $date = CarbonImmutable::parse($event->getRawOriginal('starts_at_utc'), 'UTC')->setTimezone($zone)->toDateString();
        $m = DB::table('academy_student_memberships')->where('organization_id', $orgId)
            ->where('student_id', $a->student_id)->where('currency', $a->currency)->where('status', 'active')
            ->where('starts_on', '<=', $today)->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today))
            ->lockForUpdate()->first();
        $key = 'competition:'.$a->id;
        if (! $m) {
            $this->audit->record(module: 'competitions', action: 'invoice_deferred', actor: $actor, subject: $a,
                newValues: ['student_id' => $a->student_id, 'fee_minor' => (int) $a->fee_minor], request: $request, organizationId: $orgId);

            return;
        }
        abort_if(DB::table('academy_invoices')->where('organization_id', $orgId)->where('billing_key', $key)->exists(), 409);
        $base = ['organization_id' => $orgId, 'created_at' => now(), 'updated_at' => now()];
        $id = DB::table('academy_invoices')->insertGetId($base + [
            'student_id' => $a->student_id, 'membership_id' => $m->id, 'invoice_number' => 'INV-'.Str::ulid(),
            'billing_key' => $key, 'period_start' => $date, 'period_end' => $date, 'issued_on' => $today,
            'due_on' => max($date, $today), 'currency' => $a->currency, 'total_minor' => (int) $a->fee_minor,
            'status' => 'issued', 'created_by' => $actor->id,
        ]);
        DB::table('academy_invoice_items')->insert($base + [
            'invoice_id' => $id, 'item_type' => 'competition', 'description' => 'Competition registration fee', 'amount_minor' => (int) $a->fee_minor,
        ]);
        $a->forceFill(['invoice_id' => $id])->saveOrFail();
        $application->refresh();
        $this->audit->record(module: 'competitions', action: 'invoice_issued', actor: $actor, subject: $a,
            newValues: ['invoice_id' => $id, 'student_id' => $a->student_id, 'fee_minor' => (int) $a->fee_minor, 'currency' => $a->currency],
            request: $request, organizationId: $orgId);
        $this->notify($a, 'invoice_issued');
    }

    private function invoice(Application $a): object
    {
        $i = DB::table('academy_invoices')->where('organization_id', $a->organization_id)->where('id', $a->invoice_id)
            ->where('student_id', $a->student_id)->where('billing_key', 'competition:'.$a->id)
            ->where('total_minor', $a->fee_minor)->where('currency', $a->currency)->lockForUpdate()->first();
        abort_unless($i, 409);
        $items = DB::table('academy_invoice_items')->where('organization_id', $a->organization_id)
            ->where('invoice_id', $i->id)->lockForUpdate()->get();
        abort_unless($items->count() === 1 && $items[0]->item_type === 'competition' && (int) $items[0]->amount_minor === (int) $a->fee_minor, 409);

        return $i;
    }

    public function requireClearance(Application $a): void
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        if ((int) $a->fee_minor === 0) {
            abort_unless($a->invoice_id === null, 409);

            return;
        }
        abort_unless($a->invoice_id && $a->currency === 'MYR' && (int) $a->fee_minor > 0, 409);
        $i = $this->invoice($a);
        abort_unless($i->status === 'paid', 409);
        $rows = DB::table('academy_payment_allocations')->where('organization_id', $i->organization_id)
            ->where('invoice_id', $i->id)->lockForUpdate()->get();
        $total = 0;
        $seen = [];
        foreach ($rows as $row) {
            $p = DB::table('academy_payments')->where('organization_id', $i->organization_id)
                ->where('id', $row->payment_id)->where('currency', $i->currency)->lockForUpdate()->first();
            abort_unless($p && (int) $p->amount_minor > 0 && (int) $row->amount_minor === (int) $p->amount_minor
                && ! isset($seen[$p->submission_id]) && trim((string) $p->bank_reference) !== '', 409);
            $seen[$p->submission_id] = true;
            $s = DB::table('academy_payment_submissions')->where('organization_id', $i->organization_id)
                ->where('id', $p->submission_id)->where('invoice_id', $i->id)->where('status', 'confirmed')
                ->where('currency', $i->currency)->where('actual_received_minor', $p->amount_minor)
                ->where('recipient_user_id', $p->confirmed_by)->where('reviewed_by', $p->confirmed_by)
                ->whereColumn('submitted_by', '<>', 'recipient_user_id')->lockForUpdate()->first();
            abort_unless($s && $s->reviewed_at_utc && DB::table('academy_payment_receipt_events')
                ->where('organization_id', $i->organization_id)->where('submission_id', $s->id)
                ->where('actor_id', $p->confirmed_by)->where('event_type', 'receipt_confirmed')
                ->where('new_status', 'confirmed')->where('actual_received_minor', $p->amount_minor)->exists(), 409);
            $total += (int) $row->amount_minor;
        }
        abort_unless($total === (int) $i->total_minor, 409, 'Confirmed receipts required.');
    }

    public function notify(
        Application $application,
        string $type
    ): void {
        abort_unless(DB::transactionLevel() > 0, 409);

        $org = (int) $application->organization_id;

        $a = Application::query()
            ->forOrganization($org)
            ->whereKey($application->id)
            ->lockForUpdate()
            ->firstOrFail();

        $message = match ($type) {
            'registration_submitted' => $a->status === 'pending'
                    ? 'Competition registration submitted.'
                    : null,

            'registration_approved' => $a->status === 'approved'
                    ? 'Competition registration approved.'
                    : null,

            'registration_rejected' => $a->status === 'rejected'
                    ? 'Competition registration declined.'
                    : null,

            'invoice_issued' => $a->status === 'approved' && $a->invoice_id
                    ? 'A competition invoice is available.'
                    : null,

            'result_recorded' => $a->status === 'approved'
                && DB::table('academy_competition_results')
                    ->where('organization_id', $org)
                    ->where('registration_id', $a->id)
                    ->where('competition_id', $a->competition_id)
                    ->where('division_id', $a->division_id)
                    ->where('student_id', $a->student_id)
                    ->exists()
                    ? 'A competition result is available.'
                    : null,

            default => null,
        };

        abort_unless($message !== null, 409);

        $roles = DB::table('organization_memberships as m')
            ->join(
                'organization_user_roles as ur',
                'ur.membership_id',
                '=',
                'm.id'
            )
            ->join('roles as r', 'r.id', '=', 'ur.role_id')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.organization_id', $org)
            ->where('m.is_active', true)
            ->where('u.is_active', true)
            ->where('u.must_change_password', false)
            ->where('r.guard_name', 'web');

        $ids = (clone $roles)
            ->where('r.name', 'owner')
            ->pluck('m.user_id');

        $parentActive = (clone $roles)
            ->where('m.user_id', $a->submitted_by)
            ->where('r.name', 'parent')
            ->exists();

        if ($parentActive) {
            $link = DB::table('guardians as g')
                ->join(
                    'guardian_student as gs',
                    'gs.guardian_id',
                    '=',
                    'g.id'
                )
                ->join('students as s', 's.id', '=', 'gs.student_id')
                ->where('g.organization_id', $org)
                ->where('gs.organization_id', $org)
                ->where('s.organization_id', $org)
                ->where('g.id', $a->guardian_id)
                ->where('g.user_id', $a->submitted_by)
                ->where('g.is_active', true)
                ->where('gs.student_id', $a->student_id)
                ->where('gs.portal_access_enabled', true)
                ->where('s.status', 'active')
                ->whereNull('s.deleted_at')
                ->lockForUpdate()
                ->first();

            if ($link) {
                $ids->push($a->submitted_by);
            }
        }

        foreach ($ids->unique() as $userId) {
            $identity = [
                'organization_id' => $org,
                'user_id' => $userId,
                'event_key' => "competition:$a->id:$type",
            ];

            if (! DB::table('academy_notifications')
                ->where($identity)->exists()) {
                DB::table('academy_notifications')->insert(
                    $identity + [
                        'module' => 'competitions',
                        'event_type' => $type,
                        'title' => 'Competition update',
                        'message' => $message,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]
                );
            }
        }
    }
}
