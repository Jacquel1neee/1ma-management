<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_audit_logs', function (
            Blueprint $table
        ) {
            $table->id();

            $table->foreignId('actor_id')
                ->constrained('users')
                ->restrictOnDelete();

            $table->string('action', 50);

            $table->timestamp('created_at');

            $table->index(['actor_id', 'created_at']);
            $table->index(['action', 'created_at']);
        });
    }

    public function down(): void
    {
        if (
            DB::table(
                'platform_audit_logs'
            )->exists()
        ) {
            throw new LogicException(
                'Platform audit history must be preserved.'
            );
        }

        Schema::dropIfExists('platform_audit_logs');
    }
};
