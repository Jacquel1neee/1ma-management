<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('receiving_bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('recipient_user_id')->nullable()->constrained('users')->restrictOnDelete();
            // Null recipient means an academy receiving account, not a personal account.
            $table->string('bank_name', 120);
            $table->text('account_holder');
            $table->text('account_number');
            $table->string('account_last_four', 4);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['organization_id', 'id'], 'rba_org_id_uq');
            $table->index(['organization_id', 'recipient_user_id', 'is_active'], 'rba_recipient_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receiving_bank_accounts');
    }
};
