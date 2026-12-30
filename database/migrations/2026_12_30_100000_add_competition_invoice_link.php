<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(
            'academy_competition_registrations',
            function (Blueprint $table) {
                $table->unsignedBigInteger('invoice_id')->nullable();

                $table->foreign(
                    ['organization_id', 'invoice_id'],
                    'acr_invoice_org_fk'
                )->references([
                    'organization_id',
                    'id',
                ])->on('academy_invoices')
                    ->restrictOnDelete();

                $table->unique(
                    ['organization_id', 'invoice_id'],
                    'acr_invoice_uq'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::table(
            'academy_competition_registrations',
            function (Blueprint $table) {
                $table->dropForeign('acr_invoice_org_fk');
                $table->dropUnique('acr_invoice_uq');
                $table->dropColumn('invoice_id');
            }
        );
    }
};
