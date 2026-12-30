<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(
            'academy_competition_divisions',
            function (Blueprint $table) {
                $table->string('team_fee_mode', 32)->nullable();
            }
        );

        Schema::create(
            'academy_competition_team_charges',
            function (Blueprint $table) {
                $table->id();

                $table->unsignedBigInteger('organization_id');
                $table->unsignedBigInteger('team_id');
                $table->unsignedBigInteger('team_member_id');
                $table->unsignedBigInteger('student_id');
                $table->unsignedBigInteger('invoice_id');

                $table->foreignId('payer_user_id')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->string('fee_mode', 32);
                $table->unsignedBigInteger('fee_minor');
                $table->char('currency', 3);

                $table->foreignId('created_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->timestamps();

                $table->foreign([
                    'organization_id',
                    'team_id',
                    'team_member_id',
                    'student_id',
                ], 'actc_member_fk')->references([
                    'organization_id',
                    'team_id',
                    'id',
                    'student_id',
                ])->on('academy_competition_team_members')
                    ->restrictOnDelete();

                $table->foreign([
                    'organization_id',
                    'invoice_id',
                ], 'actc_invoice_fk')->references([
                    'organization_id',
                    'id',
                ])->on('academy_invoices')
                    ->restrictOnDelete();

                $table->unique([
                    'organization_id',
                    'team_id',
                    'student_id',
                ], 'actc_team_student_uq');

                $table->unique([
                    'organization_id',
                    'invoice_id',
                ], 'actc_invoice_uq');
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_competition_team_charges');

        Schema::table(
            'academy_competition_divisions',
            function (Blueprint $table) {
                $table->dropColumn('team_fee_mode');
            }
        );
    }
};
