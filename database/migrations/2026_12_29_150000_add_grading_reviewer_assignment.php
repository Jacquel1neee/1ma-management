<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(
            'academy_grading_applications',
            function (Blueprint $table) {
                $table->unsignedBigInteger(
                    'assigned_coach_profile_id'
                )->nullable();

                $table->foreignId('reviewer_assigned_by')
                    ->nullable()
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->timestamp(
                    'reviewer_assigned_at'
                )->nullable();

                $table->foreign(
                    [
                        'organization_id',
                        'assigned_coach_profile_id',
                    ],
                    'grading_assigned_coach_org_fk'
                )->references([
                    'organization_id',
                    'id',
                ])->on('academy_coach_profiles')
                    ->restrictOnDelete();
            }
        );
    }

    public function down(): void
    {
        Schema::table(
            'academy_grading_applications',
            function (Blueprint $table) {
                $table->dropForeign(
                    'grading_assigned_coach_org_fk'
                );

                $table->dropForeign([
                    'reviewer_assigned_by',
                ]);

                $table->dropColumn([
                    'assigned_coach_profile_id',
                    'reviewer_assigned_by',
                    'reviewer_assigned_at',
                ]);
            }
        );
    }
};
