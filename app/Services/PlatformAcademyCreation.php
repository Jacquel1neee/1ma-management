<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

class PlatformAcademyCreation
{
    public function __construct(
        private PlatformAcademyPreflight $preflight
    ) {}

    public function create(
        Request $request,
        array $input,
        #[\SensitiveParameter] string $password
    ): array {
        $actor = $this->preflight->authorize($request);

        abort_unless(
            Schema::hasTable('platform_academy_setups'),
            503
        );

        return DB::transaction(function () use (
            $request,
            $input,
            $password,
            $actor
        ) {
            $fresh = User::query()
                ->whereKey($actor->getKey())
                ->lockForUpdate()
                ->first();

            abort_unless(
                $fresh
                && $this->preflight
                    ->authorize($request)
                    ->is($fresh),
                403
            );

            abort_unless(
                $password !== ''
                && strlen($password) <= 72
                && Hash::check($password, $fresh->password),
                403
            );

            $data = $this->preflight->check(
                $request,
                $input
            );

            if (
                strcasecmp(
                    $data['owner_email'],
                    $fresh->email
                ) === 0
            ) {
                throw ValidationException::withMessages([
                    'owner_email' => [
                        'The initial Owner must be a different account.',
                    ],
                ]);
            }

            $prefix = $data['student_code_prefix'];

            $existing = DB::table('student_prefix_registry')
                ->where('prefix', $prefix)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                throw ValidationException::withMessages([
                    'student_code_prefix' => [
                        'This student prefix is unavailable.',
                    ],
                ]);
            }

            $organization = new Organization;

            $organization->forceFill([
                'name' => $data['name'],
                'slug' => $data['slug'],
                'student_code_prefix' => $prefix,
                'timezone' => $data['timezone'],
                'currency' => $data['currency'],
                'locale' => $data['locale'],
                'is_active' => false,
            ])->saveOrFail();

            $organizationId = (int) $organization->getKey();

            $registered = DB::table('student_prefix_registry')
                ->where('prefix', $prefix)
                ->lockForUpdate()
                ->first();

            if (! $registered) {
                $claim = [
                    'prefix' => $prefix,
                    'organization_id' => $organizationId,
                ];

                foreach (['created_at', 'updated_at'] as $column) {
                    if (
                        Schema::hasColumn(
                            'student_prefix_registry',
                            $column
                        )
                    ) {
                        $claim[$column] = now();
                    }
                }

                DB::table('student_prefix_registry')
                    ->insert($claim);
            }

            $verified = DB::table('student_prefix_registry')
                ->where('prefix', $prefix)
                ->where('organization_id', $organizationId)
                ->count();

            if ($verified !== 1) {
                throw new LogicException(
                    'Academy prefix registration failed.'
                );
            }

            $setupUuid = (string) Str::uuid();

            DB::table('platform_academy_setups')->insert([
                'uuid' => $setupUuid,
                'organization_id' => $organizationId,
                'created_by' => $fresh->getKey(),
                'owner_email_encrypted' => Crypt::encryptString(
                    $data['owner_email']
                ),
                'status' => 'pending_owner',
                'activated_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if (
                DB::table('organization_memberships')
                    ->where('organization_id', $organizationId)
                    ->exists()
            ) {
                throw new LogicException(
                    'Unexpected automatic academy membership.'
                );
            }

            app(PlatformProvisioningAudit::class)->record(
                $fresh,
                'academy_created',
                $organizationId,
                $setupUuid
            );

            return [
                'organization_id' => $organizationId,
                'uuid' => $organization->uuid,
                'setup_uuid' => $setupUuid,
                'name' => $organization->name,
                'slug' => $organization->slug,
                'student_code_prefix' => $prefix,
                'status' => 'pending_owner',
            ];
        });
    }
}
