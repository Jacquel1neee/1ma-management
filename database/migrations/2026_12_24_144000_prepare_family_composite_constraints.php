<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $invalid = DB::table('guardian_student as gs')
            ->leftJoin('students as s', 's.id', '=', 'gs.student_id')
            ->leftJoin('guardians as g', 'g.id', '=', 'gs.guardian_id')
            ->where(function ($query) {
                $query->whereNull('s.id')
                    ->orWhereNull('g.id')
                    ->orWhereNull('gs.organization_id')
                    ->orWhereNull('s.organization_id')
                    ->orWhereNull('g.organization_id')
                    ->orWhereColumn(
                        'gs.organization_id',
                        '!=',
                        's.organization_id'
                    )
                    ->orWhereColumn(
                        'gs.organization_id',
                        '!=',
                        'g.organization_id'
                    );
            })
            ->exists();

        if ($invalid) {
            throw new LogicException(
                'Invalid family records must be resolved first.'
            );
        }

        Schema::table('students', function (Blueprint $table) {
            $table->unique(
                ['organization_id', 'id'],
                'students_org_id_unique'
            );
        });

        Schema::table('guardians', function (Blueprint $table) {
            $table->unique(
                ['organization_id', 'id'],
                'guardians_org_id_unique'
            );
        });

        Schema::table('guardian_student', function (Blueprint $table) {
            $table->index(
                ['organization_id', 'guardian_id'],
                'family_org_guardian_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('guardian_student', function (Blueprint $table) {
            $table->dropIndex('family_org_guardian_index');
        });

        Schema::table('guardians', function (Blueprint $table) {
            $table->dropUnique('guardians_org_id_unique');
        });

        Schema::table('students', function (Blueprint $table) {
            $table->dropUnique('students_org_id_unique');
        });
    }
};
