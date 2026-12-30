<?php

namespace Tests\Feature\Authorization;

use App\Models\AcademyEquipmentCategory;
use App\Models\AcademyEquipmentProduct;
use App\Models\AcademyEquipmentVariant;
use App\Models\Organization;
use App\Models\User;
use App\Services\AcademyEquipmentStockCalculator;
use Database\Seeders\RolePermissionSeeder;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AcademyEquipmentFoundationTest extends TestCase
{
    private AcademyEquipmentStockCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();

        if (
            ! $this->app->environment('testing')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || DB::connection()->getDriverName() !== 'sqlite'
            || DB::connection()->getDatabaseName() !== ':memory:'
            || DB::connection()->getPdo()
                ->query('PRAGMA database_list')
                ->fetchColumn(2) !== ''
            || (int) DB::connection()->getPdo()
                ->query('PRAGMA foreign_keys')
                ->fetchColumn() !== 1
        ) {
            throw new \RuntimeException(
                'Strict SQLite memory isolation required.'
            );
        }

        $this->calculator = app(
            AcademyEquipmentStockCalculator::class
        );
    }

    private function schemaFixture(): array
    {
        $this->artisan('migrate', [
            '--database' => 'sqlite',
            '--no-interaction' => true,
        ])->assertExitCode(0);

        $this->seed(RolePermissionSeeder::class);

        $academy = Organization::query()
            ->where('slug', '1ma-sungai-long')
            ->firstOrFail();

        $actor = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

        return [$academy, $actor];
    }

    private function catalogFixture(): array
    {
        [$academy, $actor] = $this->schemaFixture();

        $base = [
            'organization_id' => $academy->id,
            'created_by' => $actor->id,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        $category = DB::table('academy_equipment_categories')
            ->insertGetId($base + [
                'name' => 'Dobok',
                'code' => 'dobok',
            ]);

        $product = DB::table('academy_equipment_products')
            ->insertGetId($base + [
                'category_id' => $category,
                'name' => 'GTF Training Dobok',
            ]);

        $variant = DB::table('academy_equipment_variants')
            ->insertGetId($base + [
                'product_id' => $product,
                'sku' => 'DOBOK-140',
                'name' => 'Size 140',
                'size' => '140',
                'price_minor' => 12000,
                'cost_minor' => 7000,
            ]);

        return [$academy, $actor, $category, $product, $variant, $base];
    }

    public function test_equipment_features_disabled_by_default(): void
    {
        foreach ([
            'management_enabled',
            'store_enabled',
            'orders_enabled',
            'finance_enabled',
        ] as $key) {
            $this->assertFalse(config('equipment.'.$key));
        }
    }

    public function test_currency_is_myr(): void
    {
        $this->assertSame('MYR', config('equipment.currency'));
    }

    public function test_equipment_schema_exists(): void
    {
        $this->schemaFixture();

        foreach ([
            'academy_equipment_categories',
            'academy_equipment_products',
            'academy_equipment_variants',
            'academy_equipment_stock_movements',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table));
            $this->assertTrue(Schema::hasColumn($table, 'organization_id'));
        }
    }

    public function test_product_starts_as_draft(): void
    {
        [, , , $product] = $this->catalogFixture();

        $this->assertDatabaseHas('academy_equipment_products', [
            'id' => $product,
            'status' => 'draft',
        ]);
    }

    public function test_variant_starts_with_zero_stock(): void
    {
        [, , , , $variant] = $this->catalogFixture();

        $this->assertDatabaseHas('academy_equipment_variants', [
            'id' => $variant,
            'stock_on_hand' => 0,
            'stock_reserved' => 0,
            'currency' => 'MYR',
        ]);
    }

    public function test_duplicate_sku_is_blocked(): void
    {
        [, , , $product, , $base] = $this->catalogFixture();

        $this->expectException(QueryException::class);

        DB::table('academy_equipment_variants')->insert(
            $base + [
                'product_id' => $product,
                'sku' => 'DOBOK-140',
                'name' => 'Duplicate',
                'price_minor' => 5000,
            ]
        );
    }

    public function test_duplicate_category_code_is_blocked(): void
    {
        [, , , , , $base] = $this->catalogFixture();

        $this->expectException(QueryException::class);

        DB::table('academy_equipment_categories')->insert(
            $base + [
                'code' => 'dobok',
                'name' => 'Duplicate',
            ]
        );
    }

    public function test_cost_is_hidden_from_serialization(): void
    {
        [, , , , $variant] = $this->catalogFixture();

        $model = AcademyEquipmentVariant::query()->findOrFail($variant);

        $this->assertSame(7000, $model->cost_minor);
        $this->assertArrayNotHasKey('cost_minor', $model->toArray());
        $this->assertSame(12000, $model->price_minor);
    }

    public function test_catalog_organization_scope(): void
    {
        [$academy] = $this->catalogFixture();

        $this->assertSame(
            1,
            AcademyEquipmentCategory::forOrganization(
                $academy->id
            )->count()
        );

        $this->assertSame(
            0,
            AcademyEquipmentProduct::forOrganization(
                $academy->id + 9999
            )->count()
        );

        $this->assertSame(
            0,
            AcademyEquipmentVariant::forOrganization(
                $academy->id + 9999
            )->count()
        );
    }

    public function test_missing_product_is_blocked(): void
    {
        [, , , , , $base] = $this->catalogFixture();

        $this->expectException(QueryException::class);

        DB::table('academy_equipment_variants')->insert(
            $base + [
                'product_id' => 999999,
                'sku' => 'INVALID-SKU',
                'name' => 'Invalid',
                'price_minor' => 5000,
            ]
        );
    }

    public function test_stock_in(): void
    {
        $result = $this->calculator->calculate(10, 2, 'stock_in', 5);

        $this->assertSame(15, $result['stock_after']);
        $this->assertSame(2, $result['reserved_after']);
        $this->assertSame(13, $result['available_after']);
    }

    public function test_available_stock_excludes_reservations(): void
    {
        $this->assertSame(7, $this->calculator->available(10, 3));
    }

    public function test_stock_reservation(): void
    {
        $result = $this->calculator->calculate(10, 2, 'reserve', 3);

        $this->assertSame(10, $result['stock_after']);
        $this->assertSame(5, $result['reserved_after']);
        $this->assertSame(5, $result['available_after']);
    }

    public function test_reservation_cannot_oversell(): void
    {
        $this->expectException(DomainException::class);

        $this->calculator->calculate(10, 8, 'reserve', 3);
    }

    public function test_reservation_release(): void
    {
        $result = $this->calculator->calculate(10, 5, 'release', 2);

        $this->assertSame(10, $result['stock_after']);
        $this->assertSame(3, $result['reserved_after']);
        $this->assertSame(7, $result['available_after']);
    }

    public function test_release_cannot_exceed_reserved(): void
    {
        $this->expectException(DomainException::class);

        $this->calculator->calculate(10, 2, 'release', 3);
    }

    public function test_collection_reduces_stock_and_reservation(): void
    {
        $result = $this->calculator->calculate(10, 5, 'fulfil', 3);

        $this->assertSame(7, $result['stock_after']);
        $this->assertSame(2, $result['reserved_after']);
        $this->assertSame(5, $result['available_after']);
    }

    public function test_collection_requires_reservation(): void
    {
        $this->expectException(DomainException::class);

        $this->calculator->calculate(10, 0, 'fulfil', 1);
    }

    public function test_manual_stock_out_preserves_reservations(): void
    {
        $this->expectException(DomainException::class);

        $this->calculator->calculate(10, 8, 'stock_out', 3);
    }

    public function test_negative_stock_is_blocked(): void
    {
        $this->expectException(DomainException::class);

        $this->calculator->available(-1, 0);
    }

    public function test_invalid_reserved_balance_is_blocked(): void
    {
        $this->expectException(DomainException::class);

        $this->calculator->available(3, 4);
    }

    public function test_zero_quantity_is_blocked(): void
    {
        $this->expectException(DomainException::class);

        $this->calculator->calculate(10, 0, 'stock_in', 0);
    }

    public function test_unknown_movement_is_blocked(): void
    {
        $this->expectException(DomainException::class);

        $this->calculator->calculate(10, 0, 'unknown', 1);
    }

    public function test_stock_overflow_is_blocked(): void
    {
        $this->expectException(DomainException::class);

        $this->calculator->calculate(
            2147483647,
            0,
            'stock_in',
            1
        );
    }

    public function test_low_stock_uses_available_quantity(): void
    {
        $this->assertTrue(
            $this->calculator->isLowStock(10, 8, 2)
        );

        $this->assertFalse(
            $this->calculator->isLowStock(10, 7, 2)
        );
    }

    public function test_exact_order_line_total(): void
    {
        $this->assertSame(
            10515,
            $this->calculator->lineTotal(3505, 3)
        );
    }

    public function test_free_equipment_is_supported(): void
    {
        $this->assertSame(
            0,
            $this->calculator->lineTotal(0, 2)
        );
    }

    public function test_negative_price_is_blocked(): void
    {
        $this->expectException(DomainException::class);

        $this->calculator->lineTotal(-1, 2);
    }

    public function test_payment_limit_is_respected(): void
    {
        $this->expectException(DomainException::class);

        $this->calculator->lineTotal(99999999, 2);
    }
}
