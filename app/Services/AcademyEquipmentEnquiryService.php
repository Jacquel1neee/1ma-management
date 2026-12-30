<?php

namespace App\Services;

use App\Models\AcademyEquipmentEnquiry;
use App\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AcademyEquipmentEnquiryService
{
    public function __construct(
        private OrganizationAuthorization $permissions,
        private OrganizationStaffAuthorization $staff,
        private OrganizationWriteTransaction $transactions,
        private AcademyGradingGuardianAccess $guardians,
        private AcademyEquipmentAuthorization $management,
        private AuditLogService $audit
    ) {}

    private function enabled(): void
    {
        abort_unless(
            config('equipment.enquiries_enabled', false)
            && config('organization.authorization_enabled', false),
            404
        );
    }

    private function parent(
        Request $request,
        int $organizationId
    ): User {
        $this->enabled();

        abort_unless(config('equipment.store_enabled', false), 404);

        abort_unless(
            $request === app('request')
            && $request->hasSession()
            && $request->user()
            && ! $request->session()->exists(
                config('platform.session_key')
            ),
            403
        );

        $actor = $request->user()->fresh();

        abort_unless(
            $actor
            && $actor->is_active
            && ! $actor->must_change_password
            && ! $actor->isDeveloper()
            && $request->attributes->get('active_role') === 'parent'
            && $this->staff->organizationId($actor) === $organizationId
            && $this->permissions->role(
                $actor,
                $request->session()
            ) === 'parent'
            && $this->permissions->allows(
                $actor,
                $request->session(),
                'store.view'
            )
            && $this->permissions->allows(
                $actor,
                $request->session(),
                'store.purchase'
            ),
            403
        );

        return $actor;
    }

    private function parentTransaction(
        Request $request,
        int $organizationId,
        Closure $operation
    ): mixed {
        $actor = $this->parent($request, $organizationId);

        return $this->transactions->run(
            $actor,
            function (
                Organization $organization,
                User $freshActor
            ) use ($request, $organizationId, $operation) {
                $current = $this->parent(
                    $request,
                    $organizationId
                );

                abort_unless(
                    (int) $organization->id === $organizationId
                    && (int) $freshActor->id === (int) $current->id,
                    403
                );

                return $operation($organization, $freshActor);
            }
        );
    }

    private function variant(
        int $organizationId,
        int $variantId
    ): object {
        $variant = DB::table('academy_equipment_variants as v')
            ->join('academy_equipment_products as p', function ($join) {
                $join->on('p.id', '=', 'v.product_id')
                    ->on('p.organization_id', '=', 'v.organization_id');
            })
            ->join('academy_equipment_categories as c', function ($join) {
                $join->on('c.id', '=', 'p.category_id')
                    ->on('c.organization_id', '=', 'p.organization_id');
            })
            ->where('v.organization_id', $organizationId)
            ->where('v.id', $variantId)
            ->where('v.is_active', true)
            ->where('v.currency', 'MYR')
            ->where('p.status', 'published')
            ->where('c.is_active', true)
            ->select([
                'v.id',
                'v.name as variant_name',
                'v.sku',
                'v.size',
                'v.color',
                'p.name as product_name',
            ])
            ->lockForUpdate()
            ->first();

        abort_unless($variant, 404);

        return $variant;
    }

    private function snapshot(
        AcademyEquipmentEnquiry $enquiry
    ): array {
        return [
            'enquiry_id' => $enquiry->id,
            'student_id' => $enquiry->student_id,
            'variant_id' => $enquiry->variant_id,
            'quantity' => $enquiry->quantity,
            'status' => $enquiry->status,
            'quote_version' => $enquiry->quote_version,
            'quoted_unit_minor' => $enquiry->quoted_unit_minor,
            'quoted_total_minor' => $enquiry->quoted_total_minor,
            'currency' => $enquiry->currency,
            'quote_valid_until' => $enquiry->quote_valid_until,
        ];
    }

    private function record(
        Request $request,
        User $actor,
        AcademyEquipmentEnquiry $enquiry,
        string $action,
        array $before = []
    ): void {
        $this->audit->record(
            module: 'equipment_enquiry',
            action: $action,
            actor: $actor,
            subject: $enquiry,
            oldValues: $before,
            newValues: $this->snapshot($enquiry),
            request: $request,
            organizationId: $enquiry->organization_id
        );
    }

    private function owned(
        User $actor,
        int $organizationId,
        int $id
    ): AcademyEquipmentEnquiry {
        $enquiry = AcademyEquipmentEnquiry::query()
            ->forOrganization($organizationId)
            ->whereKey($id)
            ->where('requested_by', $actor->id)
            ->lockForUpdate()
            ->first();

        abort_unless($enquiry, 404);

        $this->guardians->requireLinkedStudent(
            $actor,
            $organizationId,
            $enquiry->student_id
        );

        return $enquiry;
    }

    public function submit(
        Request $request,
        int $organizationId,
        int $studentId,
        int $variantId,
        int $quantity,
        string $requestKey,
        ?string $note = null
    ): AcademyEquipmentEnquiry {
        $this->parent($request, $organizationId);

        Validator::make([
            'quantity' => $quantity,
            'request_key' => $requestKey,
            'note' => $note,
        ], [
            'quantity' => ['required', 'integer', 'min:1', 'max:999'],
            'request_key' => [
                'required',
                'string',
                'regex:/\A[A-Za-z0-9_-]{8,64}\z/',
            ],
            'note' => ['nullable', 'string', 'max:500'],
        ])->validate();

        $note = $note !== null ? trim($note) : null;

        if ($note === '') {
            $note = null;
        }

        return $this->parentTransaction(
            $request,
            $organizationId,
            function (
                Organization $organization,
                User $actor
            ) use (
                $request,
                $organizationId,
                $studentId,
                $variantId,
                $quantity,
                $requestKey,
                $note
            ) {
                $this->guardians->requireLinkedStudent(
                    $actor,
                    $organizationId,
                    $studentId
                );

                $existing = AcademyEquipmentEnquiry::query()
                    ->forOrganization($organizationId)
                    ->where('requested_by', $actor->id)
                    ->where('request_key', $requestKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    abort_unless(
                        $existing->student_id === $studentId
                        && $existing->variant_id === $variantId
                        && $existing->quantity === $quantity
                        && $existing->parent_note === $note,
                        409
                    );

                    return $existing;
                }

                $variant = $this->variant(
                    $organizationId,
                    $variantId
                );

                $enquiry = new AcademyEquipmentEnquiry;

                $enquiry->forceFill([
                    'organization_id' => $organizationId,
                    'student_id' => $studentId,
                    'variant_id' => $variantId,
                    'requested_by' => $actor->id,
                    'reference' => (string) Str::uuid(),
                    'request_key' => $requestKey,
                    'status' => 'submitted',
                    'product_name' => $variant->product_name,
                    'variant_name' => $variant->variant_name,
                    'sku' => $variant->sku,
                    'size' => $variant->size,
                    'color' => $variant->color,
                    'quantity' => $quantity,
                    'currency' => 'MYR',
                    'parent_note' => $note,
                    'submitted_at_utc' => now('UTC'),
                    'quote_version' => 0,
                ])->saveOrFail();

                $this->record(
                    $request,
                    $actor,
                    $enquiry,
                    'submitted'
                );

                return $enquiry;
            }
        );
    }

    public function quote(
        Request $request,
        int $organizationId,
        int $id,
        int $unitMinor,
        string $validUntil,
        int $expectedVersion,
        ?string $note = null
    ): AcademyEquipmentEnquiry {
        $this->enabled();

        return $this->management->write(
            $request,
            $organizationId,
            'store.manage-orders',
            true,
            function (
                Organization $organization,
                User $actor
            ) use (
                $request,
                $organizationId,
                $id,
                $unitMinor,
                $validUntil,
                $expectedVersion,
                $note
            ) {
                $this->enabled();

                abort_unless(
                    (int) $organization->id === $organizationId,
                    403
                );

                $today = CarbonImmutable::now(
                    $organization->timezone
                )->toDateString();

                Validator::make([
                    'unit_minor' => $unitMinor,
                    'valid_until' => $validUntil,
                    'note' => $note,
                ], [
                    'unit_minor' => [
                        'required', 'integer', 'min:1', 'max:99999999',
                    ],
                    'valid_until' => [
                        'required', 'date_format:Y-m-d',
                    ],
                    'note' => ['nullable', 'string', 'max:500'],
                ])->validate();

                if ($validUntil < $today) {
                    throw ValidationException::withMessages([
                        'valid_until' => 'Quote expiry must not be in the past.',
                    ]);
                }

                $enquiry = AcademyEquipmentEnquiry::query()
                    ->forOrganization($organizationId)
                    ->whereKey($id)
                    ->lockForUpdate()
                    ->first();

                abort_unless($enquiry, 404);

                abort_unless(
                    in_array(
                        $enquiry->status,
                        ['submitted', 'quoted'],
                        true
                    )
                    && $enquiry->quote_version === $expectedVersion,
                    409
                );

                $this->variant(
                    $organizationId,
                    $enquiry->variant_id
                );

                $parent = User::query()
                    ->whereKey($enquiry->requested_by)
                    ->first();

                abort_unless($parent, 403);

                $this->guardians->requireLinkedStudent(
                    $parent,
                    $organizationId,
                    $enquiry->student_id
                );

                $before = $this->snapshot($enquiry);

                $action = $enquiry->status === 'quoted'
                    ? 'requote'
                    : 'quoted';

                $enquiry->forceFill([
                    'status' => 'quoted',
                    'quoted_by' => $actor->id,
                    'quoted_unit_minor' => $unitMinor,
                    'quoted_total_minor' => $unitMinor * $enquiry->quantity,
                    'quote_valid_until' => $validUntil,
                    'quote_note' => $note,
                    'quote_version' => $expectedVersion + 1,
                    'quoted_at_utc' => now('UTC'),
                ])->saveOrFail();

                $this->record(
                    $request,
                    $actor,
                    $enquiry,
                    $action,
                    $before
                );

                return $enquiry;
            }
        );
    }

    public function respond(
        Request $request,
        int $organizationId,
        int $id,
        int $expectedVersion,
        string $decision
    ): AcademyEquipmentEnquiry {
        return $this->parentTransaction(
            $request,
            $organizationId,
            function (
                Organization $organization,
                User $actor
            ) use (
                $request,
                $organizationId,
                $id,
                $expectedVersion,
                $decision
            ) {
                $enquiry = $this->owned(
                    $actor,
                    $organizationId,
                    $id
                );

                abort_unless(
                    in_array($decision, ['accepted', 'declined'], true)
                    && $enquiry->status === 'quoted'
                    && $enquiry->quote_version === $expectedVersion,
                    409
                );

                if ($decision === 'accepted') {
                    $today = CarbonImmutable::now(
                        $organization->timezone
                    )->toDateString();

                    abort_unless(
                        $enquiry->quote_valid_until >= $today
                        && $enquiry->quoted_unit_minor > 0
                        && $enquiry->quoted_total_minor
                            === $enquiry->quoted_unit_minor * $enquiry->quantity,
                        409
                    );

                    $this->variant(
                        $organizationId,
                        $enquiry->variant_id
                    );
                }

                $before = $this->snapshot($enquiry);

                $enquiry->forceFill([
                    'status' => $decision,
                    'responded_at_utc' => now('UTC'),
                ])->saveOrFail();

                $this->record(
                    $request,
                    $actor,
                    $enquiry,
                    $decision,
                    $before
                );

                return $enquiry;
            }
        );
    }

    public function cancel(
        Request $request,
        int $organizationId,
        int $id
    ): AcademyEquipmentEnquiry {
        return $this->parentTransaction(
            $request,
            $organizationId,
            function (
                Organization $organization,
                User $actor
            ) use ($request, $organizationId, $id) {
                $enquiry = $this->owned(
                    $actor,
                    $organizationId,
                    $id
                );

                abort_unless(
                    in_array(
                        $enquiry->status,
                        ['submitted', 'quoted'],
                        true
                    ),
                    409
                );

                $before = $this->snapshot($enquiry);

                $enquiry->forceFill([
                    'status' => 'cancelled',
                    'cancelled_at_utc' => now('UTC'),
                ])->saveOrFail();

                $this->record(
                    $request,
                    $actor,
                    $enquiry,
                    'cancelled',
                    $before
                );

                return $enquiry;
            }
        );
    }

    public function detail(
        Request $request,
        int $organizationId,
        int $id
    ): AcademyEquipmentEnquiry {
        return $this->parentTransaction(
            $request,
            $organizationId,
            fn (Organization $organization, User $actor) => $this->owned($actor, $organizationId, $id)
        );
    }
}
