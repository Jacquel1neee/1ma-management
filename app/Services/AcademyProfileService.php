<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AcademyProfileService
{
    public function __construct(
        private AcademyOwnershipService $ownership,
        private OrganizationStaffAuthorization $authorization,
        private OrganizationWriteTransaction $transaction,
        private AuditLogService $audit
    ) {}

    private function authorize(
        User $actor,
        Request $request
    ): int {
        abort_unless(
            $request === app('request')
            && $this->ownership->canManageOwnership($actor),
            403
        );

        $organizationId = $this->authorization
            ->organizationId($actor);

        abort_if($organizationId === null, 403);

        return $organizationId;
    }

    public function profile(
        User $actor,
        Request $request
    ): array {
        $organizationId = $this->authorize(
            $actor,
            $request
        );

        $organization = Organization::query()
            ->whereKey($organizationId)
            ->where('is_active', true)
            ->firstOrFail();

        return [
            'id' => $organization->id,
            'name' => $organization->name,
            'slug' => $organization->slug,
            'student_code_prefix' => $organization->student_code_prefix,
            'timezone' => $organization->timezone,
            'currency' => $organization->currency,
            'locale' => $organization->locale,
            'logo_light' => $organization->logo_light,
            'logo_dark' => $organization->logo_dark,
        ];
    }

    public function update(
        User $actor,
        int $expectedOrganizationId,
        array $attributes,
        Request $request
    ): void {
        $organizationId = $this->authorize(
            $actor,
            $request
        );

        abort_unless(
            $organizationId === $expectedOrganizationId,
            409
        );

        if (
            array_diff(
                array_keys($attributes),
                ['name', 'locale']
            ) !== []
        ) {
            throw ValidationException::withMessages([
                'profile' => 'Unknown or protected profile fields.',
            ]);
        }

        if (
            isset($attributes['name'])
            && is_string($attributes['name'])
        ) {
            $attributes['name'] = trim(
                $attributes['name']
            );
        }

        $validated = Validator::make(
            $attributes,
            [
                'name' => [
                    'required',
                    'string',
                    'max:255',
                ],
                'locale' => [
                    'required',
                    'string',
                    'in:en,zh',
                ],
            ]
        )->validate();

        $this->transaction->run(
            $actor,
            function (
                Organization $organization,
                User $freshActor
            ) use (
                $expectedOrganizationId,
                $validated,
                $request
            ) {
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

                $old = [
                    'name' => $organization->name,
                    'locale' => $organization->locale,
                ];

                $new = [
                    'name' => $validated['name'],
                    'locale' => $validated['locale'],
                ];

                if ($old === $new) {
                    return;
                }

                $organization->forceFill($new)
                    ->saveOrFail();

                $this->audit->record(
                    module: 'academy_profile',
                    action: 'updated',
                    actor: $freshActor,
                    subject: $organization,
                    oldValues: $old,
                    newValues: $new,
                    request: $request,
                    organizationId: $organization->id
                );
            }
        );
    }
}
