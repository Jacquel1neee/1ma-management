<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('academy_payment_submissions', function (Blueprint $table) {
            $table->unsignedBigInteger('receiving_bank_account_id')->nullable();

            $table->unsignedBigInteger('previous_submission_id')->nullable();

            $table->unsignedBigInteger('recipient_user_id')->nullable();

            $table->text('bank_account_snapshot')->nullable();

            $table->string('issue_code', 40)->nullable();

            $table->unsignedBigInteger('actual_received_minor')->nullable();

            $table->foreign(
                'receiving_bank_account_id',
                'aps_receiving_bank_fk'
            )->references('id')
                ->on('receiving_bank_accounts')
                ->restrictOnDelete();

            $table->foreign(
                ['organization_id', 'previous_submission_id'],
                'aps_previous_submission_fk'
            )->references(['organization_id', 'id'])
                ->on('academy_payment_submissions')
                ->restrictOnDelete();

            $table->foreign(
                'recipient_user_id',
                'aps_recipient_user_fk'
            )->references('id')
                ->on('users')
                ->restrictOnDelete();

            $table->unique(
                ['organization_id', 'previous_submission_id'],
                'aps_previous_submission_unique'
            );
        });

        Schema::create('academy_payment_receipt_events', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('submission_id');
            $table->unsignedBigInteger('actor_id');

            $table->string('event_type', 40);
            $table->string('previous_status', 30)->nullable();
            $table->string('new_status', 30);

            $table->unsignedBigInteger('actual_received_minor')->nullable();

            $table->string('issue_code', 40)->nullable();
            $table->string('remarks', 500)->nullable();

            $table->dateTime('occurred_at_utc');

            $table->foreign(
                'organization_id',
                'apre_organization_fk'
            )->references('id')
                ->on('organizations')
                ->restrictOnDelete();

            $table->foreign(
                ['organization_id', 'submission_id'],
                'apre_submission_fk'
            )->references(['organization_id', 'id'])
                ->on('academy_payment_submissions')
                ->restrictOnDelete();

            $table->foreign(
                'actor_id',
                'apre_actor_fk'
            )->references('id')
                ->on('users')
                ->restrictOnDelete();

            $table->index(
                ['organization_id', 'submission_id', 'id'],
                'apre_submission_history_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_payment_receipt_events');

        Schema::table('academy_payment_submissions', function (Blueprint $table) {
            $table->dropForeign(
                DB::connection()->getDriverName() === 'sqlite'
                    ? ['receiving_bank_account_id']
                    : 'aps_receiving_bank_fk'
            );
            $table->dropForeign(
                DB::connection()->getDriverName() === 'sqlite'
                    ? ['organization_id', 'previous_submission_id']
                    : 'aps_previous_submission_fk'
            );
            $table->dropForeign(
                DB::connection()->getDriverName() === 'sqlite'
                    ? ['recipient_user_id']
                    : 'aps_recipient_user_fk'
            );

            $table->dropUnique('aps_previous_submission_unique');

            $table->dropColumn([
                'receiving_bank_account_id',
                'previous_submission_id',
                'recipient_user_id',
                'bank_account_snapshot',
                'issue_code',
                'actual_received_minor',
            ]);
        });
    }
};
