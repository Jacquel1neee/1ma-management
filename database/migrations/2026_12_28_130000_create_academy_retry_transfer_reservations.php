<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('receiving_bank_accounts', function (Blueprint $table) {
            $table->unique(
                ['organization_id', 'id', 'recipient_user_id'],
                'rba_retry_tenant_recipient_unique'
            );

            $table->unique(
                ['organization_id', 'id'],
                'rba_retry_tenant_bank_unique'
            );
        });

        foreach (['incoming', 'outgoing'] as $direction) {
            $prefix = $direction === 'incoming' ? 'airt' : 'aort';

            $authorizations = 'academy_'.$direction.'_retry_authorizations';

            Schema::table($authorizations, function (Blueprint $table) use ($prefix) {
                $table->unique(
                    ['organization_id', 'id', 'payer_user_id', 'recipient_user_id'],
                    $prefix.'_auth_identity_unique'
                );
            });

            Schema::create(
                'academy_'.$direction.'_retry_reservations',
                function (Blueprint $table) use ($prefix, $authorizations, $direction) {
                    $table->id();

                    $table->unsignedBigInteger('organization_id');
                    $table->unsignedBigInteger('authorization_id');
                    $table->unsignedBigInteger('payer_user_id');
                    $table->unsignedBigInteger('recipient_user_id');
                    $table->unsignedBigInteger('receiving_bank_account_id');

                    $table->unsignedBigInteger('amount_minor');
                    $table->text('bank_snapshot');
                    $table->string('currency', 3);

                    $table->string('status', 30)->default('reserved');

                    $table->timestamp('reserved_at_utc');
                    $table->timestamp('transfer_deadline_at_utc');

                    $table->timestamp('payer_no_transfer_at_utc')->nullable();
                    $table->timestamp('closed_at_utc')->nullable();
                    $table->unsignedBigInteger('closed_by')->nullable();
                    $table->string('closure_reason', 500)->nullable();

                    $table->timestamps();

                    $table->unique(
                        'authorization_id',
                        $prefix.'_authorization_unique'
                    );

                    $table->index(
                        ['organization_id', 'status'],
                        $prefix.'_org_status_idx'
                    );

                    $table->foreign(
                        'organization_id',
                        $prefix.'m130000__org_fk'
                    )->references('id')
                        ->on('organizations')
                        ->restrictOnDelete();

                    $table->foreign(
                        ['organization_id', 'authorization_id', 'payer_user_id', 'recipient_user_id'],
                        $prefix.'_auth_fk'
                    )->references(['organization_id', 'id', 'payer_user_id', 'recipient_user_id'])
                        ->on($authorizations)
                        ->restrictOnDelete();

                    foreach ([
                        'payer_user_id' => 'payer',
                        'recipient_user_id' => 'recipient',
                        'closed_by' => 'closer',
                    ] as $column => $name) {
                        $table->foreign(
                            $column,
                            $prefix.'_'.$name.'_fk'
                        )->references('id')
                            ->on('users')
                            ->restrictOnDelete();
                    }

                    if ($direction === 'incoming') {
                        $table->foreign(
                            ['organization_id', 'receiving_bank_account_id'],
                            $prefix.'_bank_fk'
                        )->references(['organization_id', 'id'])
                            ->on('receiving_bank_accounts')
                            ->restrictOnDelete();
                    } else {
                        $table->foreign(
                            ['organization_id', 'receiving_bank_account_id', 'recipient_user_id'],
                            $prefix.'_bank_fk'
                        )->references(['organization_id', 'id', 'recipient_user_id'])
                            ->on('receiving_bank_accounts')
                            ->restrictOnDelete();
                    }
                }
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_outgoing_retry_reservations');
        Schema::dropIfExists('academy_incoming_retry_reservations');

        foreach (['incoming' => 'airt', 'outgoing' => 'aort'] as $direction => $prefix) {
            Schema::table('academy_'.$direction.'_retry_authorizations', function (Blueprint $table) use ($prefix) {
                $table->dropUnique($prefix.'_auth_identity_unique');
            });
        }

        Schema::table('receiving_bank_accounts', function (Blueprint $table) {
            $table->dropUnique('rba_retry_tenant_recipient_unique');
            $table->dropUnique('rba_retry_tenant_bank_unique');
        });
    }
};
