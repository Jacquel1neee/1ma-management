<?php

namespace App\Services;

use App\Models\AcademyEquipmentPreorder;
use App\Models\Organization;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AcademyEquipmentPreorderService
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
            config('equipment.preorders_enabled', false)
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

    private function normalizeCart(array $cart): array
    {
        if (
            ! array_is_list($cart)
            || count($cart) < 1
            || count($cart) > 50
        ) {
            throw ValidationException::withMessages([
                'cart' => 'Select between 1 and 50 products.',
            ]);
        }

        $normalized = [];

        foreach ($cart as $item) {
            if (
                ! is_array($item)
                || count($item) !== 2
                || ! isset($item['variant_id'], $item['quantity'])
                || ! is_int($item['variant_id'])
                || ! is_int($item['quantity'])
                || $item['variant_id'] < 1
                || $item['quantity'] < 1
                || $item['quantity'] > 999
                || isset($normalized[$item['variant_id']])
            ) {
                throw ValidationException::withMessages([
                    'cart' => 'Invalid product selection or quantity.',
                ]);
            }

            $normalized[$item['variant_id']] = [
                'variant_id' => $item['variant_id'],
                'quantity' => $item['quantity'],
            ];
        }

        ksort($normalized, SORT_NUMERIC);

        return array_values($normalized);
    }

    private function calculate(
        int $organizationId,
        array $cart
    ): array {
        $lines = [];
        $total = 0;
        $quantity = 0;

        foreach ($cart as $item) {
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
                ->where('v.id', $item['variant_id'])
                ->where('v.is_active', true)
                ->where('v.currency', 'MYR')
                ->where('p.status', 'published')
                ->where('c.is_active', true)
                ->select([
                    'v.id',
                    'v.sku',
                    'v.name as variant_name',
                    'p.name as product_name',
                    'v.size',
                    'v.color',
                    'v.price_minor',
                ])
                ->lockForUpdate()
                ->first();

            abort_unless($variant, 404);

            $price = (int) $variant->price_minor;

            if ($price < 1 || $price > 99999999) {
                throw ValidationException::withMessages([
                    'cart' => 'A valid selling price is required.',
                ]);
            }

            $subtotal = $price * $item['quantity'];

            $total += $subtotal;
            $quantity += $item['quantity'];

            if ($total > 99999999) {
                throw ValidationException::withMessages([
                    'cart' => 'Order exceeds the supported payment amount.',
                ]);
            }

            $lines[] = [
                'variant_id' => (int) $variant->id,
                'product_name' => $variant->product_name,
                'variant_name' => $variant->variant_name,
                'sku' => $variant->sku,
                'size' => $variant->size,
                'color' => $variant->color,
                'quantity' => $item['quantity'],
                'unit_price_minor' => $price,
                'line_total_minor' => $subtotal,
                'currency' => 'MYR',
            ];
        }

        return [
            'items' => $lines,
            'total_minor' => $total,
            'total_quantity' => $quantity,
            'currency' => 'MYR',
            'price_fingerprint' => hash(
                'sha256',
                json_encode($lines, JSON_THROW_ON_ERROR)
            ),
        ];
    }

    public function preview(
        Request $request,
        int $organizationId,
        int $studentId,
        array $cart
    ): array {
        return $this->parentTransaction(
            $request,
            $organizationId,
            function (
                Organization $organization,
                User $actor
            ) use ($organizationId, $studentId, $cart) {
                $this->guardians->requireLinkedStudent(
                    $actor,
                    $organizationId,
                    $studentId
                );

                return $this->calculate(
                    $organizationId,
                    $this->normalizeCart($cart)
                );
            }
        );
    }

    public function place(
        Request $request,
        int $organizationId,
        int $studentId,
        array $cart,
        string $requestKey,
        int $expectedTotal,
        string $expectedFingerprint
    ): AcademyEquipmentPreorder {
        $this->parent($request, $organizationId);

        Validator::make([
            'request_key' => $requestKey,
            'expected_total' => $expectedTotal,
            'fingerprint' => $expectedFingerprint,
        ], [
            'request_key' => [
                'required',
                'regex:/\A[A-Za-z0-9_-]{8,64}\z/',
            ],
            'expected_total' => [
                'required', 'integer', 'min:1',
            ],
            'fingerprint' => [
                'required',
                'regex:/\A[a-f0-9]{64}\z/',
            ],
        ])->validate();

        $cart = $this->normalizeCart($cart);

        $fingerprint = hash(
            'sha256',
            json_encode([
                $studentId,
                $cart,
                $expectedTotal,
                $expectedFingerprint,
            ], JSON_THROW_ON_ERROR)
        );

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
                $cart,
                $requestKey,
                $expectedTotal,
                $expectedFingerprint,
                $fingerprint
            ) {
                $this->guardians->requireLinkedStudent(
                    $actor,
                    $organizationId,
                    $studentId
                );

                $existing = AcademyEquipmentPreorder::query()
                    ->forOrganization($organizationId)
                    ->where('ordered_by', $actor->id)
                    ->where('request_key', $requestKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    abort_unless(
                        hash_equals(
                            $existing->cart_fingerprint,
                            $fingerprint
                        ),
                        409
                    );

                    return $existing;
                }

                $summary = $this->calculate(
                    $organizationId,
                    $cart
                );

                if (
                    $summary['total_minor'] !== $expectedTotal
                    || ! hash_equals(
                        $summary['price_fingerprint'],
                        $expectedFingerprint
                    )
                ) {
                    throw ValidationException::withMessages([
                        'cart' => 'Product details or prices changed. Please review your order again.',
                    ]);
                }

                $order = new AcademyEquipmentPreorder;

                $order->forceFill([
                    'organization_id' => $organizationId,
                    'student_id' => $studentId,
                    'ordered_by' => $actor->id,
                    'reference' => (string) Str::uuid(),
                    'request_key' => $requestKey,
                    'cart_fingerprint' => $fingerprint,
                    'status' => 'pending_payment',
                    'currency' => 'MYR',
                    'total_minor' => $summary['total_minor'],
                    'total_quantity' => $summary['total_quantity'],
                    'ordered_at_utc' => now('UTC'),
                ])->saveOrFail();

                foreach ($summary['items'] as $line) {
                    DB::table('academy_equipment_preorder_items')
                        ->insert(array_merge($line, [
                            'organization_id' => $organizationId,
                            'preorder_id' => $order->id,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]));
                }

                $this->audit->record(
                    module: 'equipment_preorder',
                    action: 'placed',
                    actor: $actor,
                    subject: $order,
                    newValues: [
                        'preorder_id' => $order->id,
                        'student_id' => $studentId,
                        'status' => $order->status,
                        'currency' => 'MYR',
                        'total_quantity' => $order->total_quantity,
                        'item_count' => count($summary['items']),
                        'total_minor' => $order->total_minor,
                    ],
                    request: $request,
                    organizationId: $organizationId
                );

                return $order;
            }
        );
    }

    private function ownedPreorder(
        User $actor,
        int $organizationId,
        int $orderId
    ): AcademyEquipmentPreorder {
        $order = AcademyEquipmentPreorder::query()
            ->forOrganization($organizationId)
            ->where('ordered_by', $actor->id)
            ->whereKey($orderId)
            ->lockForUpdate()
            ->first();

        abort_unless($order, 404);

        $this->guardians->requireLinkedStudent(
            $actor,
            $organizationId,
            $order->student_id
        );

        return $order;
    }

    public function detail(
        Request $request,
        int $organizationId,
        int $orderId
    ): array {
        return $this->parentTransaction(
            $request,
            $organizationId,
            function (
                Organization $organization,
                User $actor
            ) use ($organizationId, $orderId) {
                $order = $this->ownedPreorder(
                    $actor,
                    $organizationId,
                    $orderId
                );

                $items = DB::table(
                    'academy_equipment_preorder_items'
                )
                    ->where('organization_id', $organizationId)
                    ->where('preorder_id', $order->id)
                    ->orderBy('id')
                    ->get();

                return [
                    'order' => $order,
                    'items' => $items,
                ];
            }
        );
    }

    public function cancel(
        Request $request,
        int $organizationId,
        int $orderId
    ): AcademyEquipmentPreorder {
        return $this->parentTransaction(
            $request,
            $organizationId,
            function (
                Organization $organization,
                User $actor
            ) use ($request, $organizationId, $orderId) {
                $order = $this->ownedPreorder(
                    $actor,
                    $organizationId,
                    $orderId
                );

                abort_unless(
                    $order->status === 'pending_payment'
                    && $order->invoice_id === null,
                    409
                );

                $order->forceFill([
                    'status' => 'cancelled',
                    'cancelled_by' => $actor->id,
                    'cancelled_at_utc' => now('UTC'),
                ])->saveOrFail();

                $this->audit->record(
                    module: 'equipment_preorder',
                    action: 'cancelled',
                    actor: $actor,
                    subject: $order,
                    oldValues: [
                        'status' => 'pending_payment',
                    ],
                    newValues: [
                        'preorder_id' => $order->id,
                        'status' => 'cancelled',
                    ],
                    request: $request,
                    organizationId: $organizationId
                );

                return $order;
            }
        );
    }
}
