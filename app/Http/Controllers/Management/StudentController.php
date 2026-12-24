<?php

namespace App\Http\Controllers\Management;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Services\AcademyOrganizationContext;
use App\Services\AuditLogService;
use App\Services\OrganizationStudentCodeService;
use App\Services\OrganizationWriteTransaction;
use App\Services\StudentCodeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StudentController extends Controller
{
    public function index(Request $request)
    {
        Gate::authorize('students.view');

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'belt' => ['nullable', Rule::in(array_keys(config('academy.belts')))],
            'status' => ['nullable', Rule::in(config('academy.student_statuses'))],
        ]);

        $query = $this->studentQuery($request);

        if ($search = trim($filters['search'] ?? '')) {
            $query->where(function ($query) use ($search) {
                $query->where('name', 'like', "%{$search}%")
                    ->orWhere('chinese_name', 'like', "%{$search}%")
                    ->orWhere('student_code', 'like', "%{$search}%");
            });
        }

        if (! empty($filters['belt'])) {
            $query->where('belt_rank', $filters['belt']);
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $students = $query->orderBy('name')
            ->orderBy('id')
            ->paginate(20)
            ->withQueryString();

        $statistics = [
            'total' => $this->studentQuery($request)->count(),
            'active' => $this->studentQuery($request)->where('status', 'active')->count(),
            'paused' => $this->studentQuery($request)->where('status', 'paused')->count(),
            'withdrawn' => $this->studentQuery($request)->where('status', 'withdrawn')->count(),
        ];

        return response()
            ->view('management.students.index', compact(
                'students', 'statistics', 'filters'
            ))
            ->header('Cache-Control', 'no-store, private');
    }

    public function create()
    {
        Gate::authorize('students.create');

        return response()
            ->view('management.students.form', [
                'student' => new Student,
            ])
            ->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, AuditLogService $audit)
    {
        Gate::authorize('students.create');

        $this->assertWriteContext($request);

        $data = $this->validated($request);

        $this->writeTransaction(
            $request,
            'students.create',
            function () use ($request, $data, $audit) {
                $student = new Student($data);

                $organization = app(AcademyOrganizationContext::class)
                    ->organization($request);

                $organizationId = (int) $organization->id;

                $code = config('organization.authorization_enabled', false)
                    ? app(OrganizationStudentCodeService::class)
                        ->next($organizationId, $data['joined_at'])
                    : app(StudentCodeService::class)
                        ->next($data['joined_at']);

                $student->forceFill([
                    'organization_id' => $organizationId,
                    'student_code' => $code,
                    'created_by' => $request->user()->id,
                    'status' => 'active',
                ]);

                $student->saveOrFail();

                $audit->record(
                    module: 'students',
                    action: 'created',
                    actor: $request->user(),
                    subject: $student,
                    oldValues: [],
                    newValues: $this->snapshot($student),
                    request: $request,
                    organizationId: $organizationId
                );
            }
        );

        return redirect()->route('admin.students.index')
            ->with('student_saved', true);
    }

    public function edit(Request $request, Student $student)
    {
        Gate::authorize('students.view');
        Gate::authorize('students.update');

        $student = $this->studentQuery($request)
            ->whereKey($student->id)
            ->firstOrFail();

        return response()
            ->view('management.students.form', compact('student'))
            ->header('Cache-Control', 'no-store, private');
    }

    public function update(
        Request $request,
        Student $student,
        AuditLogService $audit
    ) {
        Gate::authorize('students.update');

        $this->assertWriteContext($request);

        $data = $this->validated($request);

        $this->writeTransaction(
            $request,
            'students.update',
            function () use ($request, $student, $data, $audit) {
                $student = $this->studentQuery($request)
                    ->lockForUpdate()
                    ->findOrFail($student->id);

                $old = $this->snapshot($student);

                $student->fill($data);
                $student->saveOrFail();

                $audit->record(
                    'students',
                    'updated',
                    $request->user(),
                    $student,
                    $old,
                    $this->snapshot($student),
                    $request
                );
            });

        return redirect()->route('admin.students.index')
            ->with('student_saved', true);
    }

    public function status(
        Request $request,
        Student $student,
        AuditLogService $audit
    ) {
        Gate::authorize('students.archive');

        $this->assertWriteContext($request);

        $data = $request->validate([
            'status' => [
                'required',
                Rule::in(config('academy.student_statuses')),
            ],
        ]);

        $this->writeTransaction(
            $request,
            'students.archive',
            function () use ($request, $student, $data, $audit) {
                $student = $this->studentQuery($request)
                    ->lockForUpdate()
                    ->findOrFail($student->id);

                $old = $this->snapshot($student);

                $student->forceFill([
                    'status' => $data['status'],
                ])->saveOrFail();

                $audit->record(
                    'students',
                    'status_changed',
                    $request->user(),
                    $student,
                    $old,
                    $this->snapshot($student),
                    $request
                );
            });

        return redirect()->route('admin.students.index')
            ->with('student_saved', true);
    }

    private function studentQuery(
        Request $request
    ): Builder {
        return app(AcademyOrganizationContext::class)
            ->students($request);
    }

    private function assertWriteContext(Request $request): void
    {
        if (config('organization.authorization_enabled', false)) {
            app(AcademyOrganizationContext::class)
                ->assertWriteContext($request);
        }
    }

    private function writeTransaction(
        Request $request,
        string $permission,
        \Closure $operation
    ): mixed {
        if (! config('organization.authorization_enabled', false)) {
            return DB::transaction($operation);
        }

        return app(OrganizationWriteTransaction::class)->run(
            $request->user(),
            function ($organization, $freshActor) use (
                $request, $permission, $operation
            ) {
                Gate::forUser($freshActor)->authorize($permission);

                abort_unless(
                    app(AcademyOrganizationContext::class)
                        ->assertWriteContext($request)
                        === (int) $organization->id,
                    403
                );

                return $operation();
            }
        );
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'chinese_name' => ['nullable', 'string', 'max:255'],
            'date_of_birth' => ['nullable', 'date', 'before_or_equal:today'],
            'gender' => ['nullable', Rule::in(['male', 'female', 'other'])],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'belt_rank' => [
                'required',
                Rule::in(array_keys(config('academy.belts'))),
            ],
            'dan' => [
                'nullable',
                'integer',
                'min:1',
                'max:10',
                'prohibited_unless:belt_rank,black',
            ],
            'joined_at' => ['required', 'date', 'before_or_equal:today'],
        ]);

        $data['dan'] = $data['belt_rank'] === 'black'
            ? ($data['dan'] ?? null)
            : null;

        return $data;
    }

    private function snapshot(Student $student): array
    {
        return [
            'student_code' => $student->student_code,
            'belt_rank' => $student->belt_rank,
            'dan' => $student->dan,
            'status' => $student->status,
            'joined_at' => $student->joined_at?->toDateString(),
        ];
    }
}
