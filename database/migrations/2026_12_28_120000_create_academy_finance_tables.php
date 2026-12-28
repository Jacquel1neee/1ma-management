<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function tenant(Blueprint $table, string $key): void
    {
        $table->id();

        $table->unsignedBigInteger('organization_id');

        $table->foreign('organization_id', $key.'_org_fk')
            ->references('id')
            ->on('organizations')
            ->restrictOnDelete();

        $table->unique(
            ['organization_id', 'id'],
            $key.'_org_id_uq'
        );
    }

    private function relation(
        Blueprint $table,
        string $column,
        string $target,
        string $key
    ): void {
        $table->unsignedBigInteger($column);

        $table->foreign(
            ['organization_id', $column],
            $key
        )->references(['organization_id', 'id'])
            ->on($target)
            ->restrictOnDelete();
    }

    public function up(): void
    {
        Schema::create(
            'academy_membership_plans',
            function (Blueprint $table) {
                $this->tenant($table, 'amp');

                $table->string('name', 120);
                $table->string('billing_mode', 20);
                $table->unsignedBigInteger('monthly_fee_minor');
                $table->unsignedBigInteger('registration_fee_minor');
                $table->string('currency', 3);
                $table->boolean('is_active')->default(true);
                $table->foreignId('created_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->timestamps();
            }
        );

        Schema::create(
            'academy_student_memberships',
            function (Blueprint $table) {
                $this->tenant($table, 'asm');

                $this->relation(
                    $table,
                    'student_id',
                    'students',
                    'asm_student_fk'
                );

                $this->relation(
                    $table,
                    'plan_id',
                    'academy_membership_plans',
                    'asm_plan_fk'
                );

                $table->date('starts_on');
                $table->date('ends_on')->nullable();
                $table->date('next_billing_on')->nullable();
                $table->string('status', 20)->default('active');

                $table->string('billing_mode', 20);
                $table->unsignedBigInteger('monthly_fee_minor');
                $table->unsignedBigInteger('registration_fee_minor');
                $table->string('currency', 3);

                $table->foreignId('created_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->timestamps();

                $table->unique(
                    ['organization_id', 'student_id'],
                    'asm_student_uq'
                );

                $table->unique(
                    ['organization_id', 'id', 'student_id'],
                    'asm_student_link_uq'
                );
            }
        );

        Schema::create(
            'academy_invoices',
            function (Blueprint $table) {
                $this->tenant($table, 'ainv');

                $this->relation(
                    $table,
                    'student_id',
                    'students',
                    'ainv_student_fk'
                );

                $table->unsignedBigInteger('membership_id');

                $table->foreign(
                    ['organization_id', 'membership_id', 'student_id'],
                    'ainv_membership_fk'
                )->references(
                    ['organization_id', 'id', 'student_id']
                )->on('academy_student_memberships')
                    ->restrictOnDelete();

                $table->string('invoice_number', 80);
                $table->string('billing_key', 100);
                $table->date('period_start');
                $table->date('period_end');
                $table->date('issued_on');
                $table->date('due_on');

                $table->string('currency', 3);
                $table->unsignedBigInteger('total_minor');
                $table->string('status', 20)->default('issued');

                $table->foreignId('created_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->timestamps();

                $table->unique(
                    ['organization_id', 'invoice_number'],
                    'ainv_number_uq'
                );

                $table->unique(
                    ['organization_id', 'membership_id', 'billing_key'],
                    'ainv_billing_uq'
                );

                $table->index(
                    ['organization_id', 'status', 'due_on'],
                    'ainv_due_idx'
                );
            }
        );

        Schema::create(
            'academy_invoice_items',
            function (Blueprint $table) {
                $this->tenant($table, 'aii');

                $this->relation(
                    $table,
                    'invoice_id',
                    'academy_invoices',
                    'aii_invoice_fk'
                );

                $table->string('item_type', 30);
                $table->string('description', 200);
                $table->unsignedBigInteger('amount_minor');

                $table->timestamps();

                $table->unique(
                    ['organization_id', 'invoice_id', 'item_type'],
                    'aii_type_uq'
                );
            }
        );

        Schema::create(
            'academy_payment_submissions',
            function (Blueprint $table) {
                $this->tenant($table, 'aps');

                $this->relation(
                    $table,
                    'invoice_id',
                    'academy_invoices',
                    'aps_invoice_fk'
                );

                $table->unsignedBigInteger('amount_minor');
                $table->string('currency', 3);
                $table->date('transferred_on');
                $table->string('transfer_reference', 120);
                $table->string('proof_path', 255);
                $table->string('proof_sha256', 64);
                $table->string('status', 20)->default('pending');

                $table->foreignId('submitted_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->foreignId('reviewed_by')
                    ->nullable()
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->dateTime('reviewed_at_utc')->nullable();
                $table->string('review_reason', 500)->nullable();

                $table->timestamps();

                $table->index(
                    ['organization_id', 'status'],
                    'aps_status_idx'
                );
            }
        );

        Schema::create(
            'academy_payments',
            function (Blueprint $table) {
                $this->tenant($table, 'ap');

                $this->relation(
                    $table,
                    'submission_id',
                    'academy_payment_submissions',
                    'ap_submission_fk'
                );

                $table->unsignedBigInteger('amount_minor');
                $table->string('currency', 3);
                $table->date('received_on');
                $table->string('bank_reference', 120);

                $table->foreignId('confirmed_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->timestamps();

                $table->unique(
                    ['organization_id', 'submission_id'],
                    'ap_submission_uq'
                );

                $table->unique(
                    ['organization_id', 'bank_reference'],
                    'ap_reference_uq'
                );
            }
        );

        Schema::create(
            'academy_payment_allocations',
            function (Blueprint $table) {
                $this->tenant($table, 'apa');

                $this->relation(
                    $table,
                    'payment_id',
                    'academy_payments',
                    'apa_payment_fk'
                );

                $this->relation(
                    $table,
                    'invoice_id',
                    'academy_invoices',
                    'apa_invoice_fk'
                );

                $table->unsignedBigInteger('amount_minor');

                $table->timestamps();

                $table->unique(
                    ['organization_id', 'payment_id', 'invoice_id'],
                    'apa_allocation_uq'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_payment_allocations');
        Schema::dropIfExists('academy_payments');
        Schema::dropIfExists('academy_payment_submissions');
        Schema::dropIfExists('academy_invoice_items');
        Schema::dropIfExists('academy_invoices');
        Schema::dropIfExists('academy_student_memberships');
        Schema::dropIfExists('academy_membership_plans');
    }
};
