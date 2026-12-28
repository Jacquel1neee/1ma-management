<?php

namespace App\Http\Controllers;

use App\Services\AcademyFinanceAuthorization;
use App\Services\AcademyMembershipBillingService;
use App\Services\AcademyMembershipLifecycleService;
use App\Services\AuditLogService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class AcademyMembershipController extends Controller
{
    public function __construct(
        private AcademyFinanceAuthorization $authorization,
        private AcademyMembershipLifecycleService $memberships,
        private AcademyMembershipBillingService $billing,
        private AuditLogService $audit
    ) {}

    private function scoped(string $table, int $organizationId)
    {
        return DB::table($table)
            ->where('organization_id', $organizationId);
    }

    public function index(Request $request)
    {
        [$actor, $organizationId] =
            $this->authorization->context($request);

        $academy = DB::table('organizations')
            ->where('id', $organizationId)
            ->firstOrFail();

        $today = CarbonImmutable::now($academy->timezone)
            ->toDateString();

        $plans = $this->scoped(
            'academy_membership_plans',
            $organizationId
        )->orderByDesc('id')->get();

        $students = $this->scoped(
            'students',
            $organizationId
        )->whereNull('deleted_at')
            ->where('status', 'active')
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('academy_student_memberships as existing')
                    ->whereColumn(
                        'existing.student_id',
                        'students.id'
                    )->whereColumn(
                        'existing.organization_id',
                        'students.organization_id'
                    );
            })->orderBy('name')->get([
                'id',
                'name',
                'student_code',
            ]);

        $memberships = DB::table(
            'academy_student_memberships as memberships'
        )->join('students', function ($join) {
            $join->on(
                'students.id',
                '=',
                'memberships.student_id'
            )->on(
                'students.organization_id',
                '=',
                'memberships.organization_id'
            );
        })->where(
            'memberships.organization_id',
            $organizationId
        )->select([
            'memberships.*',
            'students.name as student_name',
            'students.student_code',
        ])->orderByDesc('memberships.id')
            ->paginate(25, ['*'], 'memberships_page')
            ->withQueryString();

        $balances = [];

        foreach ($memberships as $membership) {
            $balances[$membership->id] =
                $this->memberships->balances(
                    $organizationId,
                    (int) $membership->student_id,
                    $today
                );
        }

        $invoices = $this->scoped(
            'academy_invoices',
            $organizationId
        )->orderByDesc('id')
            ->paginate(25, ['*'], 'invoices_page')
            ->withQueryString();

        return response()->view(
            'academy.memberships',
            compact(
                'academy',
                'today',
                'plans',
                'students',
                'memberships',
                'balances',
                'invoices'
            )
        )->header('Cache-Control', 'private, no-store');
    }

    private function snapshot(
        string $table,
        int $organizationId,
        int $id
    ): array {
        $record = $this->scoped($table, $organizationId)
            ->where('id', $id)
            ->first();

        abort_unless($record, 404);

        return (array) $record;
    }

    private function record(
        Request $request,
        $actor,
        int $organizationId,
        string $action,
        array $old,
        array $new
    ): void {
        $this->audit->record(
            module: 'membership_finance',
            action: $action,
            actor: $actor,
            oldValues: $old,
            newValues: $new,
            request: $request,
            organizationId: $organizationId
        );
    }

    public function change(Request $request)
    {
        $this->authorization->context($request);

        $data = $request->validate([
            'organization_id' => ['required', 'integer', 'min:1'],
            'operation' => [
                'required',
                'in:create_plan,disable_plan,enroll,pause,resume,issue',
            ],
            'plan_id' => [
                'required_if:operation,disable_plan,enroll',
                'nullable', 'integer', 'min:1',
            ],
            'student_id' => [
                'required_if:operation,enroll',
                'nullable', 'integer', 'min:1',
            ],
            'membership_id' => [
                'required_if:operation,pause,resume,issue',
                'nullable', 'integer', 'min:1',
            ],
            'name' => [
                'required_if:operation,create_plan',
                'nullable', 'string', 'max:120',
            ],
            'billing_mode' => [
                'required_if:operation,create_plan',
                'nullable', 'in:calendar,rolling',
            ],
            'monthly_fee' => [
                'required_if:operation,create_plan',
                'nullable',
                'regex:/\A[0-9]{1,6}(?:\.[0-9]{1,2})?\z/',
            ],
            'registration_fee' => [
                'required_if:operation,create_plan',
                'nullable',
                'regex:/\A[0-9]{1,6}(?:\.[0-9]{1,2})?\z/',
            ],
            'due_days' => [
                'required_if:operation,enroll,resume,issue',
                'nullable', 'integer', 'min:0', 'max:90',
            ],
            'expected_cursor' => [
                'required_if:operation,issue',
                'nullable', 'date_format:Y-m-d',
            ],
        ]);

        try {
            $this->authorization->write(
                $request,
                (int) $data['organization_id'],
                function ($academy, $actor) use ($request, $data) {
                    $org = (int) $academy->id;
                    $actorId = (int) $actor->id;

                    $today = CarbonImmutable::now(
                        $academy->timezone
                    )->toDateString();

                    $operation = $data['operation'];
                    $old = [];
                    $new = [];

                    if ($operation === 'create_plan') {
                        $id = $this->memberships->createPlan(
                            $org,
                            $actorId,
                            $data['name'],
                            $data['billing_mode'],
                            $data['monthly_fee'],
                            $data['registration_fee']
                        );

                        $new = $this->snapshot(
                            'academy_membership_plans',
                            $org,
                            $id
                        );

                        $new['plan_id'] = $id;
                        $action = 'plan_created';
                    } elseif ($operation === 'disable_plan') {
                        $id = (int) $data['plan_id'];

                        $old = $this->snapshot(
                            'academy_membership_plans',
                            $org,
                            $id
                        );

                        $this->memberships->disablePlan($org, $id);

                        $new = $this->snapshot(
                            'academy_membership_plans',
                            $org,
                            $id
                        );

                        $old['plan_id'] = $id;
                        $new['plan_id'] = $id;
                        $action = 'plan_disabled';
                    } elseif ($operation === 'enroll') {
                        $id = $this->memberships->enroll(
                            $org,
                            (int) $data['student_id'],
                            (int) $data['plan_id'],
                            $actorId,
                            $today,
                            (int) $data['due_days']
                        );

                        $new = $this->snapshot(
                            'academy_student_memberships',
                            $org,
                            $id
                        );

                        $new['membership_id'] = $id;
                        $action = 'enrolled';
                    } else {
                        $id = (int) $data['membership_id'];

                        $old = $this->snapshot(
                            'academy_student_memberships',
                            $org,
                            $id
                        );

                        if ($operation === 'pause') {
                            $this->memberships->pause($org, $id);
                            $action = 'paused';
                        } elseif ($operation === 'resume') {
                            $this->memberships->resume(
                                $org,
                                $id,
                                $actorId,
                                (int) $data['due_days']
                            );

                            $action = 'resumed';
                        } else {
                            $invoiceId = $this->billing->issue(
                                $org,
                                $id,
                                $actorId,
                                $data['expected_cursor'],
                                $today,
                                (int) $data['due_days']
                            );

                            if ($invoiceId === null) {
                                throw new DomainException(
                                    'No billable period is currently due.'
                                );
                            }

                            $action = 'invoice_issued';
                        }

                        $new = $this->snapshot(
                            'academy_student_memberships',
                            $org,
                            $id
                        );

                        $old['membership_id'] = $id;
                        $new['membership_id'] = $id;

                        if (isset($invoiceId)) {
                            $new['invoice_id'] = $invoiceId;
                        }
                    }

                    $this->record(
                        $request,
                        $actor,
                        $org,
                        $action,
                        $old,
                        $new
                    );
                }
            );
        } catch (DomainException|InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'membership' => $exception->getMessage(),
            ]);
        }

        return redirect()
            ->route('academy.memberships.index')
            ->with('membership_saved', true);
    }
}
