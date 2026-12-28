<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guardian_student', function (Blueprint $table) {
            $table->foreign(
                ['organization_id', 'student_id'],
                'family_org_student_fk'
            )
                ->references(['organization_id', 'id'])
                ->on('students')
                ->restrictOnDelete()
                ->restrictOnUpdate();

            $table->foreign(
                ['organization_id', 'guardian_id'],
                'family_org_guardian_fk'
            )
                ->references(['organization_id', 'id'])
                ->on('guardians')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::table('guardian_student', function (Blueprint $table) {
            $table->dropForeign(
                DB::connection()->getDriverName() === 'sqlite'
                    ? ['organization_id', 'guardian_id']
                    : 'family_org_guardian_fk'
            );
            $table->dropForeign(
                DB::connection()->getDriverName() === 'sqlite'
                    ? ['organization_id', 'student_id']
                    : 'family_org_student_fk'
            );
        });
    }
};
