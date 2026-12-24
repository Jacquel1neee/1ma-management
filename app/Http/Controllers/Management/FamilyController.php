<?php

namespace App\Http\Controllers\Management;

use App\Http\Controllers\Controller;
use App\Models\Guardian;
use App\Models\Student;
use App\Services\ActiveRoleAuthorization;
use App\Services\AuditLogService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FamilyController extends Controller
{
    private function authorizeView(Request $request): void
    {
        abort_unless(
            app(ActiveRoleAuthorization::class)
                ->isStaff($request->user()),
            403
        );

        Gate::authorize('students.view');
    }

    private function authorizeManagement(Request $request): void
    {
        abort_unless(
            app(ActiveRoleAuthorization::class)
                ->isManagement($request->user()),
            403
        );

        Gate::authorize('students.view');
        Gate::authorize('students.update');
    }

    public function index(Request $request, Student $student)
    {
        $this->authorizeView($request);

        $canManage = app(ActiveRoleAuthorization::class)
            ->isManagement($request->user())
            && $request->user()->can('students.update');

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $student->load('guardians');

        $search = trim($filters['search'] ?? '');

        $available = collect();

        if ($canManage && $search !== '') {
            $available = Guardian::query()
                ->where('is_active', true)
                ->whereNotIn(
                    'id',
                    $student->guardians->modelKeys()
                )
                ->where(function ($query) use ($search) {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('chinese_name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                })
                ->orderBy('name')
                ->limit(30)
                ->get();
        }

        return response()
            ->view('management.students.family', compact(
                'student', 'available', 'search', 'canManage'
            ))
            ->header('Cache-Control', 'no-store, private');
    }

    public function store(
        Request $request,
        Student $student,
        AuditLogService $audit
    ) {
        $this->authorizeManagement($request);

        $data = $request->validate([
            'mode' => ['required', Rule::in(['new', 'existing'])],
            'guardian_id' => [
                'required_if:mode,existing',
                'nullable',
                'integer',
            ],
            'name' => [
                'required_if:mode,new',
                'nullable',
                'string',
                'max:255',
            ],
            'chinese_name' => ['nullable', 'string', 'max:255'],
            'phone' => [
                'required_if:mode,new',
                'nullable',
                'string',
                'max:30',
            ],
            'email' => ['nullable', 'email', 'max:255'],
            'relationship' => [
                'required',
                Rule::in(config('academy.guardian_relationships')),
            ],
            'is_primary_contact' => ['sometimes', 'boolean'],
            'is_emergency_contact' => ['sometimes', 'boolean'],
        ]);

        DB::transaction(function () use (
            $request, $student, $data, $audit
        ) {
            $student = Student::query()
                ->lockForUpdate()
                ->findOrFail($student->id);

            if ($data['mode'] === 'existing') {
                $guardian = Guardian::query()
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->findOrFail($data['guardian_id']);
            } else {
                $guardian = Guardian::create([
                    'name' => trim($data['name']),
                    'chinese_name' => $data['chinese_name'] ?? null,
                    'phone' => trim($data['phone']),
                    'email' => $data['email'] ?? null,
                ]);
            }

            if ($student->guardians()
                ->where('guardians.id', $guardian->id)
                ->exists()) {
                throw ValidationException::withMessages([
                    'guardian_id' => 'Guardian is already linked.',
                ]);
            }

            $primary = $request->boolean('is_primary_contact');

            if ($primary) {
                DB::table('guardian_student')
                    ->where('student_id', $student->id)
                    ->update([
                        'is_primary_contact' => false,
                        'updated_at' => now(),
                    ]);
            }

            $pivot = [
                'relationship' => $data['relationship'],
                'is_primary_contact' => $primary,
                'is_emergency_contact' => $request->boolean('is_emergency_contact'),
                'portal_access_enabled' => false,
            ];

            $student->guardians()->attach($guardian->id, $pivot);

            $audit->record(
                'family',
                'linked',
                $request->user(),
                $student,
                [],
                array_merge($pivot, [
                    'guardian_id' => $guardian->id,
                    'student_id' => $student->id,
                ]),
                $request
            );
        });

        return redirect()
            ->route('admin.students.family.index', $student)
            ->with('family_saved', true);
    }

    public function update(
        Request $request,
        Student $student,
        Guardian $guardian,
        AuditLogService $audit
    ) {
        $this->authorizeManagement($request);

        $data = $request->validate([
            'relationship' => [
                'required',
                Rule::in(config('academy.guardian_relationships')),
            ],
            'is_primary_contact' => ['sometimes', 'boolean'],
            'is_emergency_contact' => ['sometimes', 'boolean'],
        ]);

        DB::transaction(function () use (
            $request, $student, $guardian, $data, $audit
        ) {
            $student = Student::query()
                ->lockForUpdate()
                ->findOrFail($student->id);

            $linked = $student->guardians()
                ->where('guardians.id', $guardian->id)
                ->firstOrFail();

            $old = [
                'guardian_id' => $guardian->id,
                'student_id' => $student->id,
                'relationship' => $linked->pivot->relationship,
                'is_primary_contact' => (bool) $linked->pivot->is_primary_contact,
                'is_emergency_contact' => (bool) $linked->pivot->is_emergency_contact,
            ];

            $primary = $request->boolean('is_primary_contact');

            if ($primary) {
                DB::table('guardian_student')
                    ->where('student_id', $student->id)
                    ->update([
                        'is_primary_contact' => false,
                        'updated_at' => now(),
                    ]);
            }

            $changes = [
                'relationship' => $data['relationship'],
                'is_primary_contact' => $primary,
                'is_emergency_contact' => $request->boolean('is_emergency_contact'),
            ];

            $student->guardians()
                ->updateExistingPivot($guardian->id, $changes);

            $audit->record(
                'family',
                'updated',
                $request->user(),
                $student,
                $old,
                array_merge($old, $changes),
                $request
            );
        });

        return redirect()
            ->route('admin.students.family.index', $student)
            ->with('family_saved', true);
    }

    public function destroy(
        Request $request,
        Student $student,
        Guardian $guardian,
        AuditLogService $audit
    ) {
        $this->authorizeManagement($request);

        $request->validate([
            'confirm_unlink' => ['required', 'accepted'],
        ]);

        DB::transaction(function () use (
            $request, $student, $guardian, $audit
        ) {
            $student = Student::query()
                ->lockForUpdate()
                ->findOrFail($student->id);

            $linked = $student->guardians()
                ->where('guardians.id', $guardian->id)
                ->firstOrFail();

            $old = [
                'guardian_id' => $guardian->id,
                'student_id' => $student->id,
                'relationship' => $linked->pivot->relationship,
                'is_primary_contact' => (bool) $linked->pivot->is_primary_contact,
                'is_emergency_contact' => (bool) $linked->pivot->is_emergency_contact,
                'portal_access_enabled' => (bool) $linked->pivot->portal_access_enabled,
            ];

            $student->guardians()->detach($guardian->id);

            $audit->record(
                'family',
                'unlinked',
                $request->user(),
                $student,
                $old,
                [],
                $request
            );
        });

        return redirect()
            ->route('admin.students.family.index', $student)
            ->with('family_saved', true);
    }
}
