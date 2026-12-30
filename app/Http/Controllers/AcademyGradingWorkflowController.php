<?php

namespace App\Http\Controllers;

use App\Models\AcademyGradingApplication;
use App\Models\User;
use App\Services\AcademyGradingApplicationService;
use App\Services\AcademyGradingAuthorization;
use App\Services\AcademyGradingFinance;
use App\Services\AcademyGradingParentPortal;
use App\Services\AcademyGradingResultService;
use App\Services\AcademyGradingReviewerAssignment;
use App\Services\AcademyGradingReviewService;
use App\Services\OrganizationAuthorization;
use App\Services\OrganizationContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class AcademyGradingWorkflowController extends Controller
{
    public function __construct(
        private AcademyGradingAuthorization $authorization,
        private OrganizationAuthorization $permissions,
        private OrganizationContext $organizations,
        private AcademyGradingApplicationService $applications,
        private AcademyGradingReviewService $reviews,
        private AcademyGradingReviewerAssignment $assignments,
        private AcademyGradingResultService $results
    ) {}

    private function context(
        Request $request,
        array $roles,
        string $permission
    ): array {
        $parent = $roles === ['parent'];

        abort_unless(
            config(
                $parent
                    ? 'grading.parent_enabled'
                    : 'grading.workflow_enabled',
                false
            ),
            404
        );

        abort_unless(
            config('organization.authorization_enabled', false)
            && $request === app('request')
            && $request->hasSession()
            && ! $request->session()->exists(
                config('platform.session_key')
            )
            && $request->user() instanceof User,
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

        if (! $parent) {
            $this->authorization->context($request);
        }

        abort_unless(
            Schema::hasTable('academy_grading_applications')
            && Schema::hasTable('academy_grading_events')
            && Schema::hasTable('academy_grading_rules')
            && Schema::hasTable('academy_belt_promotions')
            && Schema::hasColumn(
                'academy_grading_applications',
                'assigned_coach_profile_id'
            ),
            503
        );

        if (! $request->isMethod('GET')) {
            $request->validate([
                'organization_id' => [
                    'required',
                    'integer',
                    'min:1',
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

    private function children(
        int $organizationId,
        int $actorId
    ) {
        return DB::table('students as s')
            ->join(
                'guardian_student as gs',
                'gs.student_id',
                '=',
                's.id'
            )
            ->join(
                'guardians as g',
                'g.id',
                '=',
                'gs.guardian_id'
            )
            ->where('s.organization_id', $organizationId)
            ->where('gs.organization_id', $organizationId)
            ->where('g.organization_id', $organizationId)
            ->where('g.user_id', $actorId)
            ->where('g.is_active', true)
            ->where('gs.portal_access_enabled', true)
            ->whereNull('s.deleted_at')
            ->where('s.status', 'active')
            ->select([
                's.id',
                's.name',
                's.belt_rank',
                's.dan',
                'g.id as guardian_id',
            ])
            ->get();
    }

    public function parentPortal(Request $request): View
    {
        [$actor, $organization, $role] = $this->context(
            $request,
            ['parent'],
            'grading.view'
        );

        $organizationId = (int) $organization->id;

        $children = $this->children(
            $organizationId,
            (int) $actor->id
        );

        $now = CarbonImmutable::now('UTC')
            ->format('Y-m-d H:i:s');

        $events = DB::table('academy_grading_events')
            ->where('organization_id', $organizationId)
            ->where('status', 'published')
            ->where('registration_closes_at_utc', '>', $now)
            ->where('starts_at_utc', '>', $now)
            ->orderBy('starts_at_utc')
            ->paginate(10, ['*'], 'events');

        $rules = DB::table('academy_grading_rules')
            ->where('organization_id', $organizationId)
            ->whereIn(
                'grading_event_id',
                $events->getCollection()->pluck('id')
            )
            ->get()
            ->groupBy('grading_event_id');

        $applications = DB::table(
            'academy_grading_applications as a'
        )->join(
            'academy_grading_events as e',
            'e.id',
            '=',
            'a.grading_event_id'
        )->join(
            'students as s',
            's.id',
            '=',
            'a.student_id'
        )
            ->where('a.organization_id', $organizationId)
            ->where('e.organization_id', $organizationId)
            ->where('s.organization_id', $organizationId)
            ->where('a.submitted_by', $actor->id)
            ->whereIn('a.student_id', $children->pluck('id'))
            ->whereIn('a.guardian_id', $children->pluck('guardian_id'))
            ->orderByDesc('a.id')
            ->paginate(20, [
                'a.id',
                'a.student_id',
                'a.grading_event_id',
                'a.status',
                'a.result',
                'a.to_belt_rank',
                'a.to_dan',
                'a.fee_minor',
                'a.currency',
                'a.invoice_id',
                's.name as student_name',
                'e.title as event_title',
            ], 'applications');

        $registered = DB::table('academy_grading_applications')
            ->where('organization_id', $organizationId)
            ->whereIn('student_id', $children->pluck('id'))
            ->whereIn(
                'grading_event_id',
                $events->getCollection()->pluck('id')
            )
            ->get(['student_id', 'grading_event_id'])
            ->map(
                fn ($item) => $item->student_id.':'.$item->grading_event_id
            );

        $portal = app(
            AcademyGradingParentPortal::class
        );

        $inbox = $portal->inbox(
            $request,
            $organizationId
        );

        $canPay = $this->permissions->allows(
            $actor,
            $request->session(),
            'payments.submit'
        );

        $parentPromotions = DB::table(
            'academy_belt_promotions'
        )
            ->where('organization_id', $organizationId)
            ->whereIn(
                'grading_application_id',
                $applications->getCollection()->pluck('id')
            )
            ->pluck('grading_application_id');

        $payments = [];

        if ($canPay) {
            foreach ($applications as $application) {
                if ($application->status !== 'approved') {
                    continue;
                }

                $payments[$application->id] =
                    $this->paymentInformation(
                        $organizationId,
                        (int) $actor->id,
                        $application
                    );
            }
        }

        $canApply = $this->permissions->allows(
            $actor,
            $request->session(),
            'grading.apply'
        );

        return view('academy.grading.workflow', [
            'role' => $role,
            'organization' => $organization,
            'children' => $children,
            'events' => $events,
            'rules' => $rules,
            'applications' => $applications,
            'registered' => $registered,
            'canApply' => $canApply,
            'coaches' => collect(),
            'promotions' => $parentPromotions,
            'payments' => $payments,
            'canPay' => $canPay,
            'inbox' => $inbox,
            'canReview' => false,
            'canRecord' => false,
            'canManage' => false,
        ]);
    }

    public function staff(Request $request): View
    {
        [$actor, $organization, $role] = $this->context(
            $request,
            ['owner', 'coach'],
            'grading.view'
        );

        $organizationId = (int) $organization->id;

        $query = DB::table(
            'academy_grading_applications as a'
        )->join(
            'academy_grading_events as e',
            'e.id',
            '=',
            'a.grading_event_id'
        )->join(
            'students as s',
            's.id',
            '=',
            'a.student_id'
        )
            ->where('a.organization_id', $organizationId)
            ->where('e.organization_id', $organizationId)
            ->where('s.organization_id', $organizationId)
            ->whereNull('s.deleted_at');

        if ($role === 'coach') {
            $profile = DB::table('academy_coach_profiles')
                ->where('organization_id', $organizationId)
                ->where('user_id', $actor->id)
                ->where('is_active', true)
                ->first();

            abort_unless($profile, 403);

            $query->where(
                'a.assigned_coach_profile_id',
                $profile->id
            )->where('a.submitted_by', '!=', $actor->id)
                ->where(function ($q) use ($actor) {
                    $q->whereNull('s.user_id')
                        ->orWhere('s.user_id', '!=', $actor->id);
                })
                ->whereNotExists(function ($q) use (
                    $actor,
                    $organizationId
                ) {
                    $q->selectRaw('1')
                        ->from('guardians as g')
                        ->join(
                            'guardian_student as gs',
                            'gs.guardian_id',
                            '=',
                            'g.id'
                        )
                        ->where('g.organization_id', $organizationId)
                        ->where('gs.organization_id', $organizationId)
                        ->where('g.user_id', $actor->id)
                        ->whereColumn('gs.student_id', 'a.student_id');
                });
        }

        $reviewFilters = $request->validate([
            'event_id' => [
                'nullable',
                'integer',
                'min:1',
            ],
            'student_search' => [
                'nullable',
                'string',
                'max:100',
            ],
            'application_status' => [
                'nullable',
                'string',
                'in:pending,approved,rejected',
            ],
        ]);

        $selectedEvent = null;

        if (! empty($reviewFilters['event_id'])) {
            $eventId = (int) $reviewFilters['event_id'];

            if ($role === 'owner') {
                $selectedEvent = DB::table('academy_grading_events')
                    ->where('organization_id', $organizationId)
                    ->where('id', $eventId)
                    ->first(['id', 'title', 'starts_at_utc']);
            } else {
                $selectedEvent = (clone $query)
                    ->where('e.id', $eventId)
                    ->first([
                        'e.id',
                        'e.title',
                        'e.starts_at_utc',
                    ]);
            }

            abort_unless($selectedEvent, 404);

            $query->where('a.grading_event_id', $eventId);
        }

        $studentSearch = trim(
            $reviewFilters['student_search'] ?? ''
        );

        if ($studentSearch !== '') {
            $escaped = str_replace(
                ['!', '%', '_'],
                ['!!', '!%', '!_'],
                $studentSearch
            );

            $query->whereRaw(
                "s.name LIKE ? ESCAPE '!'",
                ['%'.$escaped.'%']
            );
        }

        $reviewSummary = (clone $query)
            ->selectRaw('a.status, COUNT(*) as aggregate')
            ->groupBy('a.status')
            ->pluck('aggregate', 'status');

        if (! empty($reviewFilters['application_status'])) {
            $query->where(
                'a.status',
                $reviewFilters['application_status']
            );
        }

        $columns = [
            'a.id',
            'a.student_id',
            'a.status',
            'a.result',
            'a.from_belt_rank',
            'a.from_dan',
            'a.to_belt_rank',
            'a.to_dan',
            'a.attendance_count',
            'a.assigned_coach_profile_id',
            's.name as student_name',
            'e.title as event_title',
            'e.starts_at_utc',
        ];

        if ($role === 'owner') {
            $columns[] = 'a.fee_minor';
            $columns[] = 'a.currency';
            $columns[] = 'a.invoice_id';
        }

        $applications = $query
            ->orderByDesc('a.id')
            ->paginate(20, $columns)
            ->appends($reviewFilters);

        $coaches = collect();

        if ($role === 'owner') {
            $coaches = DB::table('academy_coach_profiles as p')
                ->join('users as u', 'u.id', '=', 'p.user_id')
                ->where('p.organization_id', $organizationId)
                ->where('p.is_active', true)
                ->where('u.is_active', true)
                ->where('u.must_change_password', false)
                ->orderBy('u.name')
                ->get([
                    'p.id',
                    'u.name',
                ]);
        }

        $promotions = DB::table('academy_belt_promotions')
            ->where('organization_id', $organizationId)
            ->whereIn(
                'grading_application_id',
                $applications->getCollection()->pluck('id')
            )
            ->pluck('grading_application_id');

        return view('academy.grading.workflow', [
            'role' => $role,
            'organization' => $organization,
            'reviewFilters' => $reviewFilters,
            'reviewSummary' => $reviewSummary,
            'selectedEvent' => $selectedEvent,
            'applications' => $applications,
            'coaches' => $coaches,
            'promotions' => $promotions,
            'canReview' => $this->permissions->allows(
                $actor,
                $request->session(),
                'grading.approve'
            ),
            'canRecord' => $this->permissions->allows(
                $actor,
                $request->session(),
                'grading.record-results'
            ),
            'canManage' => $role === 'owner'
                && $this->permissions->allows(
                    $actor,
                    $request->session(),
                    'grading.manage'
                ),
        ]);
    }

    public function apply(
        Request $request
    ): RedirectResponse {
        [, $organization] = $this->context(
            $request,
            ['parent'],
            'grading.apply'
        );

        $data = $request->validate([
            'student_id' => ['required', 'integer', 'min:1'],
            'event_id' => ['required', 'integer', 'min:1'],
            'rule_id' => ['required', 'integer', 'min:1'],
        ]);

        $this->applications->submitByParent(
            $request,
            (int) $organization->id,
            (int) $data['event_id'],
            (int) $data['rule_id'],
            (int) $data['student_id']
        );

        return redirect()
            ->route('academy.grading.parent')
            ->with('workflow_status', 'submitted');
    }

    public function assign(
        Request $request,
        int $application
    ): RedirectResponse {
        [, $organization] = $this->context(
            $request,
            ['owner'],
            'grading.manage'
        );

        $data = $request->validate([
            'coach_profile_id' => [
                'nullable',
                'integer',
                'min:1',
            ],
        ]);

        abort_unless(
            $request->exists('coach_profile_id'),
            422
        );

        $this->assignments->assign(
            $request,
            (int) $organization->id,
            $application,
            isset($data['coach_profile_id'])
                ? (int) $data['coach_profile_id']
                : null
        );

        return redirect()
            ->route('academy.grading.review')
            ->with('workflow_status', 'assigned');
    }

    public function review(
        Request $request,
        int $application
    ): RedirectResponse {
        [, $organization] = $this->context(
            $request,
            ['owner', 'coach'],
            'grading.approve'
        );

        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $this->reviews->review(
            $request,
            (int) $organization->id,
            $application,
            $data['decision'],
            $data['reason'] ?? null
        );

        return redirect()
            ->route('academy.grading.review')
            ->with('workflow_status', 'reviewed');
    }

    public function record(
        Request $request,
        int $application
    ): RedirectResponse {
        [, $organization] = $this->context(
            $request,
            ['owner', 'coach'],
            'grading.record-results'
        );

        $data = $request->validate([
            'result' => ['required', 'in:passed,failed,absent'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->results->record(
            $request,
            (int) $organization->id,
            $application,
            $data['result'],
            $data['notes'] ?? null
        );

        return redirect()
            ->route('academy.grading.review')
            ->with('workflow_status', 'recorded');
    }

    public function promote(
        Request $request,
        int $application
    ): RedirectResponse {
        [, $organization] = $this->context(
            $request,
            ['owner'],
            'grading.manage'
        );

        $request->validate([
            'confirm' => ['required', 'accepted'],
        ]);

        $this->results->promote(
            $request,
            (int) $organization->id,
            $application
        );

        return redirect()
            ->route('academy.grading.review')
            ->with('workflow_status', 'promoted');
    }

    private function paymentInformation(
        int $organizationId,
        int $actorId,
        object $application
    ): array {
        $fee = (int) $application->fee_minor;

        $data = [
            'status' => 'awaiting_invoice',
            'remaining' => $fee,
            'authorization_id' => null,
            'can_submit' => false,
        ];

        if ($fee === 0 && $application->invoice_id === null) {
            $data['status'] = 'free';

            return $data;
        }

        if (! $application->invoice_id || $fee <= 0) {
            return $data;
        }

        $invoice = DB::table('academy_invoices')
            ->where('organization_id', $organizationId)
            ->where('id', $application->invoice_id)
            ->where('student_id', $application->student_id)
            ->where('billing_key', 'grading:'.$application->id)
            ->where('currency', $application->currency)
            ->where('total_minor', $fee)
            ->first();

        if (! $invoice) {
            $data['status'] = 'unavailable';

            return $data;
        }

        $received = (int) DB::table(
            'academy_payment_allocations as a'
        )->join(
            'academy_payments as p',
            function ($join) {
                $join->on('p.id', '=', 'a.payment_id')
                    ->on(
                        'p.organization_id',
                        '=',
                        'a.organization_id'
                    );
            }
        )->join(
            'academy_payment_submissions as s',
            function ($join) {
                $join->on('s.id', '=', 'p.submission_id')
                    ->on(
                        's.organization_id',
                        '=',
                        'p.organization_id'
                    )
                    ->on('s.invoice_id', '=', 'a.invoice_id');
            }
        )
            ->where('a.organization_id', $organizationId)
            ->where('a.invoice_id', $invoice->id)
            ->where('s.status', 'confirmed')
            ->where('p.currency', $invoice->currency)
            ->where('s.currency', $invoice->currency)
            ->whereColumn('s.reviewed_by', 'p.confirmed_by')
            ->whereColumn('s.recipient_user_id', 'p.confirmed_by')
            ->whereColumn('s.actual_received_minor', 'p.amount_minor')
            ->whereColumn('a.amount_minor', 'p.amount_minor')
            ->sum('a.amount_minor');

        $data['remaining'] = max(0, $fee - $received);

        if ($invoice->status === 'paid') {
            try {
                DB::transaction(function () use (
                    $organizationId,
                    $application
                ) {
                    $fresh = AcademyGradingApplication::query()
                        ->forOrganization($organizationId)
                        ->whereKey($application->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    app(
                        AcademyGradingFinance::class
                    )->requireClearance($fresh);
                });

                $data['status'] = 'paid';
            } catch (
                HttpExceptionInterface $exception
            ) {
                if ($exception->getStatusCode() !== 409) {
                    throw $exception;
                }

                $data['status'] = 'unavailable';
            }

            return $data;
        }

        if (
            ! in_array(
                $invoice->status,
                ['issued', 'partial'],
                true
            )
            || $data['remaining'] <= 0
        ) {
            $data['status'] = 'unavailable';

            return $data;
        }

        $pending = DB::table('academy_payment_submissions')
            ->where('organization_id', $organizationId)
            ->where('invoice_id', $invoice->id)
            ->where('status', 'pending')
            ->exists();

        if ($pending) {
            $data['status'] = 'pending';

            return $data;
        }

        $latest = DB::table('academy_payment_submissions')
            ->where('organization_id', $organizationId)
            ->where('invoice_id', $invoice->id)
            ->where('submitted_by', $actorId)
            ->orderByDesc('id')
            ->first();

        $correction = null;

        if ($latest && $latest->status === 'disputed') {
            $data['status'] = 'disputed';

            $data['issue_code'] = $latest->issue_code;

            $hasReplacement = DB::table(
                'academy_payment_submissions'
            )
                ->where('organization_id', $organizationId)
                ->where('invoice_id', $invoice->id)
                ->where('previous_submission_id', $latest->id)
                ->exists();

            if (
                $hasReplacement
                || $latest->actual_received_minor === null
                || (int) $latest->actual_received_minor !== 0
                || ! in_array(
                    $latest->issue_code,
                    ['wrong_proof', 'not_received'],
                    true
                )
            ) {
                return $data;
            }

            $correction = $latest;
        }

        $grant = DB::table('academy_payment_authorizations as a')
            ->join(
                'receiving_bank_accounts as b',
                'b.id',
                '=',
                'a.receiving_bank_account_id'
            )
            ->where('a.organization_id', $organizationId)
            ->where('b.organization_id', $organizationId)
            ->where('a.invoice_id', $invoice->id)
            ->where('a.payer_user_id', $actorId)
            ->where('a.is_active', true)
            ->whereNull('a.revoked_at_utc')
            ->where('a.expires_at_utc', '>', now('UTC'))
            ->where('b.is_active', true)
            ->whereNull('b.recipient_user_id')
            ->when(
                $correction !== null,
                function ($query) use ($correction) {
                    $query->where(
                        'a.recipient_user_id',
                        $correction->recipient_user_id
                    )->where(
                        'a.receiving_bank_account_id',
                        $correction->receiving_bank_account_id
                    );
                }
            )
            ->orderByDesc('a.id')
            ->select('a.id')
            ->first();

        if (! $grant) {
            $data['status'] = 'awaiting_authorization';

            return $data;
        }

        if ($correction !== null) {
            $data['status'] = 'disputed';

            $data['correction'] = [
                'id' => (int) $correction->id,
                'issue_code' => $correction->issue_code,
                'amount_minor' => (int) $correction->amount_minor,
                'transferred_on' => substr(
                    (string) $correction->transferred_on,
                    0,
                    10
                ),
                'reference' => $correction->transfer_reference,
            ];

            $data['authorization_id'] = (int) $grant->id;

            return $data;
        }

        $data['status'] = $received > 0
            ? 'partial'
            : 'unpaid';

        $data['authorization_id'] = (int) $grant->id;
        $data['can_submit'] = true;

        return $data;
    }

    public function submitPayment(
        Request $request,
        int $application
    ): RedirectResponse {
        [, $organization] = $this->context(
            $request,
            ['parent'],
            'payments.submit'
        );

        $data = $request->validate([
            'authorization_id' => ['required', 'integer', 'min:1'],
            'amount' => [
                'required',
                'string',
                'regex:/\A[0-9]{1,6}(?:\.[0-9]{1,2})?\z/',
            ],
            'transferred_on' => [
                'required',
                'date_format:Y-m-d',
            ],
            'reference' => [
                'required',
                'string',
                'max:120',
            ],
            'proof' => [
                'required',
                'file',
                'mimes:jpg,jpeg,png,pdf',
                'max:10240',
            ],
        ]);

        $parts = explode('.', $data['amount'], 2);

        $minor = (int) $parts[0] * 100
            + (int) str_pad(
                $parts[1] ?? '',
                2,
                '0'
            );

        if ($minor <= 0 || $minor > 99999999) {
            throw ValidationException::withMessages([
                'amount' => 'Invalid transfer amount.',
            ]);
        }

        try {
            app(
                AcademyGradingParentPortal::class
            )->submit(
                $request,
                (int) $organization->id,
                $application,
                (int) $data['authorization_id'],
                $minor,
                $data['transferred_on'],
                $data['reference'],
                $request->file('proof')
            );
        } catch (\DomainException $exception) {
            throw ValidationException::withMessages([
                'proof' => 'Unable to submit this payment. Check the payment details and existing submissions.',
            ]);
        }

        return redirect()
            ->route('academy.grading.parent')
            ->with('workflow_status', 'payment_submitted');
    }

    public function readNotice(
        Request $request,
        int $notification
    ): RedirectResponse {
        [, $organization] = $this->context(
            $request,
            ['parent'],
            'grading.view'
        );

        app(
            AcademyGradingParentPortal::class
        )->markRead(
            $request,
            (int) $organization->id,
            $notification
        );

        return redirect()
            ->route('academy.grading.parent')
            ->with('workflow_status', 'notice_read');
    }
}
