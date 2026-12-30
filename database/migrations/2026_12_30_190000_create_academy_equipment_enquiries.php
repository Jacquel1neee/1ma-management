<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academy_equipment_enquiries', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')
                ->constrained('organizations')
                ->restrictOnDelete();

            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('variant_id');

            $table->foreignId('requested_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->uuid('reference')->unique();
            $table->string('request_key', 64);

            $table->string('status', 32)->default('submitted');

            $table->string('product_name', 180);
            $table->string('variant_name', 150);
            $table->string('sku', 100);
            $table->string('size', 80)->nullable();
            $table->string('color', 80)->nullable();

            $table->unsignedInteger('quantity');

            $table->string('parent_note', 500)->nullable();

            $table->char('currency', 3)->default('MYR');

            $table->unsignedBigInteger('quoted_unit_minor')->nullable();
            $table->unsignedBigInteger('quoted_total_minor')->nullable();

            $table->unsignedInteger('quote_version')->default(0);

            $table->foreignId('quoted_by')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();

            $table->string('quote_note', 500)->nullable();

            $table->date('quote_valid_until')->nullable();

            $table->timestamp('submitted_at_utc');
            $table->timestamp('quoted_at_utc')->nullable();
            $table->timestamp('responded_at_utc')->nullable();
            $table->timestamp('cancelled_at_utc')->nullable();

            $table->timestamps();

            $table->foreign(
                ['organization_id', 'student_id'],
                'eq_enquiry_student_fk'
            )->references(['organization_id', 'id'])
                ->on('students')
                ->restrictOnDelete();

            $table->foreign(
                ['organization_id', 'variant_id'],
                'eq_enquiry_variant_fk'
            )->references(['organization_id', 'id'])
                ->on('academy_equipment_variants')
                ->restrictOnDelete();

            $table->unique(
                ['organization_id', 'requested_by', 'request_key'],
                'eq_enquiry_request_uq'
            );

            $table->unique(
                ['organization_id', 'id'],
                'eq_enquiry_org_id_uq'
            );

            $table->index(
                ['organization_id', 'status'],
                'eq_enquiry_org_status_idx'
            );

            $table->index(
                ['organization_id', 'student_id'],
                'eq_enquiry_student_idx'
            );
        });
    }

    public function down(): void
    {
        if (
            Schema::hasTable('academy_equipment_enquiries')
            && DB::table(
                'academy_equipment_enquiries'
            )->exists()
        ) {
            throw new LogicException(
                'Existing equipment enquiries must be preserved.'
            );
        }

        Schema::dropIfExists('academy_equipment_enquiries');
    }
};
