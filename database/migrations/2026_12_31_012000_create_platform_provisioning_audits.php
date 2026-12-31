<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_provisioning_audits', function (
            Blueprint $table
        ) {
            $table->id();

            $table->uuid('uuid')->unique();

            $table->foreignId('organization_id')
                ->constrained('organizations')
                ->restrictOnDelete();

            $table->foreignId('actor_id')
                ->constrained('users')
                ->restrictOnDelete();

            $table->string('action', 60);

            $table->uuid('setup_uuid');

            $table->uuid('invitation_uuid')->nullable();

            $table->timestamp('created_at');

            $table->index(
                ['organization_id', 'created_at'],
                'platform_provisioning_org_idx'
            );

            $table->index(
                ['actor_id', 'created_at'],
                'platform_provisioning_actor_idx'
            );

            $table->index(
                ['setup_uuid', 'action'],
                'platform_provisioning_setup_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_provisioning_audits');
    }
};
