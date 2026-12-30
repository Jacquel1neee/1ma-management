<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AcademyEquipmentPaymentPortal;
use App\Services\AcademyEquipmentPreorderService;
use App\Services\AcademyGradingGuardianAccess;
use App\Services\OrganizationAuthorization;
use App\Services\OrganizationContext;
use App\Services\OrganizationStaffAuthorization;
use App\Services\OrganizationWriteTransaction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AcademyEquipmentStoreController extends Controller
{
    public function __construct(
        private AcademyEquipmentPreorderService $orders,
        private OrganizationAuthorization $permissions,
        private OrganizationContext $organizations,
        private OrganizationStaffAuthorization $staff,
        private OrganizationWriteTransaction $transactions,
        private AcademyGradingGuardianAccess $guardians
    ) {}

    private function context(Request $request, bool $write = false): array
    {
        abort_unless(
            config('organization.authorization_enabled', false)
            && config('equipment.store_enabled', false)
            && config('equipment.preorders_enabled', false),
            404
        );

        abort_unless(
            $request === app('request')
            && $request->hasSession()
            && $request->user() instanceof User
            && ! $request->session()->exists(config('platform.session_key')),
            403
        );

        $actor = $request->user()->fresh();

        abort_unless(
            $actor
            && $actor->is_active
            && ! $actor->must_change_password
            && ! $actor->isDeveloper(),
            403
        );

        $membership = $this->organizations->resolve(
            $actor,
            $request->session()
        );

        abort_unless(
            $membership
            && $membership->is_active
            && $request->attributes->get('active_role') === 'parent'
            && $this->permissions->role(
                $actor,
                $request->session()
            ) === 'parent',
            403
        );

        $org = (int) $membership->organization_id;

        abort_unless(
            $org > 0
            && $request->attributes->get('organization_id') === $org
            && $this->staff->organizationId($actor) === $org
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
            'academy_equipment_products',
            'academy_equipment_categories',
            'academy_equipment_variants',
            'academy_equipment_preorders',
            'academy_equipment_preorder_items',
        ] as $table) {
            abort_unless(Schema::hasTable($table), 503);
        }

        if ($write) {
            $data = $request->validate([
                'organization_id' => ['required', 'integer', 'min:1'],
                'price_minor' => ['prohibited'],
                'total_minor' => ['prohibited'],
                'cost_minor' => ['prohibited'],
                'ordered_by' => ['prohibited'],
                'status' => ['prohibited'],
                'invoice_id' => ['prohibited'],
            ]);

            abort_unless((int) $data['organization_id'] === $org, 403);
        }

        return [$actor, $org];
    }

    private function children(Request $request, User $actor, int $org)
    {
        return $this->transactions->run(
            $actor,
            function ($organization, $fresh) use ($request, $org, $actor) {
                [$current, $currentOrg] = $this->context($request);

                abort_unless(
                    $currentOrg === $org
                    && (int) $organization->id === $org
                    && (int) $fresh->id === (int) $current->id
                    && (int) $actor->id === (int) $fresh->id,
                    403
                );

                $ids = DB::table('guardian_student as link')
                    ->join('guardians as g', function ($join) {
                        $join->on('g.id', '=', 'link.guardian_id')
                            ->on('g.organization_id', '=', 'link.organization_id');
                    })
                    ->join('students as s', function ($join) {
                        $join->on('s.id', '=', 'link.student_id')
                            ->on('s.organization_id', '=', 'link.organization_id');
                    })
                    ->where('link.organization_id', $org)
                    ->where('g.user_id', $fresh->id)
                    ->where('g.is_active', true)
                    ->where('link.portal_access_enabled', true)
                    ->where('s.status', 'active')
                    ->orderBy('s.id')
                    ->pluck('s.id')
                    ->unique();

                $children = collect();

                foreach ($ids as $id) {
                    $student = $this->guardians->requireLinkedStudent(
                        $fresh,
                        $org,
                        (int) $id
                    );

                    $children->put((int) $id, [
                        'id' => (int) $id,
                        'name' => $student->name,
                        'code' => $student->student_code,
                    ]);
                }

                return $children;
            }
        );
    }

    private function availableProducts(int $org)
    {
        return DB::table('academy_equipment_products as p')
            ->join('academy_equipment_categories as c', function ($join) {
                $join->on('c.id', '=', 'p.category_id')
                    ->on('c.organization_id', '=', 'p.organization_id');
            })
            ->where('p.organization_id', $org)
            ->where('p.status', 'published')
            ->where('c.is_active', true)
            ->whereExists(function ($q) {
                $q->selectRaw('1')
                    ->from('academy_equipment_variants as v')
                    ->whereColumn('v.organization_id', 'p.organization_id')
                    ->whereColumn('v.product_id', 'p.id')
                    ->where('v.is_active', true)
                    ->where('v.currency', 'MYR')
                    ->whereBetween('v.price_minor', [1, 99999999]);
            });
    }

    private function equipmentCartKey(int $org, int $actor): string
    {
        return 'equipment_saved_cart_'.$org.'_'.$actor;
    }

    private function savedEquipmentCart(
        Request $request,
        int $org,
        int $actor,
        $children
    ): ?array {
        $key = $this->equipmentCartKey($org, $actor);
        $saved = $request->session()->get($key);

        if (! is_array($saved)) {
            return null;
        }

        if (
            ($saved['organization_id'] ?? null) !== $org
            || ($saved['actor_id'] ?? null) !== $actor
            || ! $children->has($saved['student_id'] ?? 0)
            || ($saved['expires_at'] ?? 0) <= now()->timestamp
            || ! is_array($saved['quantities'] ?? null)
            || ! is_array($saved['items'] ?? null)
        ) {
            $request->session()->forget([
                $key,
                'equipment_checkout_'.$org.'_'.$actor,
            ]);

            return null;
        }

        return $saved;
    }

    private function page(
        Request $request,
        ?array $review = null
    ): View {
        [$actor, $org] = $this->context($request);

        $children = $this->children($request, $actor, $org);

        if ($review !== null) {
            abort_unless($children->has($review['student_id']), 403);
        }

        $products = $this->availableProducts($org)
            ->select([
                'p.id',
                'p.name',
                'p.name_zh',
                'p.description',
                'p.description_zh',
                'c.name as category_name',
            ])
            ->selectRaw(
                'CASE WHEN p.image_path IS NULL THEN 0 ELSE 1 END AS has_image'
            )
            ->orderBy('c.sort_order')
            ->orderBy('p.sort_order')
            ->orderBy('p.id')
            ->paginate(12)
            ->withQueryString();

        $variants = DB::table('academy_equipment_variants')
            ->where('organization_id', $org)
            ->whereIn(
                'product_id',
                $products->getCollection()->pluck('id')->all()
            )
            ->where('is_active', true)
            ->where('currency', 'MYR')
            ->whereBetween('price_minor', [1, 99999999])
            ->orderBy('id')
            ->get([
                'id',
                'product_id',
                'name',
                'size',
                'color',
                'price_minor',
            ])
            ->groupBy('product_id');

        $orders = DB::table('academy_equipment_preorders')
            ->where('organization_id', $org)
            ->where('ordered_by', $actor->id)
            ->whereIn('student_id', $children->keys()->all())
            ->orderByDesc('id')
            ->select([
                'id',
                'student_id',
                'status',
                'total_minor',
                'total_quantity',
                'invoice_id',
                'ordered_at_utc',
            ])
            ->paginate(10, ['*'], 'orders_page')
            ->withQueryString();

        $items = DB::table('academy_equipment_preorder_items')
            ->where('organization_id', $org)
            ->whereIn(
                'preorder_id',
                $orders->getCollection()->pluck('id')->all()
            )
            ->orderBy('id')
            ->get([
                'preorder_id',
                'product_name',
                'variant_name',
                'size',
                'color',
                'quantity',
                'line_total_minor',
            ])
            ->groupBy('preorder_id');

        $paymentStates = [];

        if (config('equipment.finance_enabled', false)) {
            $portal = app(AcademyEquipmentPaymentPortal::class);

            foreach ($orders as $equipmentOrder) {
                $paymentStates[$equipmentOrder->id] = $portal->state(
                    $request,
                    $org,
                    (int) $equipmentOrder->id
                );
            }
        }

        $savedCart = $this->savedEquipmentCart(
            $request,
            $org,
            (int) $actor->id,
            $children
        );

        return view('academy.equipment.store', [
            'storeSavedCart' => $savedCart,
            'equipmentPaymentStates' => $paymentStates,
            'storeOrg' => $org,
            'storeChildren' => $children,
            'storeProducts' => $products,
            'storeVariants' => $variants,
            'storeOrders' => $orders,
            'storeOrderItems' => $items,
            'storeReview' => $review,
        ]);
    }

    public function index(Request $request): View
    {
        return $this->page($request);
    }

    public function preview(Request $request): View|RedirectResponse
    {
        [$actor, $org] = $this->context($request, true);

        $actorId = (int) $actor->id;
        $cartKey = $this->equipmentCartKey($org, $actorId);
        $sessionKey = 'equipment_checkout_'.$org.'_'.$actorId;

        $data = $request->validate([
            'intent' => ['sometimes', 'string', 'in:review,save,clear'],
            'student_id' => ['required', 'integer', 'min:1'],
            'quantities' => ['sometimes', 'array', 'max:500'],
            'quantities.*' => ['nullable', 'integer', 'min:0', 'max:999'],
            'go_page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'cart' => ['prohibited'],
            'price_fingerprint' => ['prohibited'],
            'payment_status' => ['prohibited'],
        ]);

        $studentId = (int) $data['student_id'];
        $intent = $data['intent'] ?? 'review';

        if (isset($data['go_page'])) {
            $intent = 'save';
        }

        $children = $this->children($request, $actor, $org);

        abort_unless($children->has($studentId), 403);

        $saved = $this->savedEquipmentCart(
            $request,
            $org,
            $actorId,
            $children
        );

        if (
            $saved !== null
            && $saved['student_id'] !== $studentId
        ) {
            throw ValidationException::withMessages([
                'cart' => 'Clear the current cart before changing student.',
            ]);
        }

        if ($intent === 'clear') {
            $request->session()->forget([$cartKey, $sessionKey]);

            return redirect()
                ->route('academy.equipment.store')
                ->with('store_success', 'Shopping cart cleared.');
        }

        $quantities = $saved['quantities'] ?? [];

        foreach ($data['quantities'] ?? [] as $id => $quantity) {
            if (! is_int($id) || $id < 1) {
                throw ValidationException::withMessages([
                    'cart' => 'Invalid product option.',
                ]);
            }

            if ((int) $quantity === 0) {
                unset($quantities[$id]);
            } else {
                $quantities[$id] = (int) $quantity;
            }
        }

        if (count($quantities) > 50) {
            throw ValidationException::withMessages([
                'cart' => 'A maximum of 50 product options is allowed.',
            ]);
        }

        $request->session()->forget($sessionKey);

        if ($quantities === []) {
            $request->session()->forget($cartKey);

            if ($intent === 'review') {
                throw ValidationException::withMessages([
                    'cart' => 'Select between 1 and 50 product options.',
                ]);
            }

            return redirect()->route(
                'academy.equipment.store',
                ['page' => $data['go_page'] ?? 1]
            )->with('store_success', 'Shopping cart updated.');
        }

        ksort($quantities);

        $cart = [];

        foreach ($quantities as $id => $quantity) {
            $cart[] = [
                'variant_id' => (int) $id,
                'quantity' => (int) $quantity,
            ];
        }

        $summary = $this->orders->preview(
            $request,
            $org,
            $studentId,
            $cart
        );

        $safeItems = [];

        foreach ($summary['items'] as $item) {
            $safeItems[] = [
                'variant_id' => (int) $item['variant_id'],
                'product_name' => $item['product_name'],
                'variant_name' => $item['variant_name'],
                'size' => $item['size'] ?? null,
                'color' => $item['color'] ?? null,
                'quantity' => (int) $item['quantity'],
                'unit_price_minor' => (int) $item['unit_price_minor'],
                'line_total_minor' => (int) $item['line_total_minor'],
            ];
        }

        $request->session()->put($cartKey, [
            'organization_id' => $org,
            'actor_id' => $actorId,
            'student_id' => $studentId,
            'quantities' => $quantities,
            'items' => $safeItems,
            'total_minor' => (int) $summary['total_minor'],
            'total_quantity' => array_sum($quantities),
            'expires_at' => now()->addHours(2)->timestamp,
        ]);

        if ($intent === 'save') {
            return redirect()
                ->route(
                    'academy.equipment.store',
                    ['page' => $data['go_page'] ?? 1]
                )
                ->with('store_success', 'Shopping cart saved.');
        }

        $review = [
            'organization_id' => $org,
            'actor_id' => $actorId,
            'student_id' => $studentId,
            'cart' => $cart,
            'summary' => $summary,
            'request_key' => (string) Str::uuid(),
            'expires_at' => now()->addMinutes(30)->timestamp,
        ];

        $request->session()->put($sessionKey, $review);

        return $this->page($request, $review);
    }

    public function place(Request $request): RedirectResponse
    {
        [$actor, $org] = $this->context($request, true);

        $data = $request->validate([
            'request_key' => ['required', 'uuid'],
            'confirmation' => ['accepted'],
            'student_id' => ['prohibited'],
            'quantities' => ['prohibited'],
            'cart' => ['prohibited'],
            'expected_total' => ['prohibited'],
            'fingerprint' => ['prohibited'],
        ]);

        $sessionKey = 'equipment_checkout_'.$org.'_'.$actor->id;

        $review = $request->session()->get($sessionKey);

        abort_unless(
            is_array($review)
            && ($review['organization_id'] ?? null) === $org
            && ($review['actor_id'] ?? null) === (int) $actor->id
            && is_string($review['request_key'] ?? null)
            && hash_equals($review['request_key'], $data['request_key']),
            409
        );

        if (($review['expires_at'] ?? 0) <= now()->timestamp) {
            $request->session()->forget($sessionKey);

            return redirect()
                ->route('academy.equipment.store')
                ->withErrors([
                    'cart' => 'Your checkout expired. Please review your items again.',
                ]);
        }

        try {
            $order = $this->orders->place(
                $request,
                $org,
                $review['student_id'],
                $review['cart'],
                $review['request_key'],
                $review['summary']['total_minor'],
                $review['summary']['price_fingerprint']
            );
        } catch (ValidationException $error) {
            $request->session()->forget($sessionKey);

            return redirect()
                ->route('academy.equipment.store')
                ->withErrors($error->errors());
        }

        $request->session()->forget([
            $sessionKey,
            $this->equipmentCartKey($org, (int) $actor->id),
        ]);

        return redirect()
            ->route('academy.equipment.store')
            ->with('store_success', 'Order #'.$order->id.' submitted successfully.');
    }

    public function cancel(
        Request $request,
        int $order
    ): RedirectResponse {
        [$actor, $org] = $this->context($request, true);

        $request->validate([
            'confirmation' => ['accepted'],
        ]);

        $this->orders->cancel($request, $org, $order);

        return redirect()
            ->route('academy.equipment.store')
            ->with('store_success', 'Order cancelled.');
    }

    public function payment(
        Request $request,
        int $order,
        AcademyEquipmentPaymentPortal $portal
    ): RedirectResponse {
        [$actor, $org] = $this->context($request, true);

        abort_unless(config('equipment.finance_enabled', false), 404);

        $data = $request->validate([
            'authorization_id' => ['required', 'integer', 'min:1'],
            'amount' => [
                'required',
                'string',
                'regex:/\A[0-9]{1,6}(?:\.[0-9]{1,2})?\z/',
            ],
            'transferred_on' => ['required', 'date_format:Y-m-d'],
            'transfer_reference' => ['required', 'string', 'max:120'],
            'transfer_completed' => ['required', 'accepted'],
            'previous_submission_id' => ['prohibited'],
            'proof' => [
                'required',
                'file',
                'mimetypes:image/jpeg,image/png,application/pdf',
                'max:10240',
            ],
        ]);

        $portal->submit(
            $request,
            $org,
            $order,
            (int) $data['authorization_id'],
            $data['amount'],
            $data['transferred_on'],
            $data['transfer_reference'],
            $request->file('proof')
        );

        return redirect()
            ->to(route('academy.equipment.store').'#my-orders')
            ->with(
                'store_success',
                'Payment proof submitted. Awaiting recipient verification.'
            );
    }

    public function image(Request $request, int $product)
    {
        [$actor, $org] = $this->context($request);

        abort_unless(
            $this->children($request, $actor, $org)->isNotEmpty(),
            403
        );

        $row = $this->availableProducts($org)
            ->where('p.id', $product)
            ->first(['p.id', 'p.image_path']);

        abort_unless($row, 404);

        $path = (string) $row->image_path;

        abort_unless(
            preg_match(
                '#\Aequipment/'.$org.'/'.$product
                .'/[a-f0-9]{32}\.(jpg|png|webp)\z#',
                $path
            ) === 1,
            404
        );

        $disk = Storage::disk('local');

        abort_unless($disk->exists($path), 404);

        $mime = match (pathinfo($path, PATHINFO_EXTENSION)) {
            'jpg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
        };

        return $disk->response(
            $path,
            basename($path),
            [
                'Content-Type' => $mime,
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'; sandbox",
            ],
            'inline'
        );
    }
}
