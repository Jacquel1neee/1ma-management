<?php

namespace App\Services;

use App\Models\Guardian;
use App\Models\Organization;
use App\Models\Student;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class AcademyOrganizationContext
{
    public function __construct(
        private OrganizationStaffAuthorization $authorization
    ) {}

    public function organization(Request $request): Organization
    {
        if (config('organization.authorization_enabled', false)) {
            $actor = $request->user();

            abort_unless($actor, 403);

            $organizationId = $this->authorization
                ->organizationId($actor);

            abort_if($organizationId === null, 403);

            return Organization::query()
                ->whereKey($organizationId)
                ->where('is_active', true)
                ->firstOrFail();
        }

        abort_if(
            config('organization.switching_enabled', false),
            403
        );

        abort_unless(
            Organization::query()->count() === 1,
            403
        );

        return Organization::query()
            ->where('slug', config('organization.default_slug'))
            ->where('is_active', true)
            ->firstOrFail();
    }

    public function id(Request $request): int
    {
        return (int) $this->organization($request)->getKey();
    }

    public function students(Request $request): Builder
    {
        return Student::query()
            ->forOrganization($this->id($request));
    }

    public function guardians(Request $request): Builder
    {
        return Guardian::query()
            ->forOrganization($this->id($request));
    }

    public function student(
        Request $request,
        int $studentId
    ): Student {
        return $this->students($request)
            ->whereKey($studentId)
            ->firstOrFail();
    }

    public function guardian(
        Request $request,
        int $guardianId
    ): Guardian {
        return $this->guardians($request)
            ->whereKey($guardianId)
            ->firstOrFail();
    }

    public function assertWriteContext(Request $request): int
    {
        $organizationId = $this->id($request);

        if (config('organization.authorization_enabled', false)) {
            $submitted = $request->input('organization_id');

            abort_unless(
                is_int($submitted) || is_string($submitted),
                403
            );

            abort_unless(
                (string) $submitted === (string) $organizationId,
                403
            );
        }

        return $organizationId;
    }
}
