<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(
            'academy_competition_registrations',
            function (Blueprint $table) {
                $table->unique([
                    'organization_id',
                    'id',
                    'competition_id',
                    'division_id',
                    'student_id',
                ], 'acr_result_identity_uq');
            }
        );

        Schema::create(
            'academy_competition_results',
            function (Blueprint $table) {
                $table->id();

                $table->unsignedBigInteger('organization_id');
                $table->unsignedBigInteger('registration_id');
                $table->unsignedBigInteger('competition_id');
                $table->unsignedBigInteger('division_id');
                $table->unsignedBigInteger('student_id');

                $table->string('result', 32);

                $table->string('discipline', 40);
                $table->string('division_name', 150);
                $table->string('competition_title');

                $table->string('belt_rank', 50);
                $table->unsignedTinyInteger('dan')->default(0);

                $table->date('competition_date');

                $table->foreignId('recorded_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->dateTime('recorded_at_utc');

                $table->timestamps();

                $table->foreign([
                    'organization_id',
                    'registration_id',
                    'competition_id',
                    'division_id',
                    'student_id',
                ], 'acr_result_registration_fk')
                    ->references([
                        'organization_id',
                        'id',
                        'competition_id',
                        'division_id',
                        'student_id',
                    ])
                    ->on('academy_competition_registrations')
                    ->restrictOnDelete();

                $table->unique([
                    'organization_id',
                    'registration_id',
                ], 'acr_result_registration_uq');

                $table->index([
                    'organization_id',
                    'student_id',
                    'competition_date',
                ], 'acr_result_student_ix');

                $table->index([
                    'organization_id',
                    'competition_id',
                    'result',
                ], 'acr_result_medal_ix');
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_competition_results');

        Schema::table(
            'academy_competition_registrations',
            function (Blueprint $table) {
                $table->dropUnique('acr_result_identity_uq');
            }
        );
    }
};
