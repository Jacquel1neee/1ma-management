<?php

namespace App\Services;

use App\Models\AcademyEquipmentCategory;
use App\Models\AcademyEquipmentProduct;
use App\Models\AcademyEquipmentVariant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AcademyEquipmentCatalogService
{
    public function __construct(
        private AcademyEquipmentAuthorization $authorization,
        private AuditLogService $audit
    ) {}

    public function createCategory(
        Request $request,
        int $org,
        array $input
    ): AcademyEquipmentCategory {
        return $this->authorization->write(
            $request,
            $org,
            'store.manage-products',
            false,
            function ($organization, $actor) use ($request, $input, $org) {
                $data = Validator::make($input, [
                    'name' => ['required', 'string', 'max:120'],
                    'name_zh' => ['nullable', 'string', 'max:120'],
                    'code' => [
                        'required',
                        'string',
                        'max:64',
                        'regex:/\A[A-Za-z0-9][A-Za-z0-9_-]*\z/',
                    ],
                    'sort_order' => [
                        'sometimes', 'integer', 'min:0', 'max:1000000',
                    ],
                ])->validate();

                $data['name'] = trim($data['name']);
                $data['code'] = strtolower($data['code']);

                if (
                    AcademyEquipmentCategory::forOrganization($org)
                        ->where('code', $data['code'])
                        ->exists()
                ) {
                    throw ValidationException::withMessages([
                        'code' => 'Category code already exists.',
                    ]);
                }

                $category = new AcademyEquipmentCategory;

                $category->forceFill($data + [
                    'organization_id' => $organization->id,
                    'created_by' => $actor->id,
                    'is_active' => true,
                ])->saveOrFail();

                $this->audit->record(
                    module: 'equipment',
                    action: 'category_created',
                    actor: $actor,
                    subject: $category,
                    newValues: [
                        'category_id' => $category->id,
                        'name' => $category->name,
                        'code' => $category->code,
                    ],
                    request: $request,
                    organizationId: $org
                );

                return $category;
            }
        );
    }

    public function createProduct(
        Request $request,
        int $org,
        array $input
    ): AcademyEquipmentProduct {
        return $this->authorization->write(
            $request,
            $org,
            'store.manage-products',
            false,
            function ($organization, $actor) use ($request, $input, $org) {
                $data = Validator::make($input, [
                    'category_id' => ['required', 'integer', 'min:1'],
                    'name' => ['required', 'string', 'max:180'],
                    'name_zh' => ['nullable', 'string', 'max:180'],
                    'description' => ['nullable', 'string', 'max:5000'],
                    'description_zh' => ['nullable', 'string', 'max:5000'],
                    'sort_order' => [
                        'sometimes', 'integer', 'min:0', 'max:1000000',
                    ],
                ])->validate();

                $category = AcademyEquipmentCategory::forOrganization($org)
                    ->whereKey($data['category_id'])
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->firstOrFail();

                $data['name'] = trim($data['name']);

                $product = new AcademyEquipmentProduct;

                $product->forceFill($data + [
                    'organization_id' => $organization->id,
                    'created_by' => $actor->id,
                    'status' => 'draft',
                ])->saveOrFail();

                $this->audit->record(
                    module: 'equipment',
                    action: 'product_created',
                    actor: $actor,
                    subject: $product,
                    newValues: [
                        'category_id' => $category->id,
                        'product_id' => $product->id,
                        'name' => $product->name,
                        'status' => 'draft',
                    ],
                    request: $request,
                    organizationId: $org
                );

                return $product;
            }
        );
    }

    public function createVariant(
        Request $request,
        int $org,
        int $productId,
        array $input
    ): AcademyEquipmentVariant {
        return $this->authorization->write(
            $request,
            $org,
            'store.manage-products',
            true,
            function ($organization, $actor) use (
                $request,
                $org,
                $productId,
                $input
            ) {
                $product = AcademyEquipmentProduct::forOrganization($org)
                    ->whereKey($productId)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_if($product->status === 'archived', 409);

                $data = Validator::make($input, [
                    'sku' => [
                        'required',
                        'string',
                        'max:100',
                        'regex:/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/',
                    ],
                    'name' => ['required', 'string', 'max:150'],
                    'size' => ['nullable', 'string', 'max:80'],
                    'color' => ['nullable', 'string', 'max:80'],
                    'price_minor' => [
                        'required', 'integer', 'min:0', 'max:99999999',
                    ],
                    'cost_minor' => [
                        'nullable', 'integer', 'min:0', 'max:99999999',
                    ],
                    'low_stock_threshold' => [
                        'sometimes', 'integer', 'min:0', 'max:2147483647',
                    ],
                    'currency' => ['sometimes', 'in:MYR'],
                ])->validate();

                $data['sku'] = strtoupper($data['sku']);
                $data['name'] = trim($data['name']);

                if (
                    AcademyEquipmentVariant::forOrganization($org)
                        ->where('sku', $data['sku'])
                        ->exists()
                ) {
                    throw ValidationException::withMessages([
                        'sku' => 'SKU already exists.',
                    ]);
                }

                $variant = new AcademyEquipmentVariant;

                $variant->forceFill($data + [
                    'organization_id' => $organization->id,
                    'product_id' => $product->id,
                    'created_by' => $actor->id,
                    'currency' => 'MYR',
                    'stock_on_hand' => 0,
                    'stock_reserved' => 0,
                    'is_active' => true,
                ])->saveOrFail();

                $this->audit->record(
                    module: 'equipment',
                    action: 'variant_created',
                    actor: $actor,
                    subject: $variant,
                    newValues: [
                        'product_id' => $product->id,
                        'variant_id' => $variant->id,
                        'sku' => $variant->sku,
                        'currency' => 'MYR',
                    ],
                    request: $request,
                    organizationId: $org
                );

                return $variant;
            }
        );
    }

    public function updatePricing(
        Request $request,
        int $org,
        int $variantId,
        array $input
    ): AcademyEquipmentVariant {
        return $this->authorization->write(
            $request,
            $org,
            'store.manage-products',
            true,
            function ($organization, $actor) use (
                $org,
                $request,
                $variantId,
                $input
            ) {
                $data = Validator::make($input, [
                    'price_minor' => [
                        'required', 'integer', 'min:0', 'max:99999999',
                    ],
                    'cost_minor' => [
                        'sometimes', 'nullable', 'integer',
                        'min:0', 'max:99999999',
                    ],
                    'currency' => ['sometimes', 'in:MYR'],
                ])->validate();

                $variant = AcademyEquipmentVariant::forOrganization($org)
                    ->whereKey($variantId)
                    ->lockForUpdate()
                    ->firstOrFail();

                $oldPrice = $variant->price_minor;
                $oldCost = $variant->cost_minor;

                $variant->forceFill($data);

                if (! $variant->isDirty()) {
                    return $variant;
                }

                $variant->saveOrFail();

                $this->audit->record(
                    module: 'equipment',
                    action: 'variant_pricing_updated',
                    actor: $actor,
                    subject: $variant,
                    newValues: [
                        'variant_id' => $variant->id,
                        'price_changed' => $oldPrice !== $variant->price_minor,
                        'cost_changed' => $oldCost !== $variant->cost_minor,
                        'currency' => 'MYR',
                    ],
                    request: $request,
                    organizationId: $org
                );

                return $variant;
            }
        );
    }

    public function publish(
        Request $request,
        int $org,
        int $productId
    ): AcademyEquipmentProduct {
        return $this->transition(
            $request,
            $org,
            $productId,
            'published'
        );
    }

    public function archive(
        Request $request,
        int $org,
        int $productId
    ): AcademyEquipmentProduct {
        return $this->transition(
            $request,
            $org,
            $productId,
            'archived'
        );
    }

    private function transition(
        Request $request,
        int $org,
        int $productId,
        string $status
    ): AcademyEquipmentProduct {
        return $this->authorization->write(
            $request,
            $org,
            'store.manage-products',
            true,
            function ($organization, $actor) use (
                $request,
                $org,
                $productId,
                $status
            ) {
                $product = AcademyEquipmentProduct::forOrganization($org)
                    ->whereKey($productId)
                    ->lockForUpdate()
                    ->firstOrFail();

                $old = $product->status;

                if ($status === 'published') {
                    abort_unless($old === 'draft', 409);

                    $category = AcademyEquipmentCategory::forOrganization($org)
                        ->whereKey($product->category_id)
                        ->where('is_active', true)
                        ->lockForUpdate()
                        ->first();

                    abort_unless($category, 409);

                    $variant = AcademyEquipmentVariant::forOrganization($org)
                        ->where('product_id', $product->id)
                        ->where('is_active', true)
                        ->where('currency', 'MYR')
                        ->lockForUpdate()
                        ->first();

                    if (! $variant) {
                        throw ValidationException::withMessages([
                            'variant' => 'Add an active variant before publishing.',
                        ]);
                    }
                } else {
                    abort_unless(
                        in_array($old, ['draft', 'published'], true),
                        409
                    );
                }

                $product->forceFill([
                    'status' => $status,
                ])->saveOrFail();

                $this->audit->record(
                    module: 'equipment',
                    action: $status === 'published'
                        ? 'product_published'
                        : 'product_archived',
                    actor: $actor,
                    subject: $product,
                    oldValues: ['status' => $old],
                    newValues: [
                        'product_id' => $product->id,
                        'status' => $status,
                    ],
                    request: $request,
                    organizationId: $org
                );

                return $product;
            }
        );
    }
}
