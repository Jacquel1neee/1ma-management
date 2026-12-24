<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('students', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('student_code', 30)->unique();

            $table->foreignId('user_id')
                ->nullable()
                ->unique()
                ->constrained('users')
                ->nullOnDelete();

            $table->string('name');
            $table->string('chinese_name')->nullable();
            $table->date('date_of_birth')->nullable();
            $table->string('gender', 20)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email')->nullable();

            $table->string('belt_rank', 50)
                ->default('white');

            $table->unsignedTinyInteger('dan')
                ->nullable();

            $table->date('joined_at')->nullable();

            $table->string('status', 20)
                ->default('active')
                ->index();

            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();
            $table->softDeletes();

            $table->index('name');
            $table->index('belt_rank');
        });

        Schema::create('guardians', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();

            $table->foreignId('user_id')
                ->nullable()
                ->unique()
                ->constrained('users')
                ->nullOnDelete();

            $table->string('name');
            $table->string('chinese_name')->nullable();
            $table->string('phone', 30);
            $table->string('email')->nullable();
            $table->boolean('is_active')->default(true);

            $table->timestamps();

            $table->index('name');
            $table->index('phone');
        });

        Schema::create('guardian_student', function (Blueprint $table) {
            $table->id();

            $table->foreignId('guardian_id')
                ->constrained()
                ->restrictOnDelete();

            $table->foreignId('student_id')
                ->constrained()
                ->restrictOnDelete();

            $table->string('relationship', 30);
            $table->boolean('is_primary_contact')->default(false);
            $table->boolean('is_emergency_contact')->default(false);

            $table->boolean('portal_access_enabled')
                ->default(false);

            $table->timestamps();

            $table->unique(['guardian_id', 'student_id']);
            $table->index('student_id');
        });

        Schema::create('coach_profiles', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();

            $table->foreignId('user_id')
                ->unique()
                ->constrained('users')
                ->restrictOnDelete();

            $table->string('coach_code', 30)->unique();
            $table->string('chinese_name')->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('belt_rank', 50)->default('black');
            $table->unsignedTinyInteger('dan')->nullable();
            $table->date('joined_at')->nullable();

            $table->string('status', 20)
                ->default('active')
                ->index();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coach_profiles');
        Schema::dropIfExists('guardian_student');
        Schema::dropIfExists('guardians');
        Schema::dropIfExists('students');
    }
};
