<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_owner_invitations', function (
            Blueprint $table
        ) {
            $table->id();

            $table->uuid('uuid')->unique();

            $table->foreignId('setup_id')
                ->constrained('platform_academy_setups')
                ->restrictOnDelete();

            $table->foreignId('issued_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->char('token_hash', 64)->unique();

            $table->timestamp('expires_at');

            $table->timestamp('revoked_at')->nullable();

            $table->foreignId('revoked_by')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestamp('accepted_at')->nullable();

            $table->foreignId('accepted_by')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestamps();

            $table->index(
                ['setup_id', 'expires_at'],
                'platform_owner_invite_setup_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_owner_invitations');
    }
};
