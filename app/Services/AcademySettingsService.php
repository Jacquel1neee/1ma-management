<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\OrganizationSetting;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AcademySettingsService
{
    private const KEY = 'branding_contact';

    private const DEFAULTS = [
        'tagline' => null,
        'primary_color' => '#334155',
        'secondary_color' => '#64748b',
        'contact_email' => null,
        'contact_phone' => null,
        'whatsapp_number' => null,
        'address' => null,
    ];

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

    private function normalizeStored(
        ?OrganizationSetting $setting
    ): array {
        $stored = $setting?->value ?? [];

        return array_replace(
            self::DEFAULTS,
            array_intersect_key(
                $stored,
                self::DEFAULTS
            )
        );
    }

    public function settings(
        User $actor,
        Request $request
    ): array {
        $organizationId = $this->authorize(
            $actor,
            $request
        );

        $setting = OrganizationSetting::query()
            ->where('organization_id', $organizationId)
            ->where('key', self::KEY)
            ->first();

        return $this->normalizeStored($setting);
    }

    private function validate(array $attributes): array
    {
        if (
            array_diff(
                array_keys($attributes),
                array_keys(self::DEFAULTS)
            ) !== []
        ) {
            throw ValidationException::withMessages([
                'settings' => 'Unknown or protected settings.',
            ]);
        }

        foreach ($attributes as $key => $value) {
            if (is_string($value)) {
                $value = trim($value);
                $attributes[$key] = $value === ''
                    ? null
                    : $value;
            }
        }

        $validated = Validator::make(
            $attributes,
            [
                'tagline' => [
                    'sometimes',
                    'nullable',
                    'string',
                    'max:150',
                ],
                'primary_color' => [
                    'sometimes',
                    'required',
                    'string',
                    'regex:/\A#[0-9a-fA-F]{6}\z/',
                ],
                'secondary_color' => [
                    'sometimes',
                    'required',
                    'string',
                    'regex:/\A#[0-9a-fA-F]{6}\z/',
                ],
                'contact_email' => [
                    'sometimes',
                    'nullable',
                    'string',
                    'email:rfc',
                    'max:254',
                ],
                'contact_phone' => [
                    'sometimes',
                    'nullable',
                    'string',
                    'max:30',
                    'regex:/\A\+?[0-9][0-9 ()-]{5,28}\z/',
                ],
                'whatsapp_number' => [
                    'sometimes',
                    'nullable',
                    'string',
                    'regex:/\A\+[1-9][0-9]{7,14}\z/',
                ],
                'address' => [
                    'sometimes',
                    'nullable',
                    'string',
                    'max:500',
                ],
            ]
        )->validate();

        foreach ([
            'primary_color',
            'secondary_color',
        ] as $color) {
            if (isset($validated[$color])) {
                $validated[$color] = strtolower(
                    $validated[$color]
                );
            }
        }

        return $validated;
    }

    public function update(
        User $actor,
        int $expectedOrganizationId,
        array $attributes,
        Request $request
    ): void {
        abort_unless(
            $this->authorize($actor, $request)
                === $expectedOrganizationId,
            409
        );

        $validated = $this->validate($attributes);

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
                    (int) $organization->id
                        === $expectedOrganizationId,
                    409
                );

                abort_unless(
                    $this->authorize(
                        $freshActor,
                        $request
                    ) === $expectedOrganizationId,
                    403
                );

                $setting = OrganizationSetting::query()
                    ->where(
                        'organization_id',
                        $organization->id
                    )
                    ->where('key', self::KEY)
                    ->lockForUpdate()
                    ->first();

                $old = $this->normalizeStored($setting);

                $new = array_replace(
                    $old,
                    $validated
                );

                if ($old === $new) {
                    return;
                }

                $setting ??= new OrganizationSetting;

                $setting->forceFill([
                    'organization_id' => $organization->id,
                    'key' => self::KEY,
                    'value' => $new,
                ])->saveOrFail();

                $this->audit->record(
                    module: 'academy_settings',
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
