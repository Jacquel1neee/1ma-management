<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academy_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')
                ->constrained('organizations')
                ->restrictOnDelete();
            $table->foreignId('user_id')
                ->constrained('users')
                ->restrictOnDelete();

            $table->string('module', 40);
            $table->string('event_type', 40);
            $table->string('event_key', 160);
            $table->string('title', 160);
            $table->string('message', 500);
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['organization_id', 'user_id', 'event_key'],
                'academy_notifications_event_unique'
            );

            $table->index(
                ['organization_id', 'user_id', 'read_at'],
                'academy_notifications_unread_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_notifications');
    }
};
