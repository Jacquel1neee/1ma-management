<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

class OrganizationWriteTransaction
{
    public function __construct(
        private OrganizationStaffAuthorization $authorization
    ) {}

    public function run(
        User $actor,
        Closure $operation
    ): mixed {
        abort_unless(
            config('organization.authorization_enabled', false),
            403
        );

        $organizationId = $this->authorization
            ->organizationId($actor);

        abort_if($organizationId === null, 403);

        return DB::transaction(function () use (
            $actor,
            $organizationId,
            $operation
        ) {
            $organization = Organization::query()
                ->whereKey($organizationId)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            abort_unless($organization, 403);

            $freshActor = User::query()
                ->whereKey($actor->getKey())
                ->lockForUpdate()
                ->first();

            abort_unless(
                $freshActor
                && $freshActor->is_active
                && ! $freshActor->must_change_password,
                403
            );

            abort_unless(
                $this->authorization
                    ->organizationId($freshActor)
                    === $organizationId,
                403
            );

            return $operation(
                $organization,
                $freshActor
            );
        }, 3);
    }
}
