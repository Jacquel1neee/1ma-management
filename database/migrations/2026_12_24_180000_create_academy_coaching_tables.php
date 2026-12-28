<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'academy_coach_profiles',
            function (Blueprint $table) {
                $table->id();

                $table->foreignId('organization_id')
                    ->constrained()
                    ->restrictOnDelete();

                $table->foreignId('user_id')
                    ->constrained()
                    ->restrictOnDelete();

                $table->string('grade', 80)->nullable();

                $table->unsignedInteger('rate_minor')
                    ->default(0);

                $table->string('currency', 3);

                $table->boolean('is_active')
                    ->default(true);

                $table->timestamps();

                $table->unique([
                    'organization_id',
                    'user_id',
                ]);

                $table->unique([
                    'organization_id',
                    'id',
                ]);
            }
        );

        Schema::create(
            'academy_class_sessions',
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

                $table->string('title', 120);

                $table->dateTime('starts_at_utc');
                $table->dateTime('ends_at_utc');

                $table->unsignedInteger(
                    'rate_snapshot_minor'
                );

                $table->string('currency', 3);

                $table->string('status', 20)
                    ->default('scheduled');

                $table->foreignId('created_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->foreignId('cancelled_by')
                    ->nullable()
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->timestamp('cancelled_at')
                    ->nullable();

                $table->string('cancellation_reason', 200)
                    ->nullable();

                $table->timestamps();

                $table->unique([
                    'organization_id',
                    'id',
                ]);

                $table->index([
                    'organization_id',
                    'coach_profile_id',
                    'starts_at_utc',
                ], 'idx_08a142b77a41d4aa');

                $table->index([
                    'organization_id',
                    'status',
                    'starts_at_utc',
                ], 'idx_c8dc6441e77371a9');
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'academy_class_sessions'
        );

        Schema::dropIfExists(
            'academy_coach_profiles'
        );
    }
};
