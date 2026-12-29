<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'academy_payroll_obligation_items',
            function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('organization_id');
                $table->unsignedBigInteger('obligation_id');
                $table->unsignedBigInteger('class_session_id');
                $table->unsignedBigInteger('amount_minor');
                $table->timestamps();

                $table->unique(
                    ['organization_id', 'class_session_id'],
                    'apoi_org_class_unique'
                );

                $table->foreign(
                    'organization_id',
                    'apoi_org_fk'
                )->references('id')
                    ->on('organizations')
                    ->restrictOnDelete();

                $table->foreign(
                    ['organization_id', 'obligation_id'],
                    'apoi_obligation_fk'
                )->references(['organization_id', 'id'])
                    ->on('academy_outgoing_obligations')
                    ->restrictOnDelete();

                $table->foreign(
                    ['organization_id', 'class_session_id'],
                    'apoi_class_fk'
                )->references(['organization_id', 'id'])
                    ->on('academy_class_sessions')
                    ->restrictOnDelete();
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'academy_payroll_obligation_items'
        );
    }
};
