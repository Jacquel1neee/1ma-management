<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(
            'academy_competition_team_members',
            function (Blueprint $table) {
                $table->unique([
                    'organization_id',
                    'team_id',
                    'id',
                    'student_id',
                ], 'actm_result_identity_uq');
            }
        );

        Schema::create(
            'academy_competition_team_results',
            function (Blueprint $table) {
                $table->id();

                $table->unsignedBigInteger('organization_id');
                $table->unsignedBigInteger('team_id');
                $table->unsignedBigInteger('division_id');
                $table->unsignedBigInteger('competition_id');

                $table->string('team_name', 120);
                $table->string('competition_title');
                $table->string('division_name', 150);
                $table->string('discipline', 40);
                $table->string('result', 32);

                $table->date('competition_date');
                $table->unsignedSmallInteger('participant_count');

                $table->foreignId('recorded_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->dateTime('recorded_at_utc');
                $table->timestamps();

                $table->foreign([
                    'organization_id',
                    'team_id',
                    'division_id',
                ], 'actr_team_fk')->references([
                    'organization_id',
                    'id',
                    'division_id',
                ])->on('academy_competition_teams')
                    ->restrictOnDelete();

                $table->foreign([
                    'organization_id',
                    'competition_id',
                    'division_id',
                ], 'actr_division_fk')->references([
                    'organization_id',
                    'competition_id',
                    'id',
                ])->on('academy_competition_divisions')
                    ->restrictOnDelete();

                $table->unique([
                    'organization_id',
                    'team_id',
                ], 'actr_team_uq');

                $table->unique([
                    'organization_id',
                    'id',
                    'team_id',
                ], 'actr_result_identity_uq');

                $table->index([
                    'organization_id',
                    'competition_id',
                    'result',
                ], 'actr_medal_ix');
            }
        );

        Schema::create(
            'academy_competition_team_result_members',
            function (Blueprint $table) {
                $table->id();

                $table->unsignedBigInteger('organization_id');
                $table->unsignedBigInteger('team_result_id');
                $table->unsignedBigInteger('team_id');
                $table->unsignedBigInteger('team_member_id');
                $table->unsignedBigInteger('student_id');

                $table->string('belt_rank', 50);
                $table->unsignedTinyInteger('dan')->default(0);

                $table->timestamps();

                $table->foreign([
                    'organization_id',
                    'team_result_id',
                    'team_id',
                ], 'actrm_result_fk')->references([
                    'organization_id',
                    'id',
                    'team_id',
                ])->on('academy_competition_team_results')
                    ->restrictOnDelete();

                $table->foreign([
                    'organization_id',
                    'team_id',
                    'team_member_id',
                    'student_id',
                ], 'actrm_member_fk')->references([
                    'organization_id',
                    'team_id',
                    'id',
                    'student_id',
                ])->on('academy_competition_team_members')
                    ->restrictOnDelete();

                $table->unique([
                    'organization_id',
                    'team_result_id',
                    'student_id',
                ], 'actrm_student_uq');

                $table->index([
                    'organization_id',
                    'student_id',
                ], 'actrm_history_ix');
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'academy_competition_team_result_members'
        );

        Schema::dropIfExists(
            'academy_competition_team_results'
        );

        Schema::table(
            'academy_competition_team_members',
            function (Blueprint $table) {
                $table->dropUnique('actm_result_identity_uq');
            }
        );
    }
};
