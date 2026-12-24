<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class OrganizationStaffCreationService
{
    public function __construct(
        private OrganizationWriteTransaction $transaction,
        private ActiveRoleAuthorization $authorization,
        private AuditLogService $audit
    ) {}

    public function create(
        User $actor,
        array $data,
        Request $request
    ): array {
        $validated = Validator::make([
            'name' => is_string($data['name'] ?? null)
                ? trim($data['name'])
                : null,
            'email' => is_string($data['email'] ?? null)
                ? Str::lower(trim($data['email']))
                : null,
            'role' => $data['role'] ?? null,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'role' => [
                'required',
                Rule::in(['coach', 'admin']),
            ],
        ])->validate();

        return $this->transaction->run(
            $actor,
            function (
                Organization $organization,
                User $actor
            ) use ($validated, $request) {
                Gate::forUser($actor)->authorize(
                    'staff-policy.create',
                    $validated['role']
                );

                $role = Role::findByName(
                    $validated['role'],
                    'web'
                );

                abort_unless(
                    $role->permissions()
                        ->where('guard_name', 'web')
                        ->pluck('name')
                        ->diff(
                            $this->authorization->permissions($actor)
                        )
                        ->isEmpty(),
                    403
                );

                Validator::make([
                    'email' => $validated['email'],
                ], [
                    'email' => [
                        Rule::unique('users', 'email'),
                    ],
                ])->validate();

                $temporaryPassword = Str::random(32).'A1!';

                $user = new User;

                try {
                    $user->forceFill([
                        'name' => $validated['name'],
                        'email' => $validated['email'],
                        'password' => Hash::make(
                            $temporaryPassword
                        ),
                        'is_active' => true,
                        'created_by' => $actor->id,
                        'must_change_password' => true,
                    ])->saveOrFail();
                } catch (UniqueConstraintViolationException $exception) {
                    throw ValidationException::withMessages([
                        'email' => 'Unable to create this account.',
                    ]);
                }

                $membership = new OrganizationMembership;

                $membership->forceFill([
                    'organization_id' => $organization->id,
                    'user_id' => $user->id,
                    'is_active' => true,
                ])->saveOrFail();

                $assignment = new OrganizationUserRole;

                $assignment->forceFill([
                    'membership_id' => $membership->id,
                    'role_id' => $role->id,
                ])->saveOrFail();

                $this->audit->record(
                    module: 'staff',
                    action: 'created',
                    actor: $actor,
                    subject: $user,
                    newValues: [
                        'name' => $user->name,
                        'email' => $user->email,
                        'roles' => [$role->name],
                        'is_active' => true,
                        'must_change_password' => true,
                        'created_by' => $actor->id,
                    ],
                    request: $request,
                    organizationId: $organization->id
                );

                return [
                    'user' => $user,
                    'temporary_password' => $temporaryPassword,
                ];
            }
        );
    }
}
