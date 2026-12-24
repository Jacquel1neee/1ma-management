<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;

class StaffCreationService
{
    public function __construct(
        private AuditLogService $audit
    ) {}

    public function create(
        User $actor,
        array $data,
        ?Request $request = null
    ): array {

        abort_if(
            config('organization.authorization_enabled', false),
            403
        );

        $validated = Validator::make([
            'name' => is_string($data['name'] ?? null)
                ? trim($data['name'])
                : ($data['name'] ?? null),

            'email' => is_string($data['email'] ?? null)
                ? Str::lower(trim($data['email']))
                : ($data['email'] ?? null),

            'role' => $data['role'] ?? null,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
            ],
            'role' => [
                'required',
                Rule::in(['coach', 'admin']),
            ],
        ])->validate();

        return DB::transaction(function () use (
            $actor,
            $validated,
            $request
        ) {

            $actor = User::query()
                ->lockForUpdate()
                ->findOrFail($actor->id);

            Gate::forUser($actor)->authorize(
                'staff-policy.create',
                $validated['role']
            );

            $role = Role::findByName(
                $validated['role'],
                'web'
            );

            if (! app(ActiveRoleAuthorization::class)->isManagement($actor)) {

                $actorPermissions = app(ActiveRoleAuthorization::class)->permissions($actor);

                $rolePermissions = $role
                    ->permissions()
                    ->pluck('name');

                abort_if(
                    $rolePermissions
                        ->diff($actorPermissions)
                        ->isNotEmpty(),
                    403
                );
            }

            Validator::make([
                'email' => $validated['email'],
            ], [
                'email' => [
                    Rule::unique('users', 'email'),
                ],
            ])->validate();

            $temporaryPassword = Str::random(24).'A1!';

            $user = new User;

            $user->forceFill([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => Hash::make(
                    $temporaryPassword
                ),
                'is_active' => true,
                'created_by' => $actor->id,
                'must_change_password' => true,
            ]);

            $user->saveOrFail();

            $user->assignRole($role);

            app(OrganizationPermissionSyncService::class)
                ->sync($user);

            $this->audit->record(
                module: 'staff',
                action: 'created',
                actor: $actor,
                subject: $user,
                newValues: [
                    'name' => $user->name,
                    'email' => $user->email,
                    'roles' => $user->getRoleNames()->all(),
                    'is_active' => true,
                    'must_change_password' => true,
                    'created_by' => $actor->id,
                ],
                request: $request
            );

            return [
                'user' => $user,
                'temporary_password' => $temporaryPassword,
            ];
        });
    }
}
