<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'academy_teaching_records',
            function (Blueprint $table) {
                $table->id();

                $table->foreignId('organization_id')
                    ->constrained()
                    ->restrictOnDelete();

                $table->unsignedBigInteger(
                    'class_session_id'
                );

                $table->foreign([
                    'organization_id',
                    'class_session_id',
                ], 'fk_1c8015b360394b3e')->references([
                    'organization_id',
                    'id',
                ])->on('academy_class_sessions')
                    ->restrictOnDelete();

                $table->foreignId('submitted_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->dateTime('checked_in_at_utc');

                $table->boolean('is_correction')
                    ->default(false);

                $table->string('correction_reason', 500)
                    ->nullable();

                $table->string('status', 20)
                    ->default('pending');

                $table->foreignId('reviewed_by')
                    ->nullable()
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->dateTime('reviewed_at_utc')
                    ->nullable();

                $table->string('review_reason', 500)
                    ->nullable();

                $table->timestamps();

                $table->unique([
                    'organization_id',
                    'class_session_id',
                ]);

                $table->index([
                    'organization_id',
                    'status',
                ]);
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'academy_teaching_records'
        );
    }
};
