<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'user_role_permissions',
            function (Blueprint $table) {
                $table->id();

                $table->foreignId('user_id')
                    ->constrained('users')
                    ->cascadeOnDelete();

                $table->foreignId('role_id')
                    ->constrained('roles')
                    ->cascadeOnDelete();

                $table->foreignId('permission_id')
                    ->constrained('permissions')
                    ->cascadeOnDelete();

                $table->foreignId('granted_by')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->timestamps();

                $table->unique(
                    ['user_id', 'role_id', 'permission_id'],
                    'user_role_permission_unique'
                );

                $table->index(
                    ['role_id', 'permission_id'],
                    'role_permission_lookup'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('user_role_permissions');
    }
};
