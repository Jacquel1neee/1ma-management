<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'academy_equipment_categories',
            function (Blueprint $table) {
                $table->id();

                $table->foreignId('organization_id')
                    ->constrained('organizations')
                    ->restrictOnDelete();

                $table->string('name', 120);
                $table->string('name_zh', 120)->nullable();

                $table->string('code', 64);

                $table->unsignedInteger('sort_order')->default(0);
                $table->boolean('is_active')->default(true);

                $table->foreignId('created_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->timestamps();

                $table->unique(
                    ['organization_id', 'id'],
                    'eq_cat_org_id_uq'
                );

                $table->unique(
                    ['organization_id', 'code'],
                    'eq_cat_org_code_uq'
                );

                $table->index(
                    ['organization_id', 'is_active'],
                    'eq_cat_active_idx'
                );
            }
        );

        Schema::create(
            'academy_equipment_products',
            function (Blueprint $table) {
                $table->id();

                $table->foreignId('organization_id')
                    ->constrained('organizations')
                    ->restrictOnDelete();

                $table->unsignedBigInteger('category_id');

                $table->string('name', 180);
                $table->string('name_zh', 180)->nullable();

                $table->text('description')->nullable();
                $table->text('description_zh')->nullable();

                $table->string('image_path', 500)->nullable();

                $table->string('status', 24)->default('draft');

                $table->unsignedInteger('sort_order')->default(0);

                $table->foreignId('created_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->timestamps();

                $table->unique(
                    ['organization_id', 'id'],
                    'eq_product_org_id_uq'
                );

                $table->foreign(
                    ['organization_id', 'category_id'],
                    'eq_product_category_fk'
                )
                    ->references(['organization_id', 'id'])
                    ->on('academy_equipment_categories')
                    ->restrictOnDelete();

                $table->index(
                    ['organization_id', 'status'],
                    'eq_product_status_idx'
                );
            }
        );

        Schema::create(
            'academy_equipment_variants',
            function (Blueprint $table) {
                $table->id();

                $table->foreignId('organization_id')
                    ->constrained('organizations')
                    ->restrictOnDelete();

                $table->unsignedBigInteger('product_id');

                $table->string('sku', 100);

                $table->string('name', 150);

                $table->string('size', 80)->nullable();
                $table->string('color', 80)->nullable();

                $table->unsignedBigInteger('price_minor');

                $table->unsignedBigInteger('cost_minor')->nullable();

                $table->char('currency', 3)->default('MYR');

                $table->unsignedInteger('stock_on_hand')->default(0);
                $table->unsignedInteger('stock_reserved')->default(0);

                $table->unsignedInteger('low_stock_threshold')->default(0);

                $table->boolean('is_active')->default(true);

                $table->foreignId('created_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->timestamps();

                $table->unique(
                    ['organization_id', 'id'],
                    'eq_variant_org_id_uq'
                );

                $table->unique(
                    ['organization_id', 'sku'],
                    'eq_variant_org_sku_uq'
                );

                $table->foreign(
                    ['organization_id', 'product_id'],
                    'eq_variant_product_fk'
                )
                    ->references(['organization_id', 'id'])
                    ->on('academy_equipment_products')
                    ->restrictOnDelete();

                $table->index(
                    ['organization_id', 'is_active'],
                    'eq_variant_active_idx'
                );
            }
        );

        Schema::create(
            'academy_equipment_stock_movements',
            function (Blueprint $table) {
                $table->id();

                $table->foreignId('organization_id')
                    ->constrained('organizations')
                    ->restrictOnDelete();

                $table->unsignedBigInteger('variant_id');

                $table->string('movement_type', 32);

                $table->integer('stock_delta');
                $table->integer('reserved_delta');

                $table->unsignedInteger('stock_before');
                $table->unsignedInteger('stock_after');

                $table->unsignedInteger('reserved_before');
                $table->unsignedInteger('reserved_after');

                $table->string('reference_key', 160);

                $table->string('reason', 500)->nullable();

                $table->foreignId('created_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->timestamps();

                $table->foreign(
                    ['organization_id', 'variant_id'],
                    'eq_movement_variant_fk'
                )
                    ->references(['organization_id', 'id'])
                    ->on('academy_equipment_variants')
                    ->restrictOnDelete();

                $table->unique(
                    ['organization_id', 'reference_key'],
                    'eq_movement_reference_uq'
                );

                $table->index(
                    ['organization_id', 'variant_id', 'id'],
                    'eq_movement_history_idx'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_equipment_stock_movements');
        Schema::dropIfExists('academy_equipment_variants');
        Schema::dropIfExists('academy_equipment_products');
        Schema::dropIfExists('academy_equipment_categories');
    }
};
