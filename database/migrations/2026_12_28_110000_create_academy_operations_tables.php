<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'academy_closures',
            function (Blueprint $table) {
                $table->id();

                $table->foreignId('organization_id')
                    ->constrained()
                    ->restrictOnDelete();

                $table->date('closure_date');

                $table->string('reason', 200);

                $table->boolean('is_active')
                    ->default(true);

                $table->foreignId('updated_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->timestamps();

                $table->unique([
                    'organization_id',
                    'closure_date',
                ]);
            }
        );

        Schema::create(
            'academy_class_reschedules',
            function (Blueprint $table) {
                $table->id();

                $table->foreignId('organization_id')
                    ->constrained()
                    ->restrictOnDelete();

                $table->unsignedBigInteger(
                    'original_session_id'
                );

                $table->unsignedBigInteger(
                    'replacement_session_id'
                );

                $table->foreign([
                    'organization_id',
                    'original_session_id',
                ], 'fk_0466bbf0bd8845db')->references([
                    'organization_id',
                    'id',
                ])->on('academy_class_sessions')
                    ->restrictOnDelete();

                $table->foreign([
                    'organization_id',
                    'replacement_session_id',
                ], 'fk_6f9853605052d91e')->references([
                    'organization_id',
                    'id',
                ])->on('academy_class_sessions')
                    ->restrictOnDelete();

                $table->foreignId('created_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->string('reason', 200);

                $table->timestamps();

                $table->unique([
                    'organization_id',
                    'original_session_id',
                ], 'uq_2d60181c92b1bc83');

                $table->unique([
                    'organization_id',
                    'replacement_session_id',
                ], 'uq_ce5dab58a86a11d2');
            }
        );

        Schema::create(
            'academy_payroll_settlements',
            function (Blueprint $table) {
                $table->id();

                $table->foreignId('organization_id')
                    ->constrained()
                    ->restrictOnDelete();

                $table->unsignedBigInteger(
                    'coach_profile_id'
                );

                $table->foreign([
                    'organization_id',
                    'coach_profile_id',
                ], 'fk_9bed3deb53327521')->references([
                    'organization_id',
                    'id',
                ])->on('academy_coach_profiles')
                    ->restrictOnDelete();

                $table->string('period_month', 7);

                $table->string('currency', 3);

                $table->unsignedBigInteger(
                    'total_minor'
                );

                $table->date('paid_on');

                $table->string(
                    'payment_reference',
                    120
                );

                $table->foreignId('recorded_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->timestamps();

                $table->unique([
                    'organization_id',
                    'id',
                ]);

                $table->index([
                    'organization_id',
                    'period_month',
                    'coach_profile_id',
                ], 'idx_c7caf843d1f5d70b');
            }
        );

        Schema::create(
            'academy_payroll_settlement_items',
            function (Blueprint $table) {
                $table->id();

                $table->unsignedBigInteger(
                    'organization_id'
                );

                $table->unsignedBigInteger(
                    'settlement_id'
                );

                $table->unsignedBigInteger(
                    'class_session_id'
                );

                $table->foreign([
                    'organization_id',
                    'settlement_id',
                ], 'fk_69e3c4511380a496')->references([
                    'organization_id',
                    'id',
                ])->on('academy_payroll_settlements')
                    ->restrictOnDelete();

                $table->foreign([
                    'organization_id',
                    'class_session_id',
                ], 'fk_cb40b23ee878fff1')->references([
                    'organization_id',
                    'id',
                ])->on('academy_class_sessions')
                    ->restrictOnDelete();

                $table->unsignedInteger('amount_minor');

                $table->timestamps();

                $table->unique([
                    'organization_id',
                    'class_session_id',
                ], 'uq_ea5d88d9d679218d');
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'academy_payroll_settlement_items'
        );

        Schema::dropIfExists(
            'academy_payroll_settlements'
        );

        Schema::dropIfExists(
            'academy_class_reschedules'
        );

        Schema::dropIfExists('academy_closures');
    }
};
