<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'academy_equipment_orders',
            function (Blueprint $table) {
                $table->id();

                $table->foreignId('organization_id')
                    ->constrained('organizations')
                    ->restrictOnDelete();

                $table->unsignedBigInteger('student_id');

                $table->foreignId('ordered_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->uuid('order_number');

                $table->string('request_key', 100);

                $table->string('status', 32)->default('reserved');

                $table->char('currency', 3)->default('MYR');

                $table->unsignedBigInteger('total_minor');

                $table->unsignedInteger('total_quantity');

                $table->unsignedBigInteger('invoice_id')->nullable();

                $table->dateTime('reserved_at_utc');

                $table->foreignId('cancelled_by')
                    ->nullable()
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->dateTime('cancelled_at_utc')->nullable();

                $table->string('cancellation_reason', 500)->nullable();

                $table->timestamps();

                $table->foreign(
                    ['organization_id', 'student_id'],
                    'eq_order_student_fk'
                )
                    ->references(['organization_id', 'id'])
                    ->on('students')
                    ->restrictOnDelete();

                $table->unique(
                    ['organization_id', 'id'],
                    'eq_order_org_id_uq'
                );

                $table->unique(
                    ['organization_id', 'order_number'],
                    'eq_order_number_uq'
                );

                $table->unique(
                    ['organization_id', 'ordered_by', 'request_key'],
                    'eq_order_request_uq'
                );

                $table->unique(
                    ['organization_id', 'invoice_id'],
                    'eq_order_invoice_uq'
                );

                $table->index(
                    ['organization_id', 'ordered_by', 'status'],
                    'eq_order_parent_idx'
                );

                $table->index(
                    ['organization_id', 'student_id', 'status'],
                    'eq_order_student_idx'
                );
            }
        );

        Schema::create(
            'academy_equipment_order_items',
            function (Blueprint $table) {
                $table->id();

                $table->unsignedBigInteger('organization_id');
                $table->unsignedBigInteger('order_id');
                $table->unsignedBigInteger('variant_id');

                $table->string('product_name', 180);
                $table->string('variant_name', 150);
                $table->string('sku', 100);

                $table->string('size', 80)->nullable();
                $table->string('color', 80)->nullable();

                $table->unsignedInteger('quantity');

                $table->unsignedBigInteger('unit_price_minor');
                $table->unsignedBigInteger('line_total_minor');

                $table->char('currency', 3)->default('MYR');

                $table->timestamps();

                $table->foreign(
                    ['organization_id', 'order_id'],
                    'eq_order_item_order_fk'
                )
                    ->references(['organization_id', 'id'])
                    ->on('academy_equipment_orders')
                    ->restrictOnDelete();

                $table->foreign(
                    ['organization_id', 'variant_id'],
                    'eq_order_item_variant_fk'
                )
                    ->references(['organization_id', 'id'])
                    ->on('academy_equipment_variants')
                    ->restrictOnDelete();

                $table->unique(
                    ['organization_id', 'order_id', 'variant_id'],
                    'eq_order_item_variant_uq'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_equipment_order_items');
        Schema::dropIfExists('academy_equipment_orders');
    }
};
