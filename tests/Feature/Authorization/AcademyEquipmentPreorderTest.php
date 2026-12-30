<?php

namespace Tests\Feature\Authorization;

use App\Models\AcademyEquipmentEnquiry;
use App\Models\AcademyEquipmentPreorder;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademyEquipmentCatalogService;
use App\Services\AcademyEquipmentEnquiryService;
use App\Services\AcademyEquipmentInventoryService;
use App\Services\AcademyEquipmentOrderService;
use App\Services\AcademyEquipmentPreorderService;
use App\Services\OrganizationContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class AcademyEquipmentPreorderTest extends TestCase
{
    private Organization $academy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->beforeRefreshingDatabase();
        if (DB::transactionLevel() !== 0 || DB::connection()->getPdo()->query('PRAGMA database_list')->fetchColumn(2) !== '') {
            throw new \RuntimeException('A fresh in-memory SQLite connection is required.');
        }
        $this->artisan('migrate', ['--database' => 'sqlite', '--no-interaction' => true])->assertExitCode(0);
        Storage::fake('local');

        $this->seed(RolePermissionSeeder::class);

        config([
            'organization.authorization_enabled' => true,
            'organization.switching_enabled' => false,
            'organization.staff_routes_enabled' => false,
            'platform.monitoring_enabled' => false,
        ]);

        $this->academy = Organization::query()
            ->where('slug', '1ma-sungai-long')
            ->firstOrFail();

        $this->withoutVite();

        config([
            'equipment.store_enabled' => true,
            'equipment.orders_enabled' => true,
        ]);

        config(['equipment.management_enabled' => true]);

        $this->academy->forceFill([
            'timezone' => 'Asia/Kuala_Lumpur',
        ])->saveOrFail();

    }

    protected function beforeRefreshingDatabase(): void
    {
        if (
            ! $this->app->environment('testing')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || DB::connection()->getDriverName()
                !== 'sqlite'
            || DB::connection()->getDatabaseName()
                !== ':memory:'
        ) {
            throw new \RuntimeException(
                'Grading tests require SQLite memory isolation.'
            );
        }
    }

    private function assign(
        User $user,
        Organization $academy,
        string $role
    ): void {
        $membership = OrganizationMembership::query()
            ->where('organization_id', $academy->id)
            ->where('user_id', $user->id)
            ->first();

        if (! $membership) {
            $membership = new OrganizationMembership;

            $membership->forceFill([
                'organization_id' => $academy->id,
                'user_id' => $user->id,
                'is_active' => true,
            ])->saveOrFail();
        }

        $assignment = new OrganizationUserRole;

        $assignment->forceFill([
            'membership_id' => $membership->id,
            'role_id' => Role::findByName($role, 'web')->id,
        ])->saveOrFail();
    }

    private function loginAs(
        string $role = 'owner'
    ): User {
        $user = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $this->assign($user, $this->academy, $role);

        $this->actingAs($user)->withSession([
            OrganizationContext::SESSION_KEY => [
                'user_id' => $user->id,
                'organization_id' => $this->academy->id,
            ],
            config('active-role.session_key') => [
                'user_id' => $user->id,
                'role' => $role,
            ],
        ]);

        return $user;
    }

    private function participantRequest(
        User $user,
        string $role
    ): Request {
        $request = app('request');

        $request->setUserResolver(
            fn () => $user
        );

        $request->setLaravelSession(
            app('session.store')
        );

        $request->session()->put(
            OrganizationContext::SESSION_KEY,
            [
                'user_id' => $user->id,
                'organization_id' => $this->academy->id,
            ]
        );

        $request->session()->put(
            config('active-role.session_key'),
            [
                'user_id' => $user->id,
                'role' => $role,
            ]
        );

        $request->attributes->set(
            'organization_id',
            (int) $this->academy->id
        );

        $request->attributes->set('active_role', $role);

        return $request;
    }

    private function catalog()
    {
        return app(AcademyEquipmentCatalogService::class);
    }

    private function inventory()
    {
        return app(AcademyEquipmentInventoryService::class);
    }

    private function actorRequest(string $role = 'owner')
    {
        $actor = $this->loginAs($role);

        return $this->participantRequest($actor, $role);
    }

    private function org(): int
    {
        return (int) $this->academy->id;
    }

    private function category($request)
    {
        return $this->catalog()->createCategory(
            $request,
            $this->org(),
            [
                'name' => 'Dobok',
                'name_zh' => '道服',
                'code' => 'DOBOK',
            ]
        );
    }

    private function productFixture(): array
    {
        $request = $this->actorRequest();

        $category = $this->category($request);

        $product = $this->catalog()->createProduct(
            $request,
            $this->org(),
            [
                'category_id' => $category->id,
                'name' => 'GTF Training Dobok',
                'name_zh' => 'GTF 训练道服',
            ]
        );

        return [$request, $category, $product];
    }

    private function variantData(array $changes = []): array
    {
        return array_replace([
            'sku' => 'dobok-140',
            'name' => 'Size 140',
            'size' => '140',
            'color' => 'White',
            'price_minor' => 12000,
            'cost_minor' => 7000,
            'low_stock_threshold' => 3,
        ], $changes);
    }

    private function variantFixture(): array
    {
        [$request, $category, $product] = $this->productFixture();

        $variant = $this->catalog()->createVariant(
            $request,
            $this->org(),
            $product->id,
            $this->variantData()
        );

        return [$request, $category, $product, $variant];
    }

    private function blocked(callable $operation, int $status = 403): void
    {
        try {
            $operation();

            $this->fail('Unauthorized operation succeeded.');
        } catch (
            HttpExceptionInterface $e
        ) {
            $this->assertSame($status, $e->getStatusCode());
        }
    }

    private function stockIn($request, $variant, int $quantity = 10)
    {
        return $this->inventory()->move(
            $request,
            $this->org(),
            $variant->id,
            'stock_in',
            $quantity,
            'delivery-001',
            'Supplier delivery'
        );
    }

    private function makeStudent(
        ?Organization $academy = null
    ): Student {
        $student = new Student;

        $student->forceFill([
            'organization_id' => ($academy ?? $this->academy)->id,
            'student_code' => 'ATT-'.Str::upper(Str::random(12)),
            'name' => 'Attendance Student',
            'belt_rank' => 'white',
            'status' => 'active',
            'joined_at' => '2026-12-01',
        ])->saveOrFail();

        return $student;
    }

    private function orders()
    {
        return app(AcademyEquipmentOrderService::class);
    }

    private function orderFixture(int $stock = 10): array
    {
        [$request, $category, $product, $variant] = $this->variantFixture();

        $this->catalog()->publish(
            $request,
            $this->org(),
            $product->id
        );

        if ($stock > 0) {
            $this->stockIn($request, $variant, $stock);
        }

        $student = $this->makeStudent();

        $parent = $this->loginAs('parent');

        $guardian = DB::table('guardians')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->org(),
            'user_id' => $parent->id,
            'name' => 'Equipment Parent',
            'phone' => '0100000011',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('guardian_student')->insert([
            'organization_id' => $this->org(),
            'guardian_id' => $guardian,
            'student_id' => $student->id,
            'relationship' => 'parent',
            'is_primary_contact' => true,
            'is_emergency_contact' => false,
            'portal_access_enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $request = $this->participantRequest($parent, 'parent');

        return compact(
            'request',
            'parent',
            'guardian',
            'student',
            'product',
            'variant'
        );
    }

    private function cart(array $f, int $quantity = 2): array
    {
        return [[
            'variant_id' => $f['variant']->id,
            'quantity' => $quantity,
        ]];
    }

    private function placeOrder(
        array $f,
        int $quantity = 2,
        string $key = 'order-test-001'
    ) {
        return $this->orders()->place(
            $f['request'],
            $this->org(),
            $f['student']->id,
            $this->cart($f, $quantity),
            $key,
            12000 * $quantity
        );
    }

    private function invalidOrder(callable $operation): void
    {
        try {
            $operation();

            $this->fail('Invalid order was accepted.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
    }

    private function enquiryService(): AcademyEquipmentEnquiryService
    {
        return app(AcademyEquipmentEnquiryService::class);
    }

    private function enquiryFixture(): array
    {
        config([
            'equipment.enquiries_enabled' => false, 'equipment.preorders_enabled' => true,
            'equipment.store_enabled' => true,
            'equipment.management_enabled' => true,
        ]);

        $f = $this->orderFixture();

        $variant = $f['variant'];
        $student = $f['student'];

        $f['variant_id'] = is_object($variant)
            ? (int) $variant->id
            : (int) $variant;

        $f['student_id'] = is_object($student)
            ? (int) $student->id
            : (int) $student;

        DB::table('academy_equipment_variants')
            ->where('organization_id', $this->org())
            ->where('id', $f['variant_id'])
            ->update([
                'stock_on_hand' => 0,
                'stock_reserved' => 0,
            ]);

        return $f;
    }

    private function enquiryParent(array $f): Request
    {
        $this->actingAs($f['parent']);

        return $this->participantRequest($f['parent'], 'parent');
    }

    private function submitEnquiry(
        array $f,
        int $quantity = 2,
        string $key = 'enquiry-test-001'
    ): AcademyEquipmentEnquiry {
        return $this->enquiryService()->submit(
            $this->enquiryParent($f),
            $this->org(),
            $f['student_id'],
            $f['variant_id'],
            $quantity,
            $key,
            'Please check supplier availability.'
        );
    }

    private function quoteEnquiry(
        int $id,
        int $version = 0,
        int $amount = 8500
    ): AcademyEquipmentEnquiry {
        $this->actorRequest('owner');

        return $this->enquiryService()->quote(
            app('request'),
            $this->org(),
            $id,
            $amount,
            now('Asia/Kuala_Lumpur')->addDays(7)->toDateString(),
            $version
        );
    }

    private function fixedService(): AcademyEquipmentPreorderService
    {
        return app(AcademyEquipmentPreorderService::class);
    }

    private function fixedCart(array $f, int $quantity = 2): array
    {
        return [[
            'variant_id' => $f['variant_id'],
            'quantity' => $quantity,
        ]];
    }

    private function fixedPreview(array $f, int $quantity = 2): array
    {
        return $this->fixedService()->preview(
            $this->enquiryParent($f),
            $this->org(),
            $f['student_id'],
            $this->fixedCart($f, $quantity)
        );
    }

    private function fixedPlace(
        array $f,
        int $quantity = 2,
        string $key = 'preorder-test-001'
    ): AcademyEquipmentPreorder {
        $summary = $this->fixedPreview($f, $quantity);

        return $this->fixedService()->place(
            $this->enquiryParent($f),
            $this->org(),
            $f['student_id'],
            $this->fixedCart($f, $quantity),
            $key,
            $summary['total_minor'],
            $summary['price_fingerprint']
        );
    }

    public function test_zero_stock_fixed_price_purchase(): void
    {
        $f = $this->enquiryFixture();

        $order = $this->fixedPlace($f);

        $this->assertSame('pending_payment', $order->status);
        $this->assertSame(24000, $order->total_minor);
        $this->assertSame('MYR', $order->currency);
        $this->assertSame(2, $order->total_quantity);
    }

    public function test_no_enquiry_or_quote_required(): void
    {
        $f = $this->enquiryFixture();

        $this->fixedPlace($f);

        $this->assertDatabaseCount('academy_equipment_enquiries', 0);
    }

    public function test_no_inventory_reservation(): void
    {
        $f = $this->enquiryFixture();

        $before = DB::table(
            'academy_equipment_stock_movements'
        )->count();

        $this->fixedPlace($f);

        $this->assertDatabaseHas('academy_equipment_variants', [
            'id' => $f['variant_id'],
            'stock_on_hand' => 0,
            'stock_reserved' => 0,
        ]);

        $this->assertDatabaseCount(
            'academy_equipment_stock_movements',
            $before
        );
    }

    public function test_catalog_selling_price_is_used(): void
    {
        $f = $this->enquiryFixture();

        $summary = $this->fixedPreview($f, 3);

        $this->assertSame(
            12000,
            $summary['items'][0]['unit_price_minor']
        );

        $this->assertSame(36000, $summary['total_minor']);
    }

    public function test_supplier_cost_is_hidden(): void
    {
        $f = $this->enquiryFixture();

        $summary = $this->fixedPreview($f);

        $this->assertArrayNotHasKey(
            'cost_minor',
            $summary['items'][0]
        );

        $this->assertArrayNotHasKey(
            'stock_on_hand',
            $summary['items'][0]
        );
    }

    public function test_price_injection_is_rejected(): void
    {
        $f = $this->enquiryFixture();

        $cart = $this->fixedCart($f);
        $cart[0]['price_minor'] = 1;

        $this->expectException(
            ValidationException::class
        );

        $this->fixedService()->preview(
            $this->enquiryParent($f),
            $this->org(),
            $f['student_id'],
            $cart
        );
    }

    public function test_false_expected_total_is_rejected(): void
    {
        $f = $this->enquiryFixture();

        $summary = $this->fixedPreview($f);

        $this->expectException(
            ValidationException::class
        );

        $this->fixedService()->place(
            $this->enquiryParent($f),
            $this->org(),
            $f['student_id'],
            $this->fixedCart($f),
            'invalid-total-001',
            1,
            $summary['price_fingerprint']
        );
    }

    public function test_price_change_requires_reconfirmation(): void
    {
        $f = $this->enquiryFixture();

        $summary = $this->fixedPreview($f);

        DB::table(
            'academy_equipment_variants'
        )->where('id', $f['variant_id'])
            ->update(['price_minor' => 15000]);

        $this->expectException(
            ValidationException::class
        );

        $this->fixedService()->place(
            $this->enquiryParent($f),
            $this->org(),
            $f['student_id'],
            $this->fixedCart($f),
            'stale-price-001',
            $summary['total_minor'],
            $summary['price_fingerprint']
        );
    }

    public function test_previous_order_price_is_preserved(): void
    {
        $f = $this->enquiryFixture();

        $order = $this->fixedPlace($f);

        DB::table(
            'academy_equipment_variants'
        )->where('id', $f['variant_id'])
            ->update(['price_minor' => 15000]);

        $this->assertSame(
            24000,
            $order->fresh()->total_minor
        );

        $this->assertDatabaseHas(
            'academy_equipment_preorder_items',
            [
                'preorder_id' => $order->id,
                'unit_price_minor' => 12000,
                'line_total_minor' => 24000,
            ]
        );
    }

    public function test_duplicate_submission_returns_same_order(): void
    {
        $f = $this->enquiryFixture();

        $first = $this->fixedPlace($f);
        $second = $this->fixedPlace($f);

        $this->assertSame($first->id, $second->id);

        $this->assertDatabaseCount(
            'academy_equipment_preorders',
            1
        );
    }

    public function test_same_reference_changed_quantity_is_rejected(): void
    {
        $f = $this->enquiryFixture();

        $this->fixedPlace($f);

        $this->blocked(
            fn () => $this->fixedPlace($f, 3),
            409
        );
    }

    public function test_zero_quantity_is_rejected(): void
    {
        $f = $this->enquiryFixture();

        $this->expectException(
            ValidationException::class
        );

        $this->fixedPreview($f, 0);
    }

    public function test_duplicate_variant_is_rejected(): void
    {
        $f = $this->enquiryFixture();

        $cart = $this->fixedCart($f);
        $cart[] = $cart[0];

        $this->expectException(
            ValidationException::class
        );

        $this->fixedService()->preview(
            $this->enquiryParent($f),
            $this->org(),
            $f['student_id'],
            $cart
        );
    }

    public function test_unlinked_student_is_blocked(): void
    {
        $f = $this->enquiryFixture();

        $f['student_id'] = 99999999;

        $this->blocked(
            fn () => $this->fixedPreview($f),
            403
        );
    }

    public function test_missing_product_is_blocked(): void
    {
        $f = $this->enquiryFixture();

        $f['variant_id'] = 99999999;

        $this->blocked(
            fn () => $this->fixedPreview($f),
            404
        );
    }

    public function test_inactive_variant_is_blocked(): void
    {
        $f = $this->enquiryFixture();

        DB::table(
            'academy_equipment_variants'
        )->where('id', $f['variant_id'])
            ->update(['is_active' => false]);

        $this->blocked(
            fn () => $this->fixedPreview($f),
            404
        );
    }

    public function test_parent_can_view_own_preorder(): void
    {
        $f = $this->enquiryFixture();

        $order = $this->fixedPlace($f);

        $detail = $this->fixedService()->detail(
            $this->enquiryParent($f),
            $this->org(),
            $order->id
        );

        $this->assertSame($order->id, $detail['order']->id);
        $this->assertCount(1, $detail['items']);
    }

    public function test_revoked_guardian_cannot_view_order(): void
    {
        $f = $this->enquiryFixture();

        $order = $this->fixedPlace($f);

        DB::table('guardian_student')
            ->where('organization_id', $this->org())
            ->where('student_id', $f['student_id'])
            ->update(['portal_access_enabled' => false]);

        $this->blocked(
            fn () => $this->fixedService()->detail(
                $this->enquiryParent($f),
                $this->org(),
                $order->id
            ),
            403
        );
    }

    public function test_parent_can_cancel_uninvoiced_preorder(): void
    {
        $f = $this->enquiryFixture();

        $order = $this->fixedPlace($f);

        $cancelled = $this->fixedService()->cancel(
            $this->enquiryParent($f),
            $this->org(),
            $order->id
        );

        $this->assertSame('cancelled', $cancelled->status);
    }

    public function test_invoiced_preorder_cannot_be_cancelled_directly(): void
    {
        $f = $this->enquiryFixture();

        $order = $this->fixedPlace($f);

        $order->forceFill([
            'invoice_id' => 123456,
        ])->saveOrFail();

        $this->blocked(
            fn () => $this->fixedService()->cancel(
                $this->enquiryParent($f),
                $this->org(),
                $order->id
            ),
            409
        );
    }

    public function test_preorder_does_not_post_payment(): void
    {
        $f = $this->enquiryFixture();

        $before = DB::table(
            'academy_payments'
        )->count();

        $this->fixedPlace($f);

        $this->assertDatabaseCount(
            'academy_payments',
            $before
        );
    }

    public function test_preorder_is_audited(): void
    {
        $f = $this->enquiryFixture();

        $this->fixedPlace($f);

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->org(),
            'module' => 'equipment_preorder',
            'action' => 'placed',
        ]);
    }

    public function test_preorder_feature_lock(): void
    {
        $f = $this->enquiryFixture();

        config(['equipment.preorders_enabled' => false]);

        $this->blocked(
            fn () => $this->fixedPreview($f),
            404
        );
    }
}
