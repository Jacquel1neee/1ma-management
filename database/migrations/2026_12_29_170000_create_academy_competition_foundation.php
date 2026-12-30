<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academy_competitions', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')
                ->constrained('organizations')
                ->restrictOnDelete();

            $table->string('title');
            $table->string('organizer')->nullable();
            $table->string('venue')->nullable();
            $table->text('description')->nullable();

            $table->string('timezone', 64);
            $table->dateTime('starts_at_utc');
            $table->dateTime('registration_closes_at_utc');

            $table->string('status', 32)->default('draft');

            $table->foreignId('created_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->foreignId('published_by')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();

            $table->dateTime('published_at')->nullable();

            $table->foreignId('closed_by')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();

            $table->dateTime('closed_at')->nullable();

            $table->timestamps();

            $table->unique(
                ['organization_id', 'id'],
                'ac_comp_org_id_uq'
            );

            $table->index(
                ['organization_id', 'status', 'starts_at_utc'],
                'ac_comp_org_status_date_ix'
            );
        });

        Schema::create('academy_competition_divisions', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('competition_id');

            $table->string('discipline', 40);
            $table->string('name', 150);

            $table->unsignedSmallInteger('minimum_age')->nullable();
            $table->unsignedSmallInteger('maximum_age')->nullable();

            $table->string('gender', 20)->nullable();

            $table->string('minimum_belt', 50)->nullable();
            $table->string('maximum_belt', 50)->nullable();

            $table->unsignedInteger('minimum_weight_g')->nullable();
            $table->unsignedInteger('maximum_weight_g')->nullable();

            $table->unsignedBigInteger('fee_minor')->default(0);
            $table->char('currency', 3)->default('MYR');

            $table->foreignId('created_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestamps();

            $table->foreign(
                ['organization_id', 'competition_id'],
                'ac_div_comp_fk'
            )
                ->references(['organization_id', 'id'])
                ->on('academy_competitions')
                ->restrictOnDelete();

            $table->unique(
                ['organization_id', 'competition_id', 'name'],
                'ac_div_name_uq'
            );

            $table->unique(
                ['organization_id', 'competition_id', 'id'],
                'ac_div_org_comp_id_uq'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_competition_divisions');
        Schema::dropIfExists('academy_competitions');
    }
};
