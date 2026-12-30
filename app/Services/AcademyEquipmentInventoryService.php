<?php

namespace App\Services;

use App\Models\AcademyEquipmentStockMovement;
use App\Models\AcademyEquipmentVariant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AcademyEquipmentInventoryService
{
    public function __construct(
        private AcademyEquipmentAuthorization $authorization,
        private AcademyEquipmentStockCalculator $calculator,
        private AuditLogService $audit
    ) {}

    public function move(
        Request $request,
        int $org,
        int $variantId,
        string $type,
        int $quantity,
        string $reference,
        ?string $reason = null
    ): AcademyEquipmentStockMovement {
        return $this->authorization->write(
            $request,
            $org,
            'store.manage-inventory',
            false,
            function ($organization, $actor) use (
                $request,
                $org,
                $variantId,
                $type,
                $quantity,
                $reference,
                $reason
            ) {
                $reason = trim($reason ?? '');

                $reference = strtolower(trim($reference));

                Validator::make([
                    'type' => $type,
                    'quantity' => $quantity,
                    'reference' => $reference,
                    'reason' => $reason,
                ], [
                    'type' => [
                        'required',
                        Rule::in([
                            'stock_in',
                            'stock_out',
                            'adjustment_in',
                            'adjustment_out',
                        ]),
                    ],
                    'quantity' => [
                        'required', 'integer', 'min:1', 'max:2147483647',
                    ],
                    'reference' => [
                        'required',
                        'string',
                        'max:120',
                        'regex:/\A[a-z0-9][a-z0-9._-]*\z/',
                    ],
                    'reason' => [
                        'required', 'string', 'max:500',
                    ],
                ])->validate();

                $key = 'manual:'.$reference;

                $variant = AcademyEquipmentVariant::forOrganization($org)
                    ->whereKey($variantId)
                    ->lockForUpdate()
                    ->firstOrFail();

                $existing = AcademyEquipmentStockMovement::forOrganization($org)
                    ->where('reference_key', $key)
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    abort_unless(
                        (int) $existing->variant_id === $variantId
                        && (int) $existing->created_by === (int) $actor->id
                        && $existing->movement_type === $type
                        && abs((int) $existing->stock_delta) === $quantity
                        && $existing->reason === $reason,
                        409
                    );

                    return $existing;
                }

                try {
                    $balance = $this->calculator->calculate(
                        $variant->stock_on_hand,
                        $variant->stock_reserved,
                        $type,
                        $quantity
                    );
                } catch (\DomainException $exception) {
                    throw ValidationException::withMessages([
                        'quantity' => $exception->getMessage(),
                    ]);
                }

                $variant->forceFill([
                    'stock_on_hand' => $balance['stock_after'],
                    'stock_reserved' => $balance['reserved_after'],
                ])->saveOrFail();

                $movement = new AcademyEquipmentStockMovement;

                $movement->forceFill([
                    'organization_id' => $organization->id,
                    'variant_id' => $variant->id,
                    'movement_type' => $type,
                    'stock_delta' => $balance['stock_delta'],
                    'reserved_delta' => $balance['reserved_delta'],
                    'stock_before' => $balance['stock_before'],
                    'stock_after' => $balance['stock_after'],
                    'reserved_before' => $balance['reserved_before'],
                    'reserved_after' => $balance['reserved_after'],
                    'reference_key' => $key,
                    'reason' => $reason,
                    'created_by' => $actor->id,
                ])->saveOrFail();

                $this->audit->record(
                    module: 'equipment',
                    action: 'stock_moved',
                    actor: $actor,
                    subject: $movement,
                    oldValues: [
                        'stock_before' => $balance['stock_before'],
                        'reserved_before' => $balance['reserved_before'],
                    ],
                    newValues: [
                        'movement_id' => $movement->id,
                        'variant_id' => $variant->id,
                        'movement_type' => $type,
                        'stock_delta' => $balance['stock_delta'],
                        'reserved_delta' => $balance['reserved_delta'],
                        'stock_after' => $balance['stock_after'],
                        'reserved_after' => $balance['reserved_after'],
                    ],
                    request: $request,
                    organizationId: $org
                );

                return $movement;
            }
        );
    }

    public function history(
        Request $request,
        int $org,
        int $variantId
    ) {
        $this->authorization->authorize(
            $request,
            $org,
            'store.manage-inventory'
        );

        AcademyEquipmentVariant::forOrganization($org)
            ->whereKey($variantId)
            ->firstOrFail(['id']);

        return AcademyEquipmentStockMovement::forOrganization($org)
            ->where('variant_id', $variantId)
            ->orderByDesc('id')
            ->paginate(30, [
                'id',
                'variant_id',
                'movement_type',
                'stock_delta',
                'reserved_delta',
                'stock_before',
                'stock_after',
                'reserved_before',
                'reserved_after',
                'reason',
                'created_at',
            ]);
    }

    public function inventory(Request $request, int $org)
    {
        [, $role] = $this->authorization->authorize(
            $request,
            $org,
            'store.manage-inventory'
        );

        $columns = [
            'id',
            'product_id',
            'sku',
            'name',
            'size',
            'color',
            'stock_on_hand',
            'stock_reserved',
            'low_stock_threshold',
            'is_active',
        ];

        if ($role === 'owner') {
            $columns[] = 'price_minor';
            $columns[] = 'cost_minor';
            $columns[] = 'currency';
        }

        $rows = AcademyEquipmentVariant::forOrganization($org)
            ->orderBy('sku')
            ->paginate(30, $columns);

        foreach ($rows as $row) {
            $row->setAttribute(
                'available_stock',
                $this->calculator->available(
                    $row->stock_on_hand,
                    $row->stock_reserved
                )
            );

            $row->setAttribute(
                'is_low_stock',
                $this->calculator->isLowStock(
                    $row->stock_on_hand,
                    $row->stock_reserved,
                    $row->low_stock_threshold
                )
            );
        }

        return $rows;
    }
}
