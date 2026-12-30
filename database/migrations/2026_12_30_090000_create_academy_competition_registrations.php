<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'academy_competition_registrations',
            function (Blueprint $table) {
                $table->id();

                $table->unsignedBigInteger('organization_id');
                $table->unsignedBigInteger('competition_id');
                $table->unsignedBigInteger('division_id');
                $table->unsignedBigInteger('student_id');
                $table->unsignedBigInteger('guardian_id');

                $table->foreignId('submitted_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->string('status', 32)->default('pending');

                $table->string('belt_rank', 50);
                $table->unsignedTinyInteger('dan')->default(0);
                $table->unsignedInteger('weight_g')->nullable();

                $table->unsignedBigInteger('fee_minor');
                $table->char('currency', 3);

                $table->unsignedBigInteger(
                    'assigned_coach_profile_id'
                )->nullable();

                $table->foreignId('assigned_by')
                    ->nullable()
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->dateTime('assigned_at')->nullable();

                $table->foreignId('reviewed_by')
                    ->nullable()
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->dateTime('reviewed_at')->nullable();
                $table->text('review_reason')->nullable();

                $table->timestamps();

                $table->foreign(
                    ['organization_id', 'competition_id', 'division_id'],
                    'acr_division_fk'
                )->references([
                    'organization_id',
                    'competition_id',
                    'id',
                ])->on('academy_competition_divisions')
                    ->restrictOnDelete();

                $table->foreign(
                    ['organization_id', 'student_id'],
                    'acr_student_fk'
                )->references([
                    'organization_id', 'id',
                ])->on('students')->restrictOnDelete();

                $table->foreign(
                    ['organization_id', 'guardian_id'],
                    'acr_guardian_fk'
                )->references([
                    'organization_id', 'id',
                ])->on('guardians')->restrictOnDelete();

                $table->foreign(
                    ['organization_id', 'assigned_coach_profile_id'],
                    'acr_coach_fk'
                )->references([
                    'organization_id', 'id',
                ])->on('academy_coach_profiles')->restrictOnDelete();

                $table->unique(
                    ['organization_id', 'division_id', 'student_id'],
                    'acr_student_division_uq'
                );

                $table->unique(
                    ['organization_id', 'id'],
                    'acr_org_id_uq'
                );

                $table->index(
                    ['organization_id', 'competition_id', 'status'],
                    'acr_comp_status_ix'
                );

                $table->index(
                    ['organization_id', 'assigned_coach_profile_id', 'status'],
                    'acr_reviewer_ix'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_competition_registrations');
    }
};
