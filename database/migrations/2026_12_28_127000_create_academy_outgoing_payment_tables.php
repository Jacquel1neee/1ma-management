<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academy_outgoing_obligations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('recipient_user_id');
            $table->unsignedBigInteger('created_by');

            $table->string('category', 30);
            $table->string('description', 200);
            $table->string('obligation_number', 80);
            $table->char('currency', 3);
            $table->unsignedBigInteger('total_minor');

            $table->date('issued_on');
            $table->date('due_on')->nullable();

            $table->string('status', 20)->default('issued');

            $table->timestamps();

            $table->foreign('organization_id', 'aoo_org_fk')
                ->references('id')->on('organizations')
                ->restrictOnDelete();

            $table->foreign('recipient_user_id', 'aoo_recipient_fk')
                ->references('id')->on('users')
                ->restrictOnDelete();

            $table->foreign('created_by', 'aoo_creator_fk')
                ->references('id')->on('users')
                ->restrictOnDelete();

            $table->unique(
                ['organization_id', 'id'],
                'aoo_org_id_uq'
            );

            $table->unique(
                ['organization_id', 'id', 'recipient_user_id'],
                'aoo_org_id_recipient_uq'
            );

            $table->unique(
                ['organization_id', 'obligation_number'],
                'aoo_number_uq'
            );

            $table->index(
                ['organization_id', 'recipient_user_id', 'status'],
                'aoo_recipient_status_idx'
            );
        });

        Schema::create('academy_outgoing_submissions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('obligation_id');

            $table->unsignedBigInteger('payer_user_id');
            $table->unsignedBigInteger('recipient_user_id');
            $table->unsignedBigInteger('receiving_bank_account_id');

            $table->unsignedBigInteger('previous_submission_id')->nullable();

            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->date('transferred_on');
            $table->string('transfer_reference', 120);

            $table->string('proof_path', 255);
            $table->char('proof_sha256', 64);
            $table->text('bank_account_snapshot');

            $table->string('status', 20)->default('pending');
            $table->unsignedBigInteger('actual_received_minor')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->dateTime('reviewed_at_utc')->nullable();
            $table->string('issue_code', 40)->nullable();
            $table->string('review_reason', 500)->nullable();

            $table->timestamps();

            $table->foreign(
                ['organization_id', 'obligation_id', 'recipient_user_id'],
                'aos_obligation_fk'
            )->references(
                ['organization_id', 'id', 'recipient_user_id']
            )->on('academy_outgoing_obligations')
                ->restrictOnDelete();

            $table->foreign('payer_user_id', 'aos_payer_fk')
                ->references('id')->on('users')
                ->restrictOnDelete();

            $table->foreign('recipient_user_id', 'aos_recipient_fk')
                ->references('id')->on('users')
                ->restrictOnDelete();

            $table->foreign('reviewed_by', 'aos_reviewer_fk')
                ->references('id')->on('users')
                ->restrictOnDelete();

            $table->foreign('receiving_bank_account_id', 'aos_bank_fk')
                ->references('id')->on('receiving_bank_accounts')
                ->restrictOnDelete();

            $table->unique(
                ['organization_id', 'id'],
                'aos_org_id_uq'
            );

            $table->unique(
                ['organization_id', 'id', 'obligation_id'],
                'aos_org_obligation_uq'
            );

            $table->foreign(
                ['organization_id', 'previous_submission_id', 'obligation_id'],
                'aos_previous_fk'
            )->references(
                ['organization_id', 'id', 'obligation_id']
            )->on('academy_outgoing_submissions')
                ->restrictOnDelete();

            $table->unique(
                ['organization_id', 'previous_submission_id'],
                'aos_previous_uq'
            );

            $table->index(
                ['organization_id', 'obligation_id', 'status'],
                'aos_obligation_status_idx'
            );

            $table->index(
                ['organization_id', 'recipient_user_id', 'status'],
                'aos_recipient_status_idx'
            );
        });

        Schema::create('academy_outgoing_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('obligation_id');
            $table->unsignedBigInteger('submission_id');

            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);

            $table->date('received_on');
            $table->string('bank_reference', 120);
            $table->unsignedBigInteger('confirmed_by');

            $table->timestamps();

            $table->foreign(
                ['organization_id', 'submission_id', 'obligation_id'],
                'aop_submission_fk'
            )->references(
                ['organization_id', 'id', 'obligation_id']
            )->on('academy_outgoing_submissions')
                ->restrictOnDelete();

            $table->foreign('confirmed_by', 'aop_confirmer_fk')
                ->references('id')->on('users')
                ->restrictOnDelete();

            $table->unique(
                ['organization_id', 'id'],
                'aop_org_id_uq'
            );

            $table->unique(
                ['organization_id', 'submission_id'],
                'aop_submission_uq'
            );

            $table->index(
                ['organization_id', 'obligation_id'],
                'aop_obligation_idx'
            );
        });

        Schema::create('academy_outgoing_receipt_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('submission_id');
            $table->unsignedBigInteger('actor_id');

            $table->string('event_type', 40);
            $table->string('previous_status', 20)->nullable();
            $table->string('new_status', 20);
            $table->unsignedBigInteger('actual_received_minor')->nullable();
            $table->string('issue_code', 40)->nullable();
            $table->string('remarks', 500)->nullable();
            $table->dateTime('occurred_at_utc');

            $table->foreign(
                ['organization_id', 'submission_id'],
                'aore_submission_fk'
            )->references(['organization_id', 'id'])
                ->on('academy_outgoing_submissions')
                ->restrictOnDelete();

            $table->foreign('actor_id', 'aore_actor_fk')
                ->references('id')->on('users')
                ->restrictOnDelete();

            $table->index(
                ['organization_id', 'submission_id'],
                'aore_submission_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_outgoing_receipt_events');
        Schema::dropIfExists('academy_outgoing_payments');
        Schema::dropIfExists('academy_outgoing_submissions');
        Schema::dropIfExists('academy_outgoing_obligations');
    }
};
