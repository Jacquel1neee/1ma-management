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
                ])->references([
                    'organization_id',
                    'id',
                ])->on('academy_class_sessions')
                    ->restrictOnDelete();

                $table->foreign([
                    'organization_id',
                    'replacement_session_id',
                ])->references([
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
                ]);

                $table->unique([
                    'organization_id',
                    'replacement_session_id',
                ]);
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
                ])->references([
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
                ]);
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
                ])->references([
                    'organization_id',
                    'id',
                ])->on('academy_payroll_settlements')
                    ->restrictOnDelete();

                $table->foreign([
                    'organization_id',
                    'class_session_id',
                ])->references([
                    'organization_id',
                    'id',
                ])->on('academy_class_sessions')
                    ->restrictOnDelete();

                $table->unsignedInteger('amount_minor');

                $table->timestamps();

                $table->unique([
                    'organization_id',
                    'class_session_id',
                ]);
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
