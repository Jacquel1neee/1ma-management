<?php

namespace App\Services;

use App\Models\AcademyCompetition;
use App\Models\AcademyCompetitionDivision;
use App\Models\AcademyCompetitionTeam;
use App\Models\AcademyCompetitionTeamMember;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class AcademyCompetitionTeamFinance
{
    private const TABLE = 'academy_competition_team_charges';

    public function __construct(
        private AcademyCompetitionTeamFeeCalculator $calculator,
        private AcademyFinanceAuthorization $finance,
        private AcademyGradingGuardianAccess $guardians,
        private AuditLogService $audit
    ) {}

    private function enabled(): void
    {
        abort_unless(
            config('competitions.teams_enabled', false)
            && config('competitions.registration_enabled', false)
            && config('competitions.team_finance_enabled', false),
            404
        );
    }

    private function roster(
        int $org,
        int $teamId
    ): array {
        abort_unless(DB::transactionLevel() > 0, 409);

        $team = AcademyCompetitionTeam::query()
            ->where('organization_id', $org)
            ->whereKey($teamId)
            ->lockForUpdate()
            ->firstOrFail();

        abort_unless(
            $team->status === 'locked'
            && $team->locked_by
            && $team->locked_at_utc,
            409
        );

        $competition = AcademyCompetition::query()
            ->where('organization_id', $org)
            ->whereKey($team->competition_id)
            ->lockForUpdate()
            ->firstOrFail();

        $division = AcademyCompetitionDivision::query()
            ->where('organization_id', $org)
            ->where('competition_id', $competition->id)
            ->whereKey($team->division_id)
            ->lockForUpdate()
            ->firstOrFail();

        abort_unless(
            in_array($competition->status, [
                'published',
                'registration_closed',
            ], true)
            && in_array($division->discipline, [
                'team_sparring',
                'team_pattern',
            ], true)
            && $division->currency === 'MYR',
            409
        );

        $members = AcademyCompetitionTeamMember::query()
            ->where('organization_id', $org)
            ->where('team_id', $teamId)
            ->where('division_id', $division->id)
            ->orderBy('student_id')
            ->lockForUpdate()
            ->get();

        abort_unless(
            $members->count() >= $team->minimum_members
            && $members->count() <= $team->maximum_members,
            409
        );

        foreach ($members as $member) {
            abort_unless(
                $member->status === 'confirmed'
                && $member->confirmed_by
                && $member->confirmed_at_utc,
                409
            );
        }

        return [$team, $competition, $division, $members];
    }

    private function allocation(
        $division,
        $members,
        ?int $singlePayerStudentId
    ): array {
        $mode = $division->team_fee_mode;

        if ($mode === null && (int) $division->fee_minor === 0) {
            $mode = 'free';
        }

        abort_unless(is_string($mode), 409);

        return $this->calculator->calculate(
            $mode,
            (int) $division->fee_minor,
            $members->pluck('student_id')
                ->map(fn ($id) => (int) $id)
                ->all(),
            $singlePayerStudentId
        );
    }

    public function issue(
        Request $request,
        int $org,
        int $teamId,
        ?int $singlePayerStudentId = null
    ): array {
        $this->enabled();

        return $this->finance->write(
            $request,
            $org,
            function ($organization, $actor) use (
                $request,
                $org,
                $teamId,
                $singlePayerStudentId
            ) {
                $this->enabled();

                abort_unless(
                    (int) $organization->id === $org
                    && app(OrganizationAuthorization::class)->allows(
                        $actor,
                        $request->session(),
                        'competitions.manage'
                    ),
                    403
                );

                [$team, $competition, $division, $members] =
                    $this->roster($org, $teamId);

                $allocations = $this->allocation(
                    $division,
                    $members,
                    $singlePayerStudentId
                );

                $existing = DB::table(self::TABLE)
                    ->where('organization_id', $org)
                    ->where('team_id', $teamId)
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('student_id');

                if ($existing->isNotEmpty()) {
                    abort_unless(
                        $existing->count() === count($allocations),
                        409
                    );

                    foreach ($allocations as $studentId => $amount) {
                        $charge = $existing->get($studentId);

                        $member = $members->firstWhere(
                            'student_id',
                            $studentId
                        );

                        abort_unless(
                            $charge
                            && $member
                            && (int) $charge->team_member_id === (int) $member->id
                            && (int) $charge->payer_user_id === (int) $member->confirmed_by
                            && (int) $charge->fee_minor === $amount
                            && $charge->fee_mode === $division->team_fee_mode,
                            409
                        );

                        $this->verifyInvoice($charge);
                    }

                    return $existing->pluck('invoice_id')->all();
                }

                if ($allocations === []) {
                    return [];
                }

                $today = CarbonImmutable::now(
                    $organization->timezone
                )->toDateString();

                $competitionDate = CarbonImmutable::parse(
                    $competition->starts_at_utc,
                    'UTC'
                )->setTimezone(
                    $competition->timezone
                )->toDateString();

                $invoiceIds = [];

                foreach ($allocations as $studentId => $amount) {
                    $member = $members->firstWhere(
                        'student_id',
                        $studentId
                    );

                    abort_unless($member, 409);

                    $payer = User::query()
                        ->whereKey($member->confirmed_by)
                        ->lockForUpdate()
                        ->firstOrFail();

                    abort_unless(
                        ! $payer->isDeveloper()
                        && (int) $payer->id !== (int) $actor->id,
                        403
                    );

                    $this->guardians->requireLinkedStudent(
                        $payer,
                        $org,
                        $studentId
                    );

                    $membership = DB::table('academy_student_memberships')
                        ->where('organization_id', $org)
                        ->where('student_id', $studentId)
                        ->where('currency', 'MYR')
                        ->where('status', 'active')
                        ->where('starts_on', '<=', $today)
                        ->where(fn ($q) => $q
                            ->whereNull('ends_on')
                            ->orWhere('ends_on', '>=', $today))
                        ->lockForUpdate()
                        ->get();

                    abort_unless(
                        $membership->count() === 1,
                        409,
                        'A unique active membership is required.'
                    );

                    $key = 'team-fee:'.$teamId.':'.$studentId;

                    abort_if(
                        DB::table('academy_invoices')
                            ->where('organization_id', $org)
                            ->where('billing_key', $key)
                            ->exists(),
                        409
                    );

                    $base = [
                        'organization_id' => $org,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];

                    $invoiceId = DB::table('academy_invoices')
                        ->insertGetId($base + [
                            'student_id' => $studentId,
                            'membership_id' => $membership->first()->id,
                            'invoice_number' => 'INV-'.Str::ulid(),
                            'billing_key' => $key,
                            'period_start' => $competitionDate,
                            'period_end' => $competitionDate,
                            'issued_on' => $today,
                            'due_on' => max($today, $competitionDate),
                            'currency' => 'MYR',
                            'total_minor' => $amount,
                            'status' => 'issued',
                            'created_by' => $actor->id,
                        ]);

                    DB::table('academy_invoice_items')->insert(
                        $base + [
                            'invoice_id' => $invoiceId,
                            'item_type' => 'competition_team',
                            'description' => 'Team competition entry fee',
                            'amount_minor' => $amount,
                        ]
                    );

                    DB::table(self::TABLE)->insert(
                        $base + [
                            'team_id' => $teamId,
                            'team_member_id' => $member->id,
                            'student_id' => $studentId,
                            'invoice_id' => $invoiceId,
                            'payer_user_id' => $payer->id,
                            'fee_mode' => $division->team_fee_mode,
                            'fee_minor' => $amount,
                            'currency' => 'MYR',
                            'created_by' => $actor->id,
                        ]
                    );

                    $this->audit->record(
                        module: 'competitions',
                        action: 'team_invoice_issued',
                        actor: $actor,
                        subject: $team,
                        newValues: [
                            'team_id' => $teamId,
                            'student_id' => $studentId,
                            'invoice_id' => $invoiceId,
                            'fee_minor' => $amount,
                            'currency' => 'MYR',
                            'fee_mode' => $division->team_fee_mode,
                        ],
                        request: $request,
                        organizationId: $org
                    );

                    DB::table('academy_notifications')->insert(
                        $base + [
                            'user_id' => $payer->id,
                            'event_key' => 'team-fee:'.$invoiceId.':issued',
                            'module' => 'competitions',
                            'event_type' => 'team_invoice_issued',
                            'title' => 'Competition payment',
                            'message' => 'A team competition invoice is available.',
                        ]
                    );

                    $invoiceIds[] = $invoiceId;
                }

                return $invoiceIds;
            }
        );
    }

    private function verifyInvoice(object $charge): object
    {
        abort_unless(
            (int) $charge->fee_minor > 0
            && $charge->currency === 'MYR',
            409
        );

        $invoice = DB::table('academy_invoices')
            ->where('organization_id', $charge->organization_id)
            ->where('id', $charge->invoice_id)
            ->where('student_id', $charge->student_id)
            ->where('currency', $charge->currency)
            ->where('total_minor', $charge->fee_minor)
            ->where(
                'billing_key',
                'team-fee:'.$charge->team_id.':'.$charge->student_id
            )
            ->lockForUpdate()
            ->first();

        abort_unless($invoice, 409);

        $items = DB::table('academy_invoice_items')
            ->where('organization_id', $charge->organization_id)
            ->where('invoice_id', $invoice->id)
            ->lockForUpdate()
            ->get();

        abort_unless(
            $items->count() === 1
            && $items->first()->item_type === 'competition_team'
            && (int) $items->first()->amount_minor
                === (int) $charge->fee_minor,
            409
        );

        return $invoice;
    }

    public function checkInvoice(
        int $org,
        int $invoiceId,
        User $payer,
        bool $useSession
    ): void {
        $invoice = DB::table('academy_invoices')
            ->where('organization_id', $org)
            ->where('id', $invoiceId)
            ->first();

        abort_unless($invoice, 403);

        $tagged = str_starts_with(
            strtolower((string) $invoice->billing_key),
            'team-fee:'
        );

        $linked = Schema::hasTable(self::TABLE)
            && DB::table(self::TABLE)
                ->where('organization_id', $org)
                ->where('invoice_id', $invoiceId)
                ->exists();

        $hasItem = DB::table('academy_invoice_items')
            ->where('organization_id', $org)
            ->where('invoice_id', $invoiceId)
            ->where('item_type', 'competition_team')
            ->exists();

        if (! $tagged && ! $linked && ! $hasItem) {
            return;
        }

        abort_unless($tagged && $linked && $hasItem, 403);

        $this->enabled();

        DB::transaction(function () use (
            $org,
            $invoiceId,
            $payer,
            $useSession
        ) {
            $charge = DB::table(self::TABLE)
                ->where('organization_id', $org)
                ->where('invoice_id', $invoiceId)
                ->where('payer_user_id', $payer->id)
                ->lockForUpdate()
                ->first();

            abort_unless($charge, 403);

            $this->verifyInvoice($charge);

            if ($useSession) {
                $request = app('request');

                $permissions = app(OrganizationAuthorization::class);

                abort_unless(
                    $request->hasSession()
                    && $request->user()?->getKey() === $payer->getKey()
                    && ! $request->session()->exists(
                        config('platform.session_key')
                    )
                    && $request->attributes->get('organization_id') === $org
                    && $request->attributes->get('active_role') === 'parent'
                    && $permissions->role(
                        $payer,
                        $request->session()
                    ) === 'parent'
                    && $permissions->allows(
                        $payer,
                        $request->session(),
                        'payments.submit'
                    )
                    && (int) app(OrganizationContext::class)
                        ->resolve($payer, $request->session())
                        ?->organization_id === $org,
                    403
                );
            }

            abort_unless(
                ! $payer->isDeveloper()
                && $payer->is_active
                && ! $payer->must_change_password,
                403
            );

            $this->guardians->requireLinkedStudent(
                $payer,
                $org,
                (int) $charge->student_id
            );

            $member = DB::table('academy_competition_team_members')
                ->where('organization_id', $org)
                ->where('team_id', $charge->team_id)
                ->where('id', $charge->team_member_id)
                ->where('student_id', $charge->student_id)
                ->where('confirmed_by', $payer->id)
                ->where('status', 'confirmed')
                ->lockForUpdate()
                ->first();

            abort_unless($member, 403);

            $team = DB::table('academy_competition_teams')
                ->where('organization_id', $org)
                ->where('id', $charge->team_id)
                ->where('status', 'locked')
                ->lockForUpdate()
                ->first();

            abort_unless($team, 403);
        });
    }

    public function requireClearance(
        int $org,
        int $teamId
    ): void {
        abort_unless(DB::transactionLevel() > 0, 409);

        [$team, $event, $division, $members] =
            $this->roster($org, $teamId);

        $charges = DB::table(self::TABLE)
            ->where('organization_id', $org)
            ->where('team_id', $teamId)
            ->lockForUpdate()
            ->get()
            ->keyBy('student_id');

        if ((int) $division->fee_minor === 0) {
            abort_unless(
                $charges->isEmpty()
                && in_array($division->team_fee_mode, [null, 'free'], true),
                409
            );

            return;
        }

        abort_unless(
            config('competitions.team_finance_enabled', false)
            && $charges->isNotEmpty(),
            409
        );

        $single = $division->team_fee_mode === 'team_single'
            ? (int) $charges->first()->student_id
            : null;

        $allocations = $this->allocation(
            $division,
            $members,
            $single
        );

        abort_unless(count($allocations) === $charges->count(), 409);

        foreach ($allocations as $studentId => $amount) {
            $charge = $charges->get($studentId);
            $member = $members->firstWhere('student_id', $studentId);

            abort_unless(
                $charge
                && $member
                && (int) $charge->team_member_id === (int) $member->id
                && (int) $charge->payer_user_id === (int) $member->confirmed_by
                && $charge->fee_mode === $division->team_fee_mode
                && (int) $charge->fee_minor === $amount,
                409
            );

            $invoice = $this->verifyInvoice($charge);

            $this->verifyConfirmedReceipts($invoice);
        }
    }

    private function verifyConfirmedReceipts(object $i): void
    {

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
}
