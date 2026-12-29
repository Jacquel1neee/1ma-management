<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academy_payment_authorizations', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('invoice_id');
            $table->unsignedBigInteger('payer_user_id');
            $table->unsignedBigInteger('recipient_user_id');
            $table->unsignedBigInteger('receiving_bank_account_id');
            $table->unsignedBigInteger('granted_by');

            $table->boolean('is_active')->default(true);

            $table->dateTime('expires_at_utc');
            $table->dateTime('revoked_at_utc')->nullable();

            $table->timestamps();

            $table->foreign(
                'organization_id',
                'apa_organization_fk'
            )->references('id')
                ->on('organizations')
                ->restrictOnDelete();

            $table->foreign(
                ['organization_id', 'invoice_id'],
                'm125000_apa_invoice_fk'
            )->references(['organization_id', 'id'])
                ->on('academy_invoices')
                ->restrictOnDelete();

            foreach ([
                'payer_user_id',
                'recipient_user_id',
                'granted_by',
            ] as $column) {
                $table->foreign($column)
                    ->references('id')
                    ->on('users')
                    ->restrictOnDelete();
            }

            $table->foreign(
                'receiving_bank_account_id',
                'apa_bank_account_fk'
            )->references('id')
                ->on('receiving_bank_accounts')
                ->restrictOnDelete();

            $table->unique(
                ['organization_id', 'id'],
                'apa_org_id_unique'
            );

            $table->index(
                [
                    'organization_id',
                    'invoice_id',
                    'payer_user_id',
                    'is_active',
                ],
                'apa_payer_lookup_idx'
            );
        });

        Schema::table('academy_payment_submissions', function (Blueprint $table) {
            $table->unsignedBigInteger(
                'payment_authorization_id'
            )->nullable();

            $table->foreign(
                ['organization_id', 'payment_authorization_id'],
                'aps_payment_auth_fk'
            )->references(['organization_id', 'id'])
                ->on('academy_payment_authorizations')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('academy_payment_submissions', function (Blueprint $table) {
            $table->dropForeign(
                DB::connection()->getDriverName() === 'sqlite'
                    ? ['organization_id', 'payment_authorization_id']
                    : 'aps_payment_auth_fk'
            );

            $table->dropColumn('payment_authorization_id');
        });

        Schema::dropIfExists('academy_payment_authorizations');
    }
};
