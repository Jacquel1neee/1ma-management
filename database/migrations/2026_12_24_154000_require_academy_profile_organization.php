<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = [
        'students',
        'guardians',
        'coach_profiles',
        'guardian_student',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            if (
                DB::table($name)
                    ->whereNull('organization_id')
                    ->exists()
            ) {
                throw new LogicException(
                    "Unassigned academy records: {$name}"
                );
            }
        }

        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->unsignedBigInteger('organization_id')
                    ->nullable(false)
                    ->change();
            });
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->unsignedBigInteger('organization_id')
                    ->nullable()
                    ->change();
            });
        }
    }
};
