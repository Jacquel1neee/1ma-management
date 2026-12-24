<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ActiveRoleContext;
use App\Services\AuditLogService;
use App\Services\OrganizationAuthorization;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RoleSwitchController extends Controller
{
    public function __construct(
        private ActiveRoleContext $context,
        private AuditLogService $audit
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();

        abort_unless(
            $user->isActive()
            && ! $user->must_change_password,
            403
        );

        $roles = $this->availableRoles($user, $request);

        if (config('platform.monitoring_enabled', false)) {
            $roles = $roles
                ->reject(fn ($role) => $role === 'developer')
                ->values();
        }

        return response()->json([
            'active_role' => $this->currentRole($user, $request),
            'available_roles' => $roles
                ->map(fn ($role) => [
                    'name' => $role,
                    'label' => config(
                        "active-role.roles.{$role}.label"
                    ),
                    'label_zh' => config(
                        "active-role.roles.{$role}.label_zh"
                    ),
                    'portal' => $this->context->portal($role),
                ])
                ->values(),
        ])->header(
            'Cache-Control',
            'no-store, private'
        );
    }

    public function update(Request $request)
    {
        $validated = $request->validate([
            'role' => [
                'required',
                'string',
                Rule::in(
                    array_keys(
                        config('active-role.roles', [])
                    )
                ),
            ],
            'password' => [
                'required',
                'string',
                'max:72',
            ],
        ]);

        $role = $validated['role'];

        abort_if(
            config('platform.monitoring_enabled', false)
            && $role === 'developer',
            403
        );

        $user = DB::transaction(function () use (
            $request,
            $validated,
            $role
        ) {
            $user = User::query()
                ->lockForUpdate()
                ->findOrFail(
                    $request->user()->getKey()
                );

            abort_unless(
                $user->isActive()
                && ! $user->must_change_password,
                403
            );

            abort_unless(
                $this->availableRoles($user, $request)->containsStrict($role),
                403
            );

            if (
                strlen($validated['password']) > 72
                || ! Hash::check(
                    $validated['password'],
                    $user->password
                )
            ) {
                throw ValidationException::withMessages([
                    'password' => [
                        __('auth.password'),
                    ],
                ]);
            }

            $previous = $this->currentRole($user, $request);

            if ($previous !== $role) {
                $this->audit->record(
                    module: 'access',
                    action: 'role_switched',
                    actor: $user,
                    subject: $user,
                    oldValues: [
                        'active_role' => $previous,
                    ],
                    newValues: [
                        'active_role' => $role,
                    ],
                    request: $request
                );
            }

            return $user;
        });

        $request->session()->regenerate(true);

        $request->session()->put(
            config('active-role.session_key'),
            [
                'user_id' => $user->getKey(),
                'role' => $role,
            ]
        );

        $request->attributes->set(
            'active_role',
            $role
        );

        $destination = match (
            $this->context->portal($role)
        ) {
            'admin' => route('admin.dashboard'),
            'member' => route('member.dashboard'),
            default => route('dashboard'),
        };

        if ($request->expectsJson()) {
            return response()->json([
                'active_role' => $role,
                'redirect' => $destination,
            ])->header(
                'Cache-Control',
                'no-store, private'
            );
        }

        return redirect()->to($destination);
    }

    private function availableRoles(
        User $user,
        Request $request
    ): Collection {
        if (config('organization.authorization_enabled', false)) {
            return app(OrganizationAuthorization::class)
                ->availableRoles($user, $request->session());
        }

        return $this->context->availableRoles($user);
    }

    private function currentRole(
        User $user,
        Request $request
    ): ?string {
        if (config('organization.authorization_enabled', false)) {
            return app(OrganizationAuthorization::class)
                ->role($user, $request->session());
        }

        return $this->context->resolve(
            $user,
            $request->session()
        );
    }
}
