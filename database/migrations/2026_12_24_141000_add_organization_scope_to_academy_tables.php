<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $tables = [
        'students',
        'guardians',
        'coach_profiles',
        'guardian_student',
        'student_code_sequences',
        'audit_logs',
    ];

    public function up(): void
    {
        $organizationId = DB::table('organizations')
            ->where('slug', '1ma-sungai-long')
            ->value('id');

        if (! $organizationId) {
            throw new RuntimeException(
                'Default organization not found.'
            );
        }

        foreach ($this->tables as $tableName) {
            Schema::table(
                $tableName,
                function (Blueprint $table) {
                    $table->foreignId('organization_id')
                        ->nullable()
                        ->constrained('organizations')
                        ->restrictOnDelete();
                }
            );

            DB::table($tableName)
                ->whereNull('organization_id')
                ->update([
                    'organization_id' => $organizationId,
                ]);
        }

        Schema::table('students', function (Blueprint $table) {
            $table->index(
                ['organization_id', 'status'],
                'students_org_status_index'
            );

            $table->index(
                ['organization_id', 'name'],
                'students_org_name_index'
            );
        });

        Schema::table('guardians', function (Blueprint $table) {
            $table->index(
                ['organization_id', 'phone'],
                'guardians_org_phone_index'
            );
        });

        Schema::table('coach_profiles', function (Blueprint $table) {
            $table->index(
                ['organization_id', 'status'],
                'coaches_org_status_index'
            );
        });

        Schema::table('guardian_student', function (Blueprint $table) {
            $table->index(
                ['organization_id', 'student_id'],
                'family_org_student_index'
            );
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->index(
                ['organization_id', 'created_at'],
                'audit_org_created_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->dropIndex('students_org_status_index');
            $table->dropIndex('students_org_name_index');
        });

        Schema::table('guardians', function (Blueprint $table) {
            $table->dropIndex('guardians_org_phone_index');
        });

        Schema::table('coach_profiles', function (Blueprint $table) {
            $table->dropIndex('coaches_org_status_index');
        });

        Schema::table('guardian_student', function (Blueprint $table) {
            $table->dropIndex('family_org_student_index');
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex('audit_org_created_index');
        });

        foreach (array_reverse($this->tables) as $tableName) {
            Schema::table(
                $tableName,
                function (Blueprint $table) {
                    $table->dropConstrainedForeignId(
                        'organization_id'
                    );
                }
            );
        }
    }
};
