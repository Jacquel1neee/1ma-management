<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $profiles = [
        'students',
        'guardians',
        'coach_profiles',
    ];

    public function up(): void
    {
        foreach ($this->profiles as $name) {
            $invalid = DB::table($name)
                ->whereNull('organization_id')
                ->exists();

            $duplicates = DB::table($name)
                ->select('organization_id', 'user_id')
                ->whereNotNull('user_id')
                ->groupBy('organization_id', 'user_id')
                ->havingRaw('COUNT(*) > 1')
                ->exists();

            if ($invalid || $duplicates) {
                throw new LogicException(
                    'Invalid profile records: '.$name
                );
            }
        }

        $prefixes = [];

        foreach (DB::table('organizations')->get() as $organization) {
            $prefix = $organization->student_code_prefix;

            if (! preg_match('/^[A-Z0-9]{1,15}$/D', $prefix)) {
                throw new LogicException(
                    'Invalid organization prefix.'
                );
            }

            if (isset($prefixes[$prefix])) {
                throw new LogicException(
                    'Duplicate organization prefix.'
                );
            }

            $prefixes[$prefix] = true;
        }

        foreach ($this->profiles as $name) {
            // Keep a dedicated index for the existing user FK.
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->index(
                    'user_id',
                    $name.'_account_index'
                );

                $table->unique(
                    ['organization_id', 'user_id'],
                    $name.'_org_account_unique'
                );
            });

            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->dropUnique($name.'_user_id_unique');
            });
        }

        Schema::table('organizations', function (Blueprint $table) {
            $table->unique(
                'student_code_prefix',
                'organizations_student_prefix_unique'
            );
        });
    }

    public function down(): void
    {
        // Never silently delete cross-academy profiles.
        foreach ($this->profiles as $name) {
            $duplicates = DB::table($name)
                ->select('user_id')
                ->whereNotNull('user_id')
                ->groupBy('user_id')
                ->havingRaw('COUNT(*) > 1')
                ->exists();

            if ($duplicates) {
                throw new LogicException(
                    'Rollback would violate global account uniqueness: '.$name
                );
            }
        }

        foreach ($this->profiles as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->unique(
                    'user_id',
                    $name.'_user_id_unique'
                );
            });

            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->dropUnique(
                    $name.'_org_account_unique'
                );
            });

            if (DB::getDriverName() === 'mysql') {
                Schema::table($name, function (Blueprint $table) {
                    $table->dropForeign(['user_id']);
                });
            }

            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->dropIndex($name.'_account_index');
            });

            if (DB::getDriverName() === 'mysql') {
                Schema::table($name, function (Blueprint $table) use ($name) {
                    $foreign = $table->foreign('user_id')
                        ->references('id')
                        ->on('users');

                    if ($name === 'coach_profiles') {
                        $foreign->restrictOnDelete();
                    } else {
                        $foreign->nullOnDelete();
                    }
                });
            }
        }

        Schema::table('organizations', function (Blueprint $table) {
            $table->dropUnique(
                'organizations_student_prefix_unique'
            );
        });
    }
};
