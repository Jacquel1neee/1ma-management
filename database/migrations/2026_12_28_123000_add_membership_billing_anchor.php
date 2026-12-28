<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(
            'academy_student_memberships',
            function (Blueprint $table) {
                $table->date('billing_anchor_on')->nullable();
                $table->date('paused_on')->nullable();
            }
        );

        DB::table('academy_student_memberships')
            ->whereNull('billing_anchor_on')
            ->update([
                'billing_anchor_on' => DB::raw('starts_on'),
            ]);
    }

    public function down(): void
    {
        Schema::table(
            'academy_student_memberships',
            function (Blueprint $table) {
                $table->dropColumn([
                    'billing_anchor_on',
                    'paused_on',
                ]);
            }
        );
    }
};
