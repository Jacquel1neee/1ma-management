<?php

namespace Tests\Feature\Authorization;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademyEquipmentCatalogService;
use App\Services\AcademyEquipmentInventoryService;
use App\Services\AcademyEquipmentOrderService;
use App\Services\OrganizationContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class AcademyEquipmentOrderTest extends TestCase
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

    public function test_cart_preview_uses_current_price(): void
    {
        $f = $this->orderFixture();

        $quote = $this->orders()->preview(
            $f['request'],
            $this->org(),
            $f['student']->id,
            $this->cart($f)
        );

        $this->assertSame(24000, $quote['total_minor']);
        $this->assertSame(2, $quote['total_quantity']);
        $this->assertSame('MYR', $quote['currency']);
        $this->assertArrayNotHasKey('variants', $quote);
        $this->assertArrayNotHasKey('cost_minor', $quote['lines'][0]);
    }

    public function test_preview_does_not_reserve_stock(): void
    {
        $f = $this->orderFixture();

        $this->orders()->preview(
            $f['request'],
            $this->org(),
            $f['student']->id,
            $this->cart($f)
        );

        $this->assertSame(0, $f['variant']->fresh()->stock_reserved);
        $this->assertDatabaseCount('academy_equipment_orders', 0);
    }

    public function test_parent_places_order(): void
    {
        $f = $this->orderFixture();

        $order = $this->placeOrder($f);

        $this->assertSame('reserved', $order->status);
        $this->assertSame(24000, $order->total_minor);
        $this->assertSame(2, $order->total_quantity);
        $this->assertSame((int) $f['parent']->id, $order->ordered_by);
        $this->assertNull($order->invoice_id);
    }

    public function test_order_reserves_without_removing_physical_stock(): void
    {
        $f = $this->orderFixture();

        $this->placeOrder($f, 3);

        $variant = $f['variant']->fresh();

        $this->assertSame(10, $variant->stock_on_hand);
        $this->assertSame(3, $variant->stock_reserved);
    }

    public function test_snapshot_preserves_product_information(): void
    {
        $f = $this->orderFixture();

        $order = $this->placeOrder($f);

        $this->assertDatabaseHas('academy_equipment_order_items', [
            'order_id' => $order->id,
            'sku' => 'DOBOK-140',
            'size' => '140',
            'color' => 'White',
            'unit_price_minor' => 12000,
            'line_total_minor' => 24000,
        ]);
    }

    public function test_later_price_change_preserves_order_snapshot(): void
    {
        $f = $this->orderFixture();

        $order = $this->placeOrder($f);

        $owner = $this->actorRequest();

        $this->catalog()->updatePricing(
            $owner,
            $this->org(),
            $f['variant']->id,
            ['price_minor' => 15000]
        );

        $this->assertSame(24000, $order->fresh()->total_minor);

        $this->assertDatabaseHas('academy_equipment_order_items', [
            'order_id' => $order->id,
            'unit_price_minor' => 12000,
        ]);
    }

    public function test_duplicate_submission_returns_same_order(): void
    {
        $f = $this->orderFixture();

        $first = $this->placeOrder($f);
        $second = $this->placeOrder($f);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(2, $f['variant']->fresh()->stock_reserved);

        $this->assertDatabaseCount('academy_equipment_orders', 1);
        $this->assertDatabaseCount('academy_equipment_order_items', 1);
    }

    public function test_same_reference_different_quantity_blocked(): void
    {
        $f = $this->orderFixture();

        $this->placeOrder($f);

        $this->blocked(
            fn () => $this->placeOrder($f, 3),
            409
        );

        $this->assertSame(2, $f['variant']->fresh()->stock_reserved);
    }

    public function test_insufficient_stock_rejected(): void
    {
        $f = $this->orderFixture(1);

        $this->invalidOrder(fn () => $this->placeOrder($f, 2));

        $this->assertDatabaseCount('academy_equipment_orders', 0);
        $this->assertSame(0, $f['variant']->fresh()->stock_reserved);
    }

    public function test_existing_reservations_prevent_overselling(): void
    {
        $f = $this->orderFixture();

        $this->placeOrder($f, 8);

        $this->invalidOrder(
            fn () => $this->placeOrder($f, 3, 'order-test-002')
        );

        $this->assertSame(8, $f['variant']->fresh()->stock_reserved);
        $this->assertDatabaseCount('academy_equipment_orders', 1);
    }

    public function test_zero_stock_is_rejected(): void
    {
        $f = $this->orderFixture(0);

        $this->invalidOrder(fn () => $this->placeOrder($f));
    }

    public function test_zero_quantity_is_rejected(): void
    {
        $f = $this->orderFixture();

        $this->invalidOrder(fn () => $this->placeOrder($f, 0));
    }

    public function test_duplicate_variant_in_cart_is_rejected(): void
    {
        $f = $this->orderFixture();

        $cart = array_merge($this->cart($f), $this->cart($f));

        $this->invalidOrder(fn () => $this->orders()->preview(
            $f['request'],
            $this->org(),
            $f['student']->id,
            $cart
        ));
    }

    public function test_client_price_injection_is_blocked(): void
    {
        $f = $this->orderFixture();

        $cart = $this->cart($f);

        $cart[0]['price_minor'] = 1;

        $this->invalidOrder(fn () => $this->orders()->place(
            $f['request'],
            $this->org(),
            $f['student']->id,
            $cart,
            'forged-price-001',
            2
        ));

        $this->assertDatabaseCount('academy_equipment_orders', 0);
    }

    public function test_changed_total_requires_reconfirmation(): void
    {
        $f = $this->orderFixture();

        $this->invalidOrder(fn () => $this->orders()->place(
            $f['request'],
            $this->org(),
            $f['student']->id,
            $this->cart($f),
            'stale-total-001',
            20000
        ));

        $this->assertSame(0, $f['variant']->fresh()->stock_reserved);
    }

    public function test_unlinked_student_is_blocked(): void
    {
        $f = $this->orderFixture();

        $f['student'] = $this->makeStudent();

        $this->blocked(fn () => $this->placeOrder($f));
    }

    public function test_revoked_guardian_is_blocked(): void
    {
        $f = $this->orderFixture();

        DB::table('guardian_student')
            ->where('guardian_id', $f['guardian'])
            ->update(['portal_access_enabled' => false]);

        $this->blocked(fn () => $this->placeOrder($f));
    }

    public function test_wrong_organization_is_blocked(): void
    {
        $f = $this->orderFixture();

        $this->blocked(fn () => $this->orders()->place(
            $f['request'],
            $this->org() + 9999,
            $f['student']->id,
            $this->cart($f),
            'wrong-org-001',
            24000
        ));
    }

    public function test_admin_cannot_purchase_as_parent(): void
    {
        $f = $this->orderFixture();

        $f['request'] = $this->actorRequest('admin');

        $this->blocked(fn () => $this->placeOrder($f));
    }

    public function test_parent_can_cancel_uninvoiced_order(): void
    {
        $f = $this->orderFixture();

        $order = $this->placeOrder($f);

        $cancelled = $this->orders()->cancel(
            $f['request'],
            $this->org(),
            $order->id,
            'Wrong size'
        );

        $this->assertSame('cancelled', $cancelled->status);
        $this->assertSame(0, $f['variant']->fresh()->stock_reserved);
        $this->assertSame(10, $f['variant']->fresh()->stock_on_hand);
    }

    public function test_repeat_cancel_releases_stock_only_once(): void
    {
        $f = $this->orderFixture();

        $order = $this->placeOrder($f);

        foreach ([1, 2] as $attempt) {
            $this->orders()->cancel(
                $f['request'],
                $this->org(),
                $order->id,
                'Wrong size'
            );
        }

        $this->assertSame(0, $f['variant']->fresh()->stock_reserved);

        $this->assertSame(
            1,
            DB::table('academy_equipment_stock_movements')
                ->where('movement_type', 'release')
                ->count()
        );
    }

    public function test_invoiced_order_cannot_be_cancelled_directly(): void
    {
        $f = $this->orderFixture();

        $order = $this->placeOrder($f);

        DB::table('academy_equipment_orders')
            ->where('id', $order->id)
            ->update(['invoice_id' => 123456]);

        $this->blocked(
            fn () => $this->orders()->cancel(
                $f['request'],
                $this->org(),
                $order->id,
                'Cancel'
            ),
            409
        );

        $this->assertSame(2, $f['variant']->fresh()->stock_reserved);
    }

    public function test_other_parent_cannot_read_order(): void
    {
        $f = $this->orderFixture();

        $order = $this->placeOrder($f);

        $other = $this->actorRequest('parent');

        $this->expectException(
            ModelNotFoundException::class
        );

        $this->orders()->detail(
            $other,
            $this->org(),
            $order->id
        );
    }

    public function test_other_parent_cannot_cancel_order(): void
    {
        $f = $this->orderFixture();

        $order = $this->placeOrder($f);

        $other = $this->actorRequest('parent');

        $this->expectException(
            ModelNotFoundException::class
        );

        $this->orders()->cancel(
            $other,
            $this->org(),
            $order->id,
            'Unauthorized cancellation'
        );
    }

    public function test_revoked_parent_cannot_cancel_order(): void
    {
        $f = $this->orderFixture();

        $order = $this->placeOrder($f);

        DB::table('guardian_student')
            ->where('guardian_id', $f['guardian'])
            ->update(['portal_access_enabled' => false]);

        $this->blocked(fn () => $this->orders()->cancel(
            $f['request'],
            $this->org(),
            $order->id,
            'Cancelled'
        ));

        $this->assertSame(2, $f['variant']->fresh()->stock_reserved);
    }

    public function test_archived_product_cannot_be_ordered(): void
    {
        $f = $this->orderFixture();

        DB::table('academy_equipment_products')
            ->where('id', $f['product']->id)
            ->update(['status' => 'archived']);

        $this->expectException(
            ModelNotFoundException::class
        );

        $this->placeOrder($f);
    }

    public function test_order_audit_created(): void
    {
        $f = $this->orderFixture();

        $this->placeOrder($f);

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->org(),
            'module' => 'equipment',
            'action' => 'order_reserved',
        ]);
    }

    public function test_cancellation_audit_created(): void
    {
        $f = $this->orderFixture();

        $order = $this->placeOrder($f);

        $this->orders()->cancel(
            $f['request'],
            $this->org(),
            $order->id,
            'Changed size'
        );

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->org(),
            'module' => 'equipment',
            'action' => 'order_cancelled',
        ]);
    }

    public function test_audit_failure_rolls_back_reservation(): void
    {
        $f = $this->orderFixture();

        config(['audit.modules.equipment.actions' => []]);

        try {
            $this->placeOrder($f);

            $this->fail('Audit failure was ignored.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString(
                'audit',
                strtolower($exception->getMessage())
            );
        }

        $this->assertDatabaseCount('academy_equipment_orders', 0);
        $this->assertDatabaseCount('academy_equipment_order_items', 0);
        $this->assertSame(0, $f['variant']->fresh()->stock_reserved);
    }

    public function test_store_feature_lock(): void
    {
        $f = $this->orderFixture();

        config(['equipment.store_enabled' => false]);

        $this->blocked(fn () => $this->placeOrder($f), 404);
    }

    public function test_order_feature_lock(): void
    {
        $f = $this->orderFixture();

        config(['equipment.orders_enabled' => false]);

        $this->blocked(fn () => $this->placeOrder($f), 404);
    }
}
