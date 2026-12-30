<?php

namespace App\Services;

use App\Models\AcademyEquipmentCategory;
use App\Models\AcademyEquipmentOrder;
use App\Models\AcademyEquipmentOrderItem;
use App\Models\AcademyEquipmentProduct;
use App\Models\AcademyEquipmentStockMovement;
use App\Models\AcademyEquipmentVariant;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AcademyEquipmentOrderService
{
    public function __construct(
        private OrganizationAuthorization $permissions,
        private OrganizationStaffAuthorization $staff,
        private OrganizationWriteTransaction $transactions,
        private AcademyGradingGuardianAccess $guardians,
        private AcademyEquipmentStockCalculator $calculator,
        private AuditLogService $audit
    ) {}

    private function authorize(
        Request $request,
        int $org
    ): User {
        abort_unless(
            config('equipment.store_enabled', false)
            && config('equipment.orders_enabled', false),
            404
        );

        abort_unless(
            config('organization.authorization_enabled', false)
            && $request === app('request')
            && $request->hasSession()
            && $request->user() instanceof User
            && ! $request->session()->exists(
                config('platform.session_key')
            )
            && $request->attributes->get('organization_id') === $org
            && $request->attributes->get('active_role') === 'parent',
            403
        );

        $actor = User::query()
            ->whereKey($request->user()->getKey())
            ->first();

        abort_unless(
            $actor
            && $actor->is_active
            && ! $actor->must_change_password
            && ! $actor->isDeveloper()
            && $this->staff->organizationId($actor) === $org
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

        foreach ([
            'academy_equipment_categories',
            'academy_equipment_products',
            'academy_equipment_variants',
            'academy_equipment_stock_movements',
            'academy_equipment_orders',
            'academy_equipment_order_items',
        ] as $table) {
            abort_unless(Schema::hasTable($table), 503);
        }

        return $actor;
    }

    private function run(
        Request $request,
        int $org,
        Closure $operation
    ): mixed {
        $actor = $this->authorize($request, $org);

        return $this->transactions->run(
            $actor,
            function ($organization, $freshActor) use (
                $request,
                $actor,
                $org,
                $operation
            ) {
                $current = $this->authorize($request, $org);

                abort_unless(
                    (int) $organization->id === $org
                    && (int) $current->id === (int) $actor->id
                    && (int) $freshActor->id === (int) $actor->id
                    && $this->permissions->allows(
                        $freshActor,
                        $request->session(),
                        'store.purchase'
                    ),
                    403
                );

                return $operation($freshActor);
            }
        );
    }

    private function normalize(array $cart): array
    {
        if (! array_is_list($cart)) {
            throw ValidationException::withMessages([
                'cart' => 'Invalid shopping cart.',
            ]);
        }

        $validated = Validator::make(
            ['cart' => $cart],
            [
                'cart' => ['required', 'array', 'min:1', 'max:100'],
                'cart.*' => ['required', 'array:variant_id,quantity'],
                'cart.*.variant_id' => [
                    'required', 'integer', 'min:1', 'distinct',
                ],
                'cart.*.quantity' => [
                    'required', 'integer', 'min:1', 'max:2147483647',
                ],
            ]
        )->validate();

        $normalized = [];

        foreach ($validated['cart'] as $row) {
            $id = (int) $row['variant_id'];

            if (isset($normalized[$id])) {
                throw ValidationException::withMessages([
                    'cart' => 'Duplicate product variant.',
                ]);
            }

            $normalized[$id] = (int) $row['quantity'];
        }

        ksort($normalized, SORT_NUMERIC);

        return $normalized;
    }

    private function prepare(
        int $org,
        array $cart
    ): array {
        $lines = [];
        $variants = [];

        $total = 0;
        $quantity = 0;

        foreach ($cart as $variantId => $count) {
            $variant = AcademyEquipmentVariant::forOrganization($org)
                ->whereKey($variantId)
                ->where('is_active', true)
                ->where('currency', 'MYR')
                ->lockForUpdate()
                ->firstOrFail();

            $product = AcademyEquipmentProduct::forOrganization($org)
                ->whereKey($variant->product_id)
                ->where('status', 'published')
                ->lockForUpdate()
                ->firstOrFail();

            AcademyEquipmentCategory::forOrganization($org)
                ->whereKey($product->category_id)
                ->where('is_active', true)
                ->lockForUpdate()
                ->firstOrFail();

            try {
                $available = $this->calculator->available(
                    $variant->stock_on_hand,
                    $variant->stock_reserved
                );

                if ($available < $count) {
                    throw new \DomainException(
                        'Insufficient available stock.'
                    );
                }

                $lineTotal = $this->calculator->lineTotal(
                    $variant->price_minor,
                    $count
                );
            } catch (\DomainException $exception) {
                throw ValidationException::withMessages([
                    'cart' => $exception->getMessage(),
                ]);
            }

            if (
                $total > 99999999 - $lineTotal
                || $quantity > 2147483647 - $count
            ) {
                throw ValidationException::withMessages([
                    'cart' => 'Order exceeds the supported limit.',
                ]);
            }

            $total += $lineTotal;
            $quantity += $count;

            $variants[$variantId] = $variant;

            $lines[] = [
                'variant_id' => $variantId,
                'product_name' => $product->name,
                'variant_name' => $variant->name,
                'sku' => $variant->sku,
                'size' => $variant->size,
                'color' => $variant->color,
                'quantity' => $count,
                'unit_price_minor' => $variant->price_minor,
                'line_total_minor' => $lineTotal,
                'currency' => 'MYR',
            ];
        }

        return [
            'lines' => $lines,
            'variants' => $variants,
            'total_minor' => $total,
            'total_quantity' => $quantity,
            'currency' => 'MYR',
        ];
    }

    public function preview(
        Request $request,
        int $org,
        int $studentId,
        array $cart
    ): array {
        return $this->run(
            $request,
            $org,
            function ($actor) use ($org, $studentId, $cart) {
                $this->guardians->requireLinkedStudent(
                    $actor,
                    $org,
                    $studentId
                );

                $quote = $this->prepare(
                    $org,
                    $this->normalize($cart)
                );

                unset($quote['variants']);

                return $quote;
            }
        );
    }

    public function place(
        Request $request,
        int $org,
        int $studentId,
        array $cart,
        string $requestKey,
        int $expectedTotal
    ): AcademyEquipmentOrder {
        return $this->run(
            $request,
            $org,
            function ($actor) use (
                $request,
                $org,
                $studentId,
                $cart,
                $requestKey,
                $expectedTotal
            ) {
                $this->guardians->requireLinkedStudent(
                    $actor,
                    $org,
                    $studentId
                );

                $key = strtolower(trim($requestKey));

                Validator::make([
                    'request_key' => $key,
                    'expected_total' => $expectedTotal,
                ], [
                    'request_key' => [
                        'required',
                        'string',
                        'min:8',
                        'max:100',
                        'regex:/\A[a-z0-9][a-z0-9._-]*\z/',
                    ],
                    'expected_total' => [
                        'required', 'integer', 'min:0', 'max:99999999',
                    ],
                ])->validate();

                $normalized = $this->normalize($cart);

                $existing = AcademyEquipmentOrder::forOrganization($org)
                    ->where('ordered_by', $actor->id)
                    ->where('request_key', $key)
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    $previous = AcademyEquipmentOrderItem::forOrganization($org)
                        ->where('order_id', $existing->id)
                        ->orderBy('variant_id')
                        ->lockForUpdate()
                        ->get()
                        ->mapWithKeys(
                            fn ($item) => [
                                (int) $item->variant_id => (int) $item->quantity,
                            ]
                        )->all();

                    abort_unless(
                        $existing->student_id === $studentId
                        && $existing->total_minor === $expectedTotal
                        && $previous === $normalized,
                        409
                    );

                    return $existing;
                }

                $quote = $this->prepare($org, $normalized);

                if ($quote['total_minor'] !== $expectedTotal) {
                    throw ValidationException::withMessages([
                        'cart' => 'The total has changed. Review the current prices.',
                    ]);
                }

                $order = new AcademyEquipmentOrder;

                $order->forceFill([
                    'organization_id' => $org,
                    'student_id' => $studentId,
                    'ordered_by' => $actor->id,
                    'order_number' => (string) Str::uuid(),
                    'request_key' => $key,
                    'status' => 'reserved',
                    'currency' => 'MYR',
                    'total_minor' => $quote['total_minor'],
                    'total_quantity' => $quote['total_quantity'],
                    'reserved_at_utc' => now('UTC'),
                ])->saveOrFail();

                foreach ($quote['lines'] as $line) {
                    $item = new AcademyEquipmentOrderItem;

                    $item->forceFill($line + [
                        'organization_id' => $org,
                        'order_id' => $order->id,
                    ])->saveOrFail();

                    $this->moveReservation(
                        $request,
                        $actor,
                        $order,
                        $item,
                        $quote['variants'][$line['variant_id']],
                        'reserve'
                    );
                }

                $this->audit->record(
                    module: 'equipment',
                    action: 'order_reserved',
                    actor: $actor,
                    subject: $order,
                    newValues: [
                        'order_id' => $order->id,
                        'student_id' => $studentId,
                        'status' => 'reserved',
                        'total_quantity' => $order->total_quantity,
                        'item_count' => count($quote['lines']),
                        'currency' => 'MYR',
                    ],
                    request: $request,
                    organizationId: $org
                );

                return $order;
            }
        );
    }

    private function moveReservation(
        Request $request,
        User $actor,
        AcademyEquipmentOrder $order,
        AcademyEquipmentOrderItem $item,
        AcademyEquipmentVariant $variant,
        string $type
    ): void {
        $org = $order->organization_id;

        abort_unless(
            in_array($type, ['reserve', 'release'], true)
            && $item->organization_id === $org
            && $item->order_id === (int) $order->id
            && $item->variant_id === (int) $variant->id
            && (int) $variant->organization_id === $org,
            409
        );

        $prefix = 'order:'.$order->id.':'.$item->id.':';

        if ($type === 'release') {
            $original = AcademyEquipmentStockMovement::forOrganization($org)
                ->where('variant_id', $variant->id)
                ->where('reference_key', $prefix.'reserve')
                ->where('movement_type', 'reserve')
                ->lockForUpdate()
                ->first();

            abort_unless(
                $original
                && $original->reserved_delta === $item->quantity
                && $original->stock_delta === 0,
                409
            );
        }

        abort_if(
            AcademyEquipmentStockMovement::forOrganization($org)
                ->where('reference_key', $prefix.$type)
                ->exists(),
            409
        );

        $balance = $this->calculator->calculate(
            $variant->stock_on_hand,
            $variant->stock_reserved,
            $type,
            $item->quantity
        );

        $variant->forceFill([
            'stock_on_hand' => $balance['stock_after'],
            'stock_reserved' => $balance['reserved_after'],
        ])->saveOrFail();

        $movement = new AcademyEquipmentStockMovement;

        $movement->forceFill([
            'organization_id' => $org,
            'variant_id' => $variant->id,
            'movement_type' => $type,
            'stock_delta' => $balance['stock_delta'],
            'reserved_delta' => $balance['reserved_delta'],
            'stock_before' => $balance['stock_before'],
            'stock_after' => $balance['stock_after'],
            'reserved_before' => $balance['reserved_before'],
            'reserved_after' => $balance['reserved_after'],
            'reference_key' => $prefix.$type,
            'reason' => $type === 'reserve'
                ? 'Equipment order reservation'
                : 'Equipment order cancellation',
            'created_by' => $actor->id,
        ])->saveOrFail();

        $this->audit->record(
            module: 'equipment',
            action: $type === 'reserve'
                ? 'order_stock_reserved'
                : 'order_stock_released',
            actor: $actor,
            subject: $movement,
            oldValues: [
                'reserved_before' => $balance['reserved_before'],
            ],
            newValues: [
                'order_id' => $order->id,
                'variant_id' => $variant->id,
                'movement_id' => $movement->id,
                'reserved_after' => $balance['reserved_after'],
                'reserved_delta' => $balance['reserved_delta'],
            ],
            request: $request,
            organizationId: $org
        );
    }

    public function cancel(
        Request $request,
        int $org,
        int $orderId,
        string $reason
    ): AcademyEquipmentOrder {
        return $this->run(
            $request,
            $org,
            function ($actor) use (
                $request,
                $org,
                $orderId,
                $reason
            ) {
                $order = AcademyEquipmentOrder::forOrganization($org)
                    ->whereKey($orderId)
                    ->where('ordered_by', $actor->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $this->guardians->requireLinkedStudent(
                    $actor,
                    $org,
                    $order->student_id
                );

                if ($order->status === 'cancelled') {
                    return $order;
                }

                abort_unless(
                    $order->status === 'reserved'
                    && $order->invoice_id === null,
                    409
                );

                $reason = trim($reason);

                Validator::make(
                    ['reason' => $reason],
                    ['reason' => ['required', 'string', 'max:500']]
                )->validate();

                $items = AcademyEquipmentOrderItem::forOrganization($org)
                    ->where('order_id', $order->id)
                    ->orderBy('variant_id')
                    ->lockForUpdate()
                    ->get();

                abort_unless(
                    $items->isNotEmpty()
                    && (int) $items->sum('quantity') === $order->total_quantity
                    && (int) $items->sum('line_total_minor') === $order->total_minor,
                    409
                );

                foreach ($items as $item) {
                    $variant = AcademyEquipmentVariant::forOrganization($org)
                        ->whereKey($item->variant_id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    $this->moveReservation(
                        $request,
                        $actor,
                        $order,
                        $item,
                        $variant,
                        'release'
                    );
                }

                $order->forceFill([
                    'status' => 'cancelled',
                    'cancelled_by' => $actor->id,
                    'cancelled_at_utc' => now('UTC'),
                    'cancellation_reason' => $reason,
                ])->saveOrFail();

                $this->audit->record(
                    module: 'equipment',
                    action: 'order_cancelled',
                    actor: $actor,
                    subject: $order,
                    oldValues: ['status' => 'reserved'],
                    newValues: [
                        'order_id' => $order->id,
                        'student_id' => $order->student_id,
                        'status' => 'cancelled',
                        'total_quantity' => $order->total_quantity,
                    ],
                    request: $request,
                    organizationId: $org
                );

                return $order;
            }
        );
    }

    public function detail(
        Request $request,
        int $org,
        int $orderId
    ): array {
        return $this->run(
            $request,
            $org,
            function ($actor) use ($org, $orderId) {
                $order = AcademyEquipmentOrder::forOrganization($org)
                    ->whereKey($orderId)
                    ->where('ordered_by', $actor->id)
                    ->firstOrFail();

                $this->guardians->requireLinkedStudent(
                    $actor,
                    $org,
                    $order->student_id
                );

                $items = AcademyEquipmentOrderItem::forOrganization($org)
                    ->where('order_id', $order->id)
                    ->orderBy('id')
                    ->get();

                return [
                    'order' => $order,
                    'items' => $items,
                ];
            }
        );
    }
}
