<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $organization = DB::table('organizations')
            ->where('slug', config('organization.default_slug'))
            ->first();

        if (! $organization || DB::table('organizations')->count() !== 1) {
            throw new RuntimeException(
                'Sequence migration requires a single default organization.'
            );
        }

        Schema::create(
            'organization_student_sequences',
            function (Blueprint $table) {
                $table->foreignId('organization_id')
                    ->constrained('organizations')
                    ->restrictOnDelete();

                $table->string('period', 6);
                $table->unsignedInteger('last_number')->default(0);
                $table->timestamps();

                $table->primary([
                    'organization_id',
                    'period',
                ]);
            }
        );

        foreach (DB::table('student_code_sequences')->get() as $sequence) {
            DB::table('organization_student_sequences')->insert([
                'organization_id' => $organization->id,
                'period' => $sequence->period,
                'last_number' => $sequence->last_number,
                'created_at' => $sequence->created_at,
                'updated_at' => $sequence->updated_at,
            ]);
        }
    }

    public function down(): void
    {
        if (DB::table('organization_student_sequences')->exists()) {
            throw new RuntimeException(
                'Refusing to discard organization student sequences.'
            );
        }

        Schema::dropIfExists('organization_student_sequences');
    }
};
