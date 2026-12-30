<?php

namespace App\Services;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class AcademyEquipmentAuthorization
{
    public function __construct(
        private OrganizationAuthorization $permissions,
        private OrganizationStaffAuthorization $staff,
        private OrganizationWriteTransaction $transactions
    ) {}

    public function authorize(
        Request $request,
        int $organizationId,
        string $permission,
        bool $ownerOnly = false
    ): array {
        abort_unless(
            config('equipment.management_enabled', false),
            404
        );

        abort_unless(
            in_array($permission, [
                'store.manage-products',
                'store.manage-inventory',
                'store.manage-orders',
            ], true),
            403
        );

        abort_unless(
            config('organization.authorization_enabled', false)
            && $request === app('request')
            && $request->hasSession()
            && $request->user() instanceof User
            && ! $request->session()->exists(
                config('platform.session_key')
            )
            && $request->attributes->get('organization_id')
                === $organizationId,
            403
        );

        $actor = User::query()->find(
            $request->user()->getKey()
        );

        abort_unless(
            $actor
            && $actor->is_active
            && ! $actor->must_change_password
            && ! $actor->isDeveloper()
            && $this->staff->organizationId($actor)
                === $organizationId,
            403
        );

        $role = $this->permissions->role(
            $actor,
            $request->session()
        );

        abort_unless(
            in_array(
                $role,
                $ownerOnly ? ['owner'] : ['owner', 'admin'],
                true
            )
            && $request->attributes->get('active_role') === $role
            && $this->permissions->allows(
                $actor,
                $request->session(),
                $permission
            ),
            403
        );

        foreach ([
            'academy_equipment_categories',
            'academy_equipment_products',
            'academy_equipment_variants',
            'academy_equipment_stock_movements',
        ] as $table) {
            abort_unless(Schema::hasTable($table), 503);
        }

        return [$actor, $role];
    }

    public function write(
        Request $request,
        int $organizationId,
        string $permission,
        bool $ownerOnly,
        Closure $operation
    ): mixed {
        [$actor, $role] = $this->authorize(
            $request,
            $organizationId,
            $permission,
            $ownerOnly
        );

        return $this->transactions->run(
            $actor,
            function ($organization, $freshActor) use (
                $request,
                $organizationId,
                $permission,
                $ownerOnly,
                $operation,
                $role,
                $actor
            ) {
                [$current, $currentRole] = $this->authorize(
                    $request,
                    $organizationId,
                    $permission,
                    $ownerOnly
                );

                abort_unless(
                    (int) $organization->id === $organizationId
                    && (int) $current->id === (int) $actor->id
                    && (int) $freshActor->id === (int) $actor->id
                    && $currentRole === $role
                    && $this->permissions->allows(
                        $freshActor,
                        $request->session(),
                        $permission
                    ),
                    403
                );

                return $operation(
                    $organization,
                    $freshActor,
                    $currentRole
                );
            }
        );
    }
}
