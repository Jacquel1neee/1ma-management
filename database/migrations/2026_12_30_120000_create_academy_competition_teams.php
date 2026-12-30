<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academy_competition_teams', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('competition_id');
            $table->unsignedBigInteger('division_id');

            $table->string('name', 120);
            $table->unsignedSmallInteger('minimum_members');
            $table->unsignedSmallInteger('maximum_members');

            $table->string('status', 24)->default('draft');

            $table->foreignId('created_by')
                ->constrained('users')->restrictOnDelete();

            $table->foreignId('locked_by')
                ->nullable()
                ->constrained('users')->restrictOnDelete();

            $table->dateTime('locked_at_utc')->nullable();

            $table->timestamps();

            $table->foreign([
                'organization_id',
                'competition_id',
                'division_id',
            ], 'act_division_fk')
                ->references([
                    'organization_id',
                    'competition_id',
                    'id',
                ])
                ->on('academy_competition_divisions')
                ->restrictOnDelete();

            $table->unique([
                'organization_id',
                'division_id',
                'name',
            ], 'act_team_name_uq');

            $table->unique([
                'organization_id',
                'id',
                'division_id',
            ], 'act_team_identity_uq');
        });

        Schema::create('academy_competition_team_members', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('team_id');
            $table->unsignedBigInteger('division_id');
            $table->unsignedBigInteger('student_id');

            $table->string('status', 24)->default('invited');

            $table->unsignedInteger('weight_g')->nullable();
            $table->string('belt_rank', 50);
            $table->unsignedTinyInteger('dan')->default(0);

            $table->foreignId('invited_by')
                ->constrained('users')->restrictOnDelete();

            $table->foreignId('confirmed_by')
                ->nullable()
                ->constrained('users')->restrictOnDelete();

            $table->dateTime('confirmed_at_utc')->nullable();

            $table->timestamps();

            $table->foreign([
                'organization_id',
                'team_id',
                'division_id',
            ], 'actm_team_fk')
                ->references([
                    'organization_id',
                    'id',
                    'division_id',
                ])
                ->on('academy_competition_teams')
                ->restrictOnDelete();

            $table->foreign([
                'organization_id',
                'student_id',
            ], 'actm_student_fk')
                ->references(['organization_id', 'id'])
                ->on('students')
                ->restrictOnDelete();

            $table->unique([
                'organization_id',
                'division_id',
                'student_id',
            ], 'actm_student_division_uq');

            $table->index([
                'organization_id',
                'team_id',
                'status',
            ], 'actm_team_status_ix');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_competition_team_members');
        Schema::dropIfExists('academy_competition_teams');
    }
};
