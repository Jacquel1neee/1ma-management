<?php

namespace App\Http\Controllers;

use App\Services\AcademyEquipmentAuthorization;
use App\Services\AcademyEquipmentCatalogService;
use App\Services\AcademyEquipmentImageService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AcademyEquipmentCatalogController extends Controller
{
    public function __construct(
        private AcademyEquipmentAuthorization $access,
        private AcademyEquipmentCatalogService $catalog,
        private AcademyEquipmentImageService $images
    ) {}

    private function context(Request $request, bool $write = false): int
    {
        abort_unless(
            config('equipment.management_enabled', false)
            && config('organization.authorization_enabled', false),
            404
        );

        $org = $request->attributes->get('organization_id');

        abort_unless(is_int($org) && $org > 0, 403);

        $this->access->authorize(
            $request,
            $org,
            'store.manage-products',
            true
        );

        if ($write) {
            $data = $request->validate([
                'organization_id' => ['required', 'integer', 'min:1'],
                'cost_minor' => ['prohibited'],
                'price_minor' => ['prohibited'],
                'stock_on_hand' => ['prohibited'],
                'stock_reserved' => ['prohibited'],
                'image_path' => ['prohibited'],
                'created_by' => ['prohibited'],
            ]);

            abort_unless((int) $data['organization_id'] === $org, 403);
        }

        return $org;
    }

    private function price(Request $request): int
    {
        $data = $request->validate([
            'price' => [
                'required',
                'string',
                'regex:/\A(?:0|[1-9][0-9]{0,5})(?:\.[0-9]{1,2})?\z/',
            ],
        ]);

        $parts = explode('.', $data['price'], 2);

        $minor = (int) $parts[0] * 100
            + (int) str_pad($parts[1] ?? '', 2, '0');

        if ($minor < 1 || $minor > 99999999) {
            throw ValidationException::withMessages([
                'price' => 'Enter a selling price between RM 0.01 and RM 999999.99.',
            ]);
        }

        return $minor;
    }

    private function done(string $message): RedirectResponse
    {
        return redirect()
            ->route('academy.equipment.catalog')
            ->with('catalog_success', $message);
    }

    public function index(Request $request): View
    {
        $org = $this->context($request);

        $data = $request->validate([
            'status' => ['nullable', 'in:all,draft,published,archived'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $status = $data['status'] ?? 'all';
        $search = trim($data['q'] ?? '');

        $categories = DB::table('academy_equipment_categories')
            ->where('organization_id', $org)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'name_zh', 'code']);

        $products = DB::table('academy_equipment_products as p')
            ->join('academy_equipment_categories as c', function ($join) {
                $join->on('c.id', '=', 'p.category_id')
                    ->on('c.organization_id', '=', 'p.organization_id');
            })
            ->where('p.organization_id', $org)
            ->when(
                $status !== 'all',
                fn ($q) => $q->where('p.status', $status)
            )
            ->when(
                $search !== '',
                fn ($q) => $q->where(function ($query) use ($search) {
                    $query->where('p.name', 'like', '%'.$search.'%')
                        ->orWhere('p.name_zh', 'like', '%'.$search.'%');
                })
            )
            ->select([
                'p.id',
                'p.name',
                'p.name_zh',
                'p.description',
                'p.description_zh',
                'p.status',
                'c.name as category_name',
            ])
            ->selectRaw(
                'CASE WHEN p.image_path IS NULL THEN 0 ELSE 1 END AS has_image'
            )
            ->orderByDesc('p.id')
            ->paginate(12)
            ->withQueryString();

        $variants = DB::table('academy_equipment_variants')
            ->where('organization_id', $org)
            ->whereIn(
                'product_id',
                $products->getCollection()->pluck('id')->all()
            )
            ->select([
                'id',
                'product_id',
                'name',
                'sku',
                'size',
                'color',
                'price_minor',
                'currency',
                'is_active',
            ])
            ->orderBy('id')
            ->get()
            ->groupBy('product_id');

        $counts = DB::table('academy_equipment_products')
            ->where('organization_id', $org)
            ->selectRaw('status, COUNT(*) AS quantity')
            ->groupBy('status')
            ->pluck('quantity', 'status')
            ->all();

        return view('academy.equipment.catalog', [
            'catalogOrg' => $org,
            'catalogCategories' => $categories,
            'catalogProducts' => $products,
            'catalogVariants' => $variants,
            'catalogCounts' => $counts,
            'catalogStatus' => $status,
            'catalogSearch' => $search,
        ]);
    }

    public function category(Request $request): RedirectResponse
    {
        $org = $this->context($request, true);

        $this->catalog->createCategory(
            $request,
            $org,
            $request->only(['name', 'name_zh', 'code'])
        );

        return $this->done('Category created.');
    }

    public function product(Request $request): RedirectResponse
    {
        $org = $this->context($request, true);

        $this->catalog->createProduct(
            $request,
            $org,
            $request->only([
                'category_id',
                'name',
                'name_zh',
                'description',
                'description_zh',
            ])
        );

        return $this->done('Product draft created.');
    }

    public function variant(
        Request $request,
        int $product
    ): RedirectResponse {
        $org = $this->context($request, true);

        $data = $request->only([
            'sku', 'name', 'size', 'color',
        ]);

        $data['price_minor'] = $this->price($request);
        $data['currency'] = 'MYR';

        $this->catalog->createVariant($request, $org, $product, $data);

        return $this->done('Product option created.');
    }

    public function pricing(
        Request $request,
        int $variant
    ): RedirectResponse {
        $org = $this->context($request, true);

        $this->catalog->updatePricing(
            $request,
            $org,
            $variant,
            [
                'price_minor' => $this->price($request),
                'currency' => 'MYR',
            ]
        );

        return $this->done('Selling price updated.');
    }

    public function publish(
        Request $request,
        int $product
    ): RedirectResponse {
        $org = $this->context($request, true);

        $this->catalog->publish($request, $org, $product);

        return $this->done('Product published.');
    }

    public function archive(
        Request $request,
        int $product
    ): RedirectResponse {
        $org = $this->context($request, true);

        $request->validate([
            'confirmation' => ['accepted'],
        ]);

        $this->catalog->archive($request, $org, $product);

        return $this->done('Product archived.');
    }

    public function upload(
        Request $request,
        int $product
    ): RedirectResponse {
        $org = $this->context($request, true);

        $request->validate([
            'image' => [
                'required',
                'file',
                'max:3072',
                'mimetypes:image/jpeg,image/png,image/webp',
            ],
        ]);

        $this->images->upload(
            $request,
            $org,
            $product,
            $request->file('image')
        );

        return $this->done('Product photo updated.');
    }

    public function image(Request $request, int $product)
    {
        $org = $this->context($request);

        return $this->images->response($request, $org, $product);
    }
}
