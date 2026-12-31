<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_academy_setups', function (
            Blueprint $table
        ) {
            $table->id();

            $table->uuid('uuid')->unique();

            $table->foreignId('organization_id')
                ->unique()
                ->constrained('organizations')
                ->restrictOnDelete();

            $table->foreignId('created_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->text('owner_email_encrypted');

            $table->string('status', 40)
                ->default('pending_owner');

            $table->timestamp('activated_at')->nullable();

            $table->timestamps();

            $table->index(
                ['status', 'created_at'],
                'platform_academy_setup_status_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_academy_setups');
    }
};
