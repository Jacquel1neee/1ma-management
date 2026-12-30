<?php

namespace Tests\Feature\Authorization;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\User;
use App\Services\AcademyEquipmentCatalogService;
use App\Services\AcademyEquipmentInventoryService;
use App\Services\OrganizationContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class AcademyEquipmentManagementTest extends TestCase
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

    public function test_owner_creates_category(): void
    {
        $category = $this->category($this->actorRequest());

        $this->assertSame('dobok', $category->code);
        $this->assertEquals($this->org(), $category->organization_id);
    }

    public function test_admin_creates_category(): void
    {
        $category = $this->category($this->actorRequest('admin'));

        $this->assertSame('Dobok', $category->name);
    }

    public function test_parent_cannot_create_category(): void
    {
        $request = $this->actorRequest('parent');

        $this->blocked(fn () => $this->category($request));
    }

    public function test_coach_cannot_create_category(): void
    {
        $request = $this->actorRequest('coach');

        $this->blocked(fn () => $this->category($request));
    }

    public function test_equipment_feature_lock(): void
    {
        $request = $this->actorRequest();

        config(['equipment.management_enabled' => false]);

        $this->blocked(fn () => $this->category($request), 404);
    }

    public function test_foreign_organization_is_blocked(): void
    {
        $request = $this->actorRequest();

        $this->blocked(fn () => $this->catalog()->createCategory(
            $request,
            $this->org() + 9999,
            ['name' => 'Foreign', 'code' => 'foreign']
        ));
    }

    public function test_stale_role_is_blocked(): void
    {
        $request = $this->actorRequest();

        $request->attributes->set('active_role', 'admin');

        $this->blocked(fn () => $this->category($request));
    }

    public function test_duplicate_category_code_rejected(): void
    {
        $request = $this->actorRequest();

        $this->category($request);

        $this->expectException(
            ValidationException::class
        );

        $this->category($request);
    }

    public function test_new_product_is_draft(): void
    {
        [, , $product] = $this->productFixture();

        $this->assertSame('draft', $product->status);
    }

    public function test_owner_creates_variant(): void
    {
        [, , , $variant] = $this->variantFixture();

        $this->assertSame('DOBOK-140', $variant->sku);
        $this->assertSame(12000, $variant->price_minor);
        $this->assertSame(7000, $variant->cost_minor);
        $this->assertSame(0, $variant->stock_on_hand);
    }

    public function test_admin_cannot_create_priced_variant(): void
    {
        [, , $product] = $this->productFixture();

        $admin = $this->actorRequest('admin');

        $this->blocked(fn () => $this->catalog()->createVariant(
            $admin,
            $this->org(),
            $product->id,
            $this->variantData()
        ));
    }

    public function test_admin_cannot_update_price(): void
    {
        [, , , $variant] = $this->variantFixture();

        $admin = $this->actorRequest('admin');

        $this->blocked(fn () => $this->catalog()->updatePricing(
            $admin,
            $this->org(),
            $variant->id,
            ['price_minor' => 1]
        ));

        $this->assertSame(12000, $variant->fresh()->price_minor);
    }

    public function test_owner_updates_price_and_cost(): void
    {
        [$request, , , $variant] = $this->variantFixture();

        $updated = $this->catalog()->updatePricing(
            $request,
            $this->org(),
            $variant->id,
            [
                'price_minor' => 13500,
                'cost_minor' => 8000,
            ]
        );

        $this->assertSame(13500, $updated->price_minor);
        $this->assertSame(8000, $updated->cost_minor);
    }

    public function test_duplicate_sku_rejected(): void
    {
        [$request, , $product] = $this->variantFixture();

        $this->expectException(
            ValidationException::class
        );

        $this->catalog()->createVariant(
            $request,
            $this->org(),
            $product->id,
            $this->variantData(['sku' => 'DOBOK-140'])
        );
    }

    public function test_negative_price_rejected(): void
    {
        [$request, , $product] = $this->productFixture();

        $this->expectException(
            ValidationException::class
        );

        $this->catalog()->createVariant(
            $request,
            $this->org(),
            $product->id,
            $this->variantData(['price_minor' => -1])
        );
    }

    public function test_untrusted_initial_stock_is_ignored(): void
    {
        [$request, , $product] = $this->productFixture();

        $variant = $this->catalog()->createVariant(
            $request,
            $this->org(),
            $product->id,
            $this->variantData([
                'stock_on_hand' => 9999,
                'stock_reserved' => 5000,
                'organization_id' => 9999,
            ])
        );

        $this->assertSame(0, $variant->stock_on_hand);
        $this->assertSame(0, $variant->stock_reserved);
        $this->assertEquals($this->org(), $variant->organization_id);
    }

    public function test_product_without_variant_cannot_publish(): void
    {
        [$request, , $product] = $this->productFixture();

        $this->expectException(
            ValidationException::class
        );

        $this->catalog()->publish(
            $request,
            $this->org(),
            $product->id
        );
    }

    public function test_owner_publishes_product(): void
    {
        [$request, , $product] = $this->variantFixture();

        $published = $this->catalog()->publish(
            $request,
            $this->org(),
            $product->id
        );

        $this->assertSame('published', $published->status);
    }

    public function test_owner_archives_product(): void
    {
        [$request, , $product] = $this->variantFixture();

        $archived = $this->catalog()->archive(
            $request,
            $this->org(),
            $product->id
        );

        $this->assertSame('archived', $archived->status);
    }

    public function test_owner_stock_in(): void
    {
        [$request, , , $variant] = $this->variantFixture();

        $movement = $this->stockIn($request, $variant);

        $this->assertSame(10, $movement->stock_after);
        $this->assertSame(10, $variant->fresh()->stock_on_hand);
    }

    public function test_admin_can_receive_stock(): void
    {
        [, , , $variant] = $this->variantFixture();

        $admin = $this->actorRequest('admin');

        $this->stockIn($admin, $variant);

        $this->assertSame(10, $variant->fresh()->stock_on_hand);
    }

    public function test_parent_cannot_change_stock(): void
    {
        [, , , $variant] = $this->variantFixture();

        $parent = $this->actorRequest('parent');

        $this->blocked(
            fn () => $this->stockIn($parent, $variant)
        );
    }

    public function test_stock_out(): void
    {
        [$request, , , $variant] = $this->variantFixture();

        $this->stockIn($request, $variant);

        $this->inventory()->move(
            $request,
            $this->org(),
            $variant->id,
            'stock_out',
            3,
            'delivery-out-001',
            'Training equipment issued'
        );

        $this->assertSame(7, $variant->fresh()->stock_on_hand);
    }

    public function test_duplicate_stock_request_is_idempotent(): void
    {
        [$request, , , $variant] = $this->variantFixture();

        $first = $this->stockIn($request, $variant);
        $second = $this->stockIn($request, $variant);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(10, $variant->fresh()->stock_on_hand);

        $this->assertDatabaseCount(
            'academy_equipment_stock_movements',
            1
        );
    }

    public function test_conflicting_reference_is_blocked(): void
    {
        [$request, , , $variant] = $this->variantFixture();

        $this->stockIn($request, $variant);

        $this->blocked(
            fn () => $this->stockIn($request, $variant, 20),
            409
        );

        $this->assertSame(10, $variant->fresh()->stock_on_hand);
    }

    public function test_insufficient_stock_is_blocked(): void
    {
        [$request, , , $variant] = $this->variantFixture();

        try {
            $this->inventory()->move(
                $request,
                $this->org(),
                $variant->id,
                'stock_out',
                1,
                'invalid-out',
                'Invalid removal'
            );

            $this->fail('Insufficient stock was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('quantity', $exception->errors());
        }

        $this->assertSame(0, $variant->fresh()->stock_on_hand);

        $this->assertDatabaseCount(
            'academy_equipment_stock_movements',
            0
        );
    }

    public function test_manual_operation_cannot_release_order_stock(): void
    {
        [$request, , , $variant] = $this->variantFixture();

        $this->expectException(
            ValidationException::class
        );

        $this->inventory()->move(
            $request,
            $this->org(),
            $variant->id,
            'release',
            1,
            'invalid-release',
            'Unauthorized release'
        );
    }

    public function test_manual_operation_cannot_fulfil_order(): void
    {
        [$request, , , $variant] = $this->variantFixture();

        $this->expectException(
            ValidationException::class
        );

        $this->inventory()->move(
            $request,
            $this->org(),
            $variant->id,
            'fulfil',
            1,
            'invalid-fulfil',
            'Unauthorized fulfilment'
        );
    }

    public function test_admin_inventory_excludes_financial_fields(): void
    {
        $this->variantFixture();

        $admin = $this->actorRequest('admin');

        $row = $this->inventory()->inventory(
            $admin,
            $this->org()
        )->first();

        $this->assertNotNull($row);

        $this->assertArrayNotHasKey(
            'cost_minor',
            $row->getAttributes()
        );

        $this->assertArrayNotHasKey(
            'price_minor',
            $row->getAttributes()
        );
    }

    public function test_low_stock_indicator(): void
    {
        [$request] = $this->variantFixture();

        $row = $this->inventory()->inventory(
            $request,
            $this->org()
        )->first();

        $this->assertTrue($row->is_low_stock);
        $this->assertSame(0, $row->available_stock);
    }

    public function test_inventory_history_is_recorded(): void
    {
        [$request, , , $variant] = $this->variantFixture();

        $this->stockIn($request, $variant);

        $history = $this->inventory()->history(
            $request,
            $this->org(),
            $variant->id
        );

        $this->assertSame(1, $history->total());
        $this->assertSame(10, $history->first()->stock_delta);
    }

    public function test_stock_movement_audit_recorded(): void
    {
        [$request, , , $variant] = $this->variantFixture();

        $this->stockIn($request, $variant);

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->org(),
            'module' => 'equipment',
            'action' => 'stock_moved',
        ]);
    }

    public function test_audit_failure_rolls_back_inventory(): void
    {
        [$request, , , $variant] = $this->variantFixture();

        config(['audit.modules.equipment.actions' => []]);

        try {
            $this->stockIn($request, $variant);

            $this->fail('Audit failure was ignored.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString(
                'audit',
                strtolower($exception->getMessage())
            );
        }

        $this->assertSame(0, $variant->fresh()->stock_on_hand);

        $this->assertDatabaseCount(
            'academy_equipment_stock_movements',
            0
        );
    }
}
