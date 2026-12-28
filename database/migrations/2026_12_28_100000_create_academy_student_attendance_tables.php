<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'academy_attendance_policies',
            function (Blueprint $table) {
                $table->id();

                $table->foreignId('organization_id')
                    ->unique()
                    ->constrained()
                    ->restrictOnDelete();

                $table->unsignedSmallInteger(
                    'correction_days'
                )->default(7);

                $table->timestamps();
            }
        );

        Schema::create(
            'academy_student_attendance',
            function (Blueprint $table) {
                $table->id();

                $table->foreignId('organization_id')
                    ->constrained()
                    ->restrictOnDelete();

                $table->unsignedBigInteger(
                    'class_session_id'
                );

                $table->unsignedBigInteger('student_id');

                $table->foreign([
                    'organization_id',
                    'class_session_id',
                ], 'fk_4c7b0a5966278db5')->references([
                    'organization_id',
                    'id',
                ])->on('academy_class_sessions')
                    ->restrictOnDelete();

                $table->foreign([
                    'organization_id',
                    'student_id',
                ])->references([
                    'organization_id',
                    'id',
                ])->on('students')
                    ->restrictOnDelete();

                $table->string('status', 20);

                $table->foreignId('recorded_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->foreignId('updated_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->string(
                    'correction_reason',
                    500
                )->nullable();

                $table->timestamps();

                $table->unique([
                    'organization_id',
                    'class_session_id',
                    'student_id',
                ], 'uq_70cec74a62aa8865');

                $table->index([
                    'organization_id',
                    'student_id',
                ]);
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'academy_student_attendance'
        );

        Schema::dropIfExists(
            'academy_attendance_policies'
        );
    }
};
