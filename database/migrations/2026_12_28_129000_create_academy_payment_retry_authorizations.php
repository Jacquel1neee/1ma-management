<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach ([
            'incoming' => 'academy_payment_submissions',
            'outgoing' => 'academy_outgoing_submissions',
        ] as $direction => $submissionTable) {
            $tableName = 'academy_'.$direction.'_retry_authorizations';
            $prefix = 'retry_'.$direction;

            Schema::create(
                $tableName,
                function (Blueprint $table) use (
                    $submissionTable,
                    $prefix
                ): void {
                    $table->id();

                    $table->unsignedBigInteger('organization_id');
                    $table->unsignedBigInteger('submission_id');

                    $table->unsignedBigInteger('payer_user_id');
                    $table->unsignedBigInteger('recipient_user_id');
                    $table->unsignedBigInteger('authorized_by');

                    $table->string('resolution', 30);
                    $table->string('reason', 500);

                    $table->unsignedBigInteger('maximum_minor');
                    $table->string('currency', 3);

                    $table->timestamp('authorized_at_utc');
                    $table->timestamp('expires_at_utc');

                    $table->timestamp('revoked_at_utc')->nullable();
                    $table->timestamp('consumed_at_utc')->nullable();

                    $table->unsignedBigInteger(
                        'replacement_submission_id'
                    )->nullable();

                    $table->timestamps();

                    $table->foreign(
                        'organization_id',
                        $prefix.'_org_fk'
                    )->references('id')
                        ->on('organizations')
                        ->restrictOnDelete();

                    $table->foreign(
                        ['organization_id', 'submission_id'],
                        $prefix.'_source_fk'
                    )->references(['organization_id', 'id'])
                        ->on($submissionTable)
                        ->restrictOnDelete();

                    $table->foreign(
                        [
                            'organization_id',
                            'replacement_submission_id',
                        ],
                        $prefix.'_replacement_fk'
                    )->references(['organization_id', 'id'])
                        ->on($submissionTable)
                        ->restrictOnDelete();

                    foreach ([
                        'payer_user_id' => 'payer',
                        'recipient_user_id' => 'recipient',
                        'authorized_by' => 'actor',
                    ] as $column => $suffix) {
                        $table->foreign(
                            $column,
                            $prefix.'_'.$suffix.'_fk'
                        )->references('id')
                            ->on('users')
                            ->restrictOnDelete();
                    }

                    $table->unique(
                        [
                            'organization_id',
                            'replacement_submission_id',
                        ],
                        $prefix.'_replacement_uq'
                    );

                    $table->index(
                        [
                            'organization_id',
                            'submission_id',
                            'expires_at_utc',
                        ],
                        $prefix.'_lookup_idx'
                    );
                }
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'academy_outgoing_retry_authorizations'
        );

        Schema::dropIfExists(
            'academy_incoming_retry_authorizations'
        );
    }
};
