<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class AcademyLogoService
{
    public function __construct(
        private AcademyOwnershipService $ownership,
        private OrganizationStaffAuthorization $authorization,
        private OrganizationWriteTransaction $transaction,
        private AuditLogService $audit
    ) {}

    public static function validPath(
        int $organizationId,
        string $path
    ): bool {
        return preg_match(
            '~\Aacademy-logos/'.$organizationId
                .'/[a-f0-9-]{36}\.png\z~',
            $path
        ) === 1;
    }

    public function replace(
        User $actor,
        int $expectedOrganizationId,
        string $variant,
        UploadedFile $file,
        Request $request
    ): void {
        abort_unless(
            $request === app('request')
            && $this->ownership->canManageOwnership($actor),
            403
        );

        abort_unless(
            $this->authorization->organizationId($actor)
                === $expectedOrganizationId,
            409
        );

        abort_unless(
            in_array($variant, ['light', 'dark'], true),
            422
        );

        Validator::make(
            ['logo' => $file],
            [
                'logo' => [
                    'required',
                    'file',
                    'image',
                    'mimes:png',
                    'mimetypes:image/png',
                    'max:2048',
                    'dimensions:min_width=32,min_height=32,max_width=2048,max_height=2048',
                ],
            ]
        )->validate();

        $contents = app(AcademyLogoImage::class)
            ->normalize($file);

        $column = 'logo_'.$variant;

        $path = 'academy-logos/'
            .$expectedOrganizationId.'/'
            .Str::uuid().'.png';

        $disk = Storage::disk('local');

        try {
            $this->transaction->run(
                $actor,
                function (
                    Organization $organization,
                    User $freshActor
                ) use (
                    $expectedOrganizationId,
                    $column,
                    $path,
                    $contents,
                    $request,
                    $disk
                ) {
                    abort_unless(
                        (int) $organization->id
                            === $expectedOrganizationId,
                        409
                    );

                    abort_unless(
                        $this->ownership
                            ->canManageOwnership($freshActor),
                        403
                    );

                    $old = $organization->{$column};

                    $stored = $disk->put($path, $contents);

                    if (! $stored) {
                        throw new RuntimeException(
                            'Logo storage failed.'
                        );
                    }

                    $organization->forceFill([
                        $column => $path,
                    ])->saveOrFail();

                    $this->audit->record(
                        module: 'academy_logo',
                        action: 'updated',
                        actor: $freshActor,
                        subject: $organization,
                        oldValues: [$column => $old],
                        newValues: [$column => $path],
                        request: $request,
                        organizationId: $organization->id
                    );
                }
            );
        } catch (Throwable $exception) {
            // Preserve a file if the database already references it.
            // If database state cannot be verified, retain the file.
            try {
                $referenced = Organization::query()
                    ->whereKey($expectedOrganizationId)
                    ->where(function ($query) use ($path) {
                        $query->where('logo_light', $path)
                            ->orWhere('logo_dark', $path);
                    })
                    ->exists();

                if (! $referenced) {
                    $disk->delete($path);
                }
            } catch (Throwable) {
                // Retain uncertain files for later reconciliation.
            }

            throw $exception;
        }

        // Previous logos are retained intentionally.
        // A separate reconciliation task will remove unused files
        // after confirming they have no database references.
    }

    public function remove(
        User $actor,
        int $expectedOrganizationId,
        string $variant,
        Request $request
    ): void {
        abort_unless(
            $request === app('request')
            && $this->ownership->canManageOwnership($actor),
            403
        );

        abort_unless(
            $this->authorization->organizationId($actor)
                === $expectedOrganizationId,
            409
        );

        abort_unless(
            in_array($variant, ['light', 'dark'], true),
            422
        );

        $column = 'logo_'.$variant;

        $this->transaction->run(
            $actor,
            function (
                Organization $organization,
                User $freshActor
            ) use (
                $expectedOrganizationId,
                $column,
                $request
            ) {
                abort_unless(
                    (int) $organization->id
                        === $expectedOrganizationId,
                    409
                );

                abort_unless(
                    $this->ownership
                        ->canManageOwnership($freshActor),
                    403
                );

                $old = $organization->{$column};

                if ($old === null) {
                    return;
                }

                $organization->forceFill([
                    $column => null,
                ])->saveOrFail();

                $this->audit->record(
                    module: 'academy_logo',
                    action: 'updated',
                    actor: $freshActor,
                    subject: $organization,
                    oldValues: [$column => $old],
                    newValues: [$column => null],
                    request: $request,
                    organizationId: $organization->id
                );
            }
        );

        // Physical files are retained until reconciliation.
    }
}
