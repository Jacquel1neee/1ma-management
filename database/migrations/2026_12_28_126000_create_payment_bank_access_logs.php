<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academy_payment_bank_access_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('authorization_id');
            $table->unsignedBigInteger('actor_id');
            $table->unsignedBigInteger('receiving_bank_account_id');
            $table->dateTime('accessed_at_utc');

            $table->foreign(
                'organization_id',
                'apbal_org_fk'
            )->references('id')
                ->on('organizations')
                ->restrictOnDelete();

            $table->foreign(
                ['organization_id', 'authorization_id'],
                'apbal_auth_fk'
            )->references(['organization_id', 'id'])
                ->on('academy_payment_authorizations')
                ->restrictOnDelete();

            $table->foreign(
                'actor_id',
                'apbal_actor_fk'
            )->references('id')
                ->on('users')
                ->restrictOnDelete();

            $table->foreign(
                'receiving_bank_account_id',
                'apbal_bank_fk'
            )->references('id')
                ->on('receiving_bank_accounts')
                ->restrictOnDelete();

            $table->index(
                ['organization_id', 'authorization_id'],
                'apbal_org_auth_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_payment_bank_access_logs');
    }
};
