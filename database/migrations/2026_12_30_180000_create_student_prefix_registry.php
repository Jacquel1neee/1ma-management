<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if (! in_array($driver, ['sqlite', 'mysql'], true)) {
            throw new LogicException('Unsupported prefix registry driver.');
        }

        $claims = [];

        $claim = function (string $prefix, int $organizationId) use (&$claims): void {
            if (
                ! preg_match('/\A[A-Z0-9]{1,15}\z/', $prefix)
                || $organizationId < 1
            ) {
                throw new LogicException('Invalid historical prefix.');
            }

            if (
                isset($claims[$prefix])
                && $claims[$prefix] !== $organizationId
            ) {
                throw new LogicException(
                    'Historical student prefix conflict. Manual review required.'
                );
            }

            $claims[$prefix] = $organizationId;
        };

        foreach (DB::table('organizations')->get() as $organization) {
            $claim(
                $organization->student_code_prefix,
                (int) $organization->id
            );
        }

        DB::table('students')
            ->select(['id', 'organization_id', 'student_code'])
            ->orderBy('id')
            ->chunkById(500, function ($students) use ($claim): void {
                foreach ($students as $student) {
                    if (preg_match(
                        '/\A([A-Z0-9]{1,15})-\d{10}\z/',
                        (string) $student->student_code,
                        $matches
                    )) {
                        $claim(
                            $matches[1],
                            (int) $student->organization_id
                        );
                    } elseif (str_contains((string) $student->student_code, '-')) {
                        throw new LogicException(
                            'Unrecognized historical student code. Review before migration.'
                        );
                    }
                }
            });

        Schema::create('student_prefix_registry', function (Blueprint $table) {
            $table->string('prefix', 15)->primary();

            $table->foreignId('organization_id')
                ->constrained('organizations')
                ->restrictOnDelete();

            $table->timestamp('reserved_at');
            $table->index('organization_id');
        });

        Schema::create('student_prefix_changes', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')
                ->constrained('organizations')
                ->restrictOnDelete();

            $table->foreignId('actor_id')
                ->constrained('users')
                ->restrictOnDelete();

            $table->string('old_prefix', 15);
            $table->string('new_prefix', 15);
            $table->timestamp('changed_at');

            $table->index(['organization_id', 'id']);
        });

        foreach ($claims as $prefix => $organizationId) {
            DB::table('student_prefix_registry')->insert([
                'prefix' => (string) $prefix,
                'organization_id' => $organizationId,
                'reserved_at' => now(),
            ]);
        }

        foreach (['INSERT', 'UPDATE'] as $event) {
            $name = 'student_prefix_claim_'.strtolower($event);

            if ($driver === 'sqlite') {
                $operation = $event === 'UPDATE'
                    ? 'UPDATE OF student_code_prefix'
                    : 'INSERT';

                DB::unprepared("
                    CREATE TRIGGER {$name}
                    AFTER {$operation} ON organizations
                    BEGIN
                        SELECT CASE WHEN EXISTS (
                            SELECT 1
                            FROM student_prefix_registry
                            WHERE prefix = NEW.student_code_prefix
                            AND organization_id <> NEW.id
                        )
                        THEN RAISE(ABORT, 'Student prefix reserved')
                        END;

                        INSERT INTO student_prefix_registry
                            (prefix, organization_id, reserved_at)
                        SELECT NEW.student_code_prefix, NEW.id, CURRENT_TIMESTAMP
                        WHERE NOT EXISTS (
                            SELECT 1
                            FROM student_prefix_registry
                            WHERE prefix = NEW.student_code_prefix
                            AND organization_id = NEW.id
                        );
                    END
                ");
            } else {
                DB::unprepared("
                    CREATE TRIGGER {$name}
                    AFTER {$event} ON organizations
                    FOR EACH ROW
                    BEGIN
                        IF NOT EXISTS (
                            SELECT 1 FROM student_prefix_registry
                            WHERE prefix = NEW.student_code_prefix
                            AND organization_id = NEW.id
                        ) THEN
                            INSERT INTO student_prefix_registry
                                (prefix, organization_id, reserved_at)
                            VALUES
                                (NEW.student_code_prefix, NEW.id, UTC_TIMESTAMP());
                        END IF;
                    END
                ");
            }
        }
    }

    public function down(): void
    {
        if (
            DB::table('student_prefix_changes')->exists()
            || DB::table('student_prefix_registry')
                ->leftJoin('organizations', function ($join) {
                    $join->on(
                        'organizations.id',
                        '=',
                        'student_prefix_registry.organization_id'
                    )->on(
                        'organizations.student_code_prefix',
                        '=',
                        'student_prefix_registry.prefix'
                    );
                })
                ->whereNull('organizations.id')
                ->exists()
        ) {
            throw new LogicException(
                'Historical prefixes must be preserved.'
            );
        }

        DB::unprepared('DROP TRIGGER IF EXISTS student_prefix_claim_insert');
        DB::unprepared('DROP TRIGGER IF EXISTS student_prefix_claim_update');

        Schema::dropIfExists('student_prefix_changes');
        Schema::dropIfExists('student_prefix_registry');
    }
};
