<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'academy_invitations',
            function (Blueprint $table) {
                $table->id();

                $table->foreignId('organization_id')
                    ->constrained()
                    ->restrictOnDelete();

                $table->foreignId('target_user_id')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->foreignId('invited_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->string('role', 30);

                $table->timestamp('expires_at');
                $table->timestamp('accepted_at')->nullable();
                $table->timestamp('revoked_at')->nullable();

                $table->timestamps();

                $table->index([
                    'organization_id',
                    'target_user_id',
                    'role',
                ]);

                $table->index([
                    'target_user_id',
                    'expires_at',
                ]);
            }
        );

        Schema::create(
            'academy_developer_grants',
            function (Blueprint $table) {
                $table->id();

                $table->foreignId('organization_id')
                    ->constrained()
                    ->restrictOnDelete();

                $table->foreignId('developer_user_id')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->foreignId('granted_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->json('permissions');

                $table->string('reason', 500);

                $table->timestamp('expires_at');
                $table->timestamp('revoked_at')->nullable();

                $table->foreignId('revoked_by')
                    ->nullable()
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->timestamps();

                $table->index([
                    'organization_id',
                    'developer_user_id',
                    'expires_at',
                ], 'idx_1e418f33426bc3a4');
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_developer_grants');
        Schema::dropIfExists('academy_invitations');
    }
};
