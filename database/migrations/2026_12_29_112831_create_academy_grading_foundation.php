<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academy_grading_events', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')
                ->constrained('organizations')
                ->restrictOnDelete();

            $table->string('title');
            $table->string('venue')->nullable();
            $table->text('description')->nullable();

            $table->dateTime('starts_at_utc');
            $table->dateTime('registration_closes_at_utc');

            $table->string('status', 24)->default('draft');

            $table->foreignId('created_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestamps();

            $table->unique(
                ['organization_id', 'id'],
                'age_org_id_uq'
            );

            $table->index(
                ['organization_id', 'status', 'starts_at_utc'],
                'age_org_status_start_idx'
            );
        });

        Schema::create('academy_grading_rules', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')
                ->constrained('organizations')
                ->restrictOnDelete();

            $table->unsignedBigInteger('grading_event_id');

            $table->string('from_belt_rank', 50);
            $table->unsignedTinyInteger('from_dan')->default(0);

            $table->string('to_belt_rank', 50);
            $table->unsignedTinyInteger('to_dan')->default(0);

            $table->unsignedInteger('minimum_attendance')
                ->nullable();

            $table->unsignedInteger('attendance_lookback_days')
                ->nullable();

            $table->unsignedBigInteger('fee_minor')->default(0);
            $table->char('currency', 3);

            $table->timestamps();

            $table->foreign(
                ['organization_id', 'grading_event_id'],
                'agr_org_event_fk'
            )->references(
                ['organization_id', 'id']
            )->on('academy_grading_events')
                ->restrictOnDelete();

            $table->unique(
                ['organization_id', 'grading_event_id', 'id'],
                'agr_org_event_id_uq'
            );

            $table->unique([
                'organization_id',
                'grading_event_id',
                'from_belt_rank',
                'from_dan',
                'to_belt_rank',
                'to_dan',
            ], 'agr_transition_uq');
        });

        Schema::create('academy_grading_applications', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')
                ->constrained('organizations')
                ->restrictOnDelete();

            $table->unsignedBigInteger('grading_event_id');
            $table->unsignedBigInteger('grading_rule_id');
            $table->unsignedBigInteger('student_id');

            $table->unsignedBigInteger('guardian_id')
                ->nullable();

            $table->foreignId('submitted_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->string('status', 24)->default('pending');

            $table->string('from_belt_rank', 50);
            $table->unsignedTinyInteger('from_dan')->default(0);

            $table->string('to_belt_rank', 50);
            $table->unsignedTinyInteger('to_dan')->default(0);

            $table->unsignedInteger('attendance_count')
                ->nullable();

            $table->unsignedBigInteger('fee_minor');
            $table->char('currency', 3);

            $table->unsignedBigInteger('invoice_id')->nullable();

            $table->foreignId('reviewed_by')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_reason')->nullable();

            $table->string('exam_attendance', 24)->nullable();
            $table->string('result', 24)->nullable();

            $table->foreignId('result_recorded_by')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestamp('result_recorded_at')->nullable();
            $table->text('result_notes')->nullable();

            $table->timestamps();

            $table->foreign(
                ['organization_id', 'grading_event_id'],
                'aga_org_event_fk'
            )->references(
                ['organization_id', 'id']
            )->on('academy_grading_events')
                ->restrictOnDelete();

            $table->foreign([
                'organization_id',
                'grading_event_id',
                'grading_rule_id',
            ], 'aga_org_rule_fk')->references([
                'organization_id',
                'grading_event_id',
                'id',
            ])->on('academy_grading_rules')
                ->restrictOnDelete();

            $table->foreign(
                ['organization_id', 'student_id'],
                'aga_org_student_fk'
            )->references(
                ['organization_id', 'id']
            )->on('students')
                ->restrictOnDelete();

            $table->foreign(
                ['organization_id', 'guardian_id'],
                'aga_org_guardian_fk'
            )->references(
                ['organization_id', 'id']
            )->on('guardians')
                ->restrictOnDelete();

            $table->foreign(
                ['organization_id', 'invoice_id'],
                'aga_org_invoice_fk'
            )->references(
                ['organization_id', 'id']
            )->on('academy_invoices')
                ->restrictOnDelete();

            $table->unique(
                ['organization_id', 'grading_event_id', 'student_id'],
                'aga_event_student_uq'
            );

            $table->unique(
                ['organization_id', 'id', 'student_id'],
                'aga_org_id_student_uq'
            );

            $table->unique(
                ['organization_id', 'invoice_id'],
                'aga_org_invoice_uq'
            );

            $table->index(
                ['organization_id', 'status'],
                'aga_org_status_idx'
            );
        });

        Schema::create('academy_belt_promotions', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')
                ->constrained('organizations')
                ->restrictOnDelete();

            $table->unsignedBigInteger('grading_application_id');
            $table->unsignedBigInteger('student_id');

            $table->string('from_belt_rank', 50);
            $table->unsignedTinyInteger('from_dan')->default(0);

            $table->string('to_belt_rank', 50);
            $table->unsignedTinyInteger('to_dan')->default(0);

            $table->foreignId('promoted_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestamp('promoted_at');
            $table->timestamps();

            $table->foreign([
                'organization_id',
                'grading_application_id',
                'student_id',
            ], 'abp_org_application_fk')->references([
                'organization_id',
                'id',
                'student_id',
            ])->on('academy_grading_applications')
                ->restrictOnDelete();

            $table->foreign(
                ['organization_id', 'student_id'],
                'abp_org_student_fk'
            )->references(
                ['organization_id', 'id']
            )->on('students')
                ->restrictOnDelete();

            $table->unique(
                ['organization_id', 'grading_application_id'],
                'abp_application_uq'
            );

            $table->index(
                ['organization_id', 'student_id', 'promoted_at'],
                'abp_student_history_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_belt_promotions');
        Schema::dropIfExists('academy_grading_applications');
        Schema::dropIfExists('academy_grading_rules');
        Schema::dropIfExists('academy_grading_events');
    }
};
