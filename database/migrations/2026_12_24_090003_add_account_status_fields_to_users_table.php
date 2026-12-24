<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {

            $table->boolean('is_active')
                ->default(true)
                ->index();

            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('deactivated_at')
                ->nullable();

            $table->foreignId('deactivated_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->text('deactivation_reason')
                ->nullable();

            $table->timestamp('last_login_at')
                ->nullable();

            $table->boolean('must_change_password')
                ->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {

            $table->dropForeign(['created_by']);

            $table->dropForeign(['deactivated_by']);

            $table->dropIndex(['is_active']);

            $table->dropColumn([
                'is_active',
                'created_by',
                'deactivated_at',
                'deactivated_by',
                'deactivation_reason',
                'last_login_at',
                'must_change_password',
            ]);
        });
    }
};
