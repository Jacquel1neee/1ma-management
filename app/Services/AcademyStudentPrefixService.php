<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class AcademyStudentPrefixService
{
    public function __construct(
        private AcademyOwnershipService $ownership,
        private OrganizationStaffAuthorization $authorization,
        private OrganizationWriteTransaction $transaction,
        private AuditLogService $audit
    ) {}

    public function ready(): bool
    {
        return Schema::hasTable('student_prefix_registry')
            && Schema::hasTable('student_prefix_changes');
    }

    private function authorize(User $actor, Request $request): int
    {
        abort_unless(
            $request === app('request')
            && $request->user()?->getKey() === $actor->getKey()
            && $this->ownership->canManageOwnership($actor),
            403
        );

        $organizationId = $this->authorization->organizationId($actor);

        abort_unless(
            $organizationId !== null
            && $request->attributes->get('organization_id') === $organizationId,
            403
        );

        return $organizationId;
    }

    public function history(Request $request): array
    {
        $organizationId = $this->authorize(
            $request->user(),
            $request
        );

        abort_unless($this->ready(), 503);

        return DB::table('student_prefix_changes')
            ->where('organization_id', $organizationId)
            ->orderByDesc('id')
            ->limit(30)
            ->get([
                'old_prefix',
                'new_prefix',
                'changed_at',
            ])
            ->all();
    }

    public function change(
        Request $request,
        int $expectedOrganizationId,
        string $expectedPrefix,
        string $prefix,
        string $password
    ): void {
        $actor = $request->user();

        abort_unless(
            $this->authorize($actor, $request) === $expectedOrganizationId,
            409
        );

        abort_unless($this->ready(), 503);

        if (! preg_match('/\A[A-Z0-9]{1,15}\z/', $prefix)) {
            throw ValidationException::withMessages([
                'prefix' => 'Use 1–15 uppercase letters and numbers.',
            ]);
        }

        try {
            $this->transaction->run(
                $actor,
                function (
                    Organization $organization,
                    User $freshActor
                ) use (
                    $request,
                    $expectedOrganizationId,
                    $expectedPrefix,
                    $prefix,
                    $password
                ): void {
                    abort_unless(
                        (int) $organization->id === $expectedOrganizationId,
                        409
                    );

                    abort_unless(
                        $this->authorize(
                            $freshActor,
                            $request
                        ) === $expectedOrganizationId,
                        403
                    );

                    if (! Hash::check($password, $freshActor->password)) {
                        throw ValidationException::withMessages([
                            'password' => 'Incorrect current password.',
                        ]);
                    }

                    $old = $organization->student_code_prefix;

                    abort_unless($old === $expectedPrefix, 409);

                    if ($prefix === $old) {
                        throw ValidationException::withMessages([
                            'prefix' => 'The new prefix must be different.',
                        ]);
                    }

                    $owner = DB::table('student_prefix_registry')
                        ->where('prefix', $prefix)
                        ->lockForUpdate()
                        ->value('organization_id');

                    if (
                        $owner !== null
                        && (int) $owner !== $expectedOrganizationId
                    ) {
                        throw ValidationException::withMessages([
                            'prefix' => 'This prefix is unavailable.',
                        ]);
                    }

                    foreach ([$old, $prefix] as $value) {
                        DB::table('student_prefix_registry')
                            ->insertOrIgnore([
                                'prefix' => $value,
                                'organization_id' => $expectedOrganizationId,
                                'reserved_at' => now(),
                            ]);

                        $registered = DB::table('student_prefix_registry')
                            ->where('prefix', $value)
                            ->lockForUpdate()
                            ->value('organization_id');

                        if ((int) $registered !== $expectedOrganizationId) {
                            throw ValidationException::withMessages([
                                'prefix' => 'This prefix is unavailable.',
                            ]);
                        }
                    }

                    $organization->forceFill([
                        'student_code_prefix' => $prefix,
                    ])->saveOrFail();

                    DB::table('student_prefix_changes')->insert([
                        'organization_id' => $expectedOrganizationId,
                        'actor_id' => $freshActor->id,
                        'old_prefix' => $old,
                        'new_prefix' => $prefix,
                        'changed_at' => now(),
                    ]);

                    $this->audit->record(
                        module: 'student_prefix',
                        action: 'changed',
                        actor: $freshActor,
                        subject: $organization,
                        oldValues: ['student_code_prefix' => $old],
                        newValues: ['student_code_prefix' => $prefix],
                        request: $request,
                        organizationId: $expectedOrganizationId
                    );
                }
            );
        } catch (UniqueConstraintViolationException $exception) {
            if (
                DB::table('student_prefix_registry')
                    ->where('prefix', $prefix)
                    ->where('organization_id', '!=', $expectedOrganizationId)
                    ->exists()
            ) {
                throw ValidationException::withMessages([
                    'prefix' => 'This prefix is unavailable.',
                ]);
            }

            throw $exception;
        }
    }
}
