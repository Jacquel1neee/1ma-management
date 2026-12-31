<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academy_module_revisions', function (
            Blueprint $table
        ) {
            $table->id();

            $table->uuid('uuid')->unique();

            $table->foreignId('organization_id')
                ->constrained('organizations')
                ->restrictOnDelete();

            $table->foreignId('changed_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->unsignedBigInteger('version');

            $table->json('enabled_modules');

            $table->json('added_modules');

            $table->json('removed_modules');

            $table->timestamp('created_at');

            $table->unique(
                ['organization_id', 'version'],
                'academy_module_revision_unique'
            );

            $table->index(
                ['changed_by', 'created_at'],
                'academy_module_revision_actor_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_module_revisions');
    }
};
