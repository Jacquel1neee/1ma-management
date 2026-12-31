<?php

namespace Tests\Feature\Authorization;

use App\Services\AcademySettlementAccessPolicy as Policy;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AcademySettlementAccessPolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(app()->environment('testing'));

        $this->assertSame(
            'sqlite',
            DB::connection()->getDriverName()
        );

        $this->assertSame(
            ':memory:',
            DB::connection()->getDatabaseName()
        );

        foreach (
            DB::select('PRAGMA database_list') as $database
        ) {
            $this->assertSame('', $database->file);
        }

        Schema::create(
            'organizations',
            function (Blueprint $table) {
                $table->id();
                $table->boolean('is_active');
            }
        );

        Schema::create(
            'academy_module_revisions',
            function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('organization_id');
                $table->unsignedInteger('version');
                $table->text('enabled_modules');
            }
        );

        DB::table('organizations')->insert([
            ['id' => 101, 'is_active' => true],
            ['id' => 202, 'is_active' => true],
            ['id' => 303, 'is_active' => false],
        ]);

        config([
            'organization.authorization_enabled' => true,
            'academy-modules.enforcement_enabled' => true,
            'academy-modules.legacy_unconfigured_enabled' => false,
        ]);
    }

    private function policy(): Policy
    {
        return app(Policy::class);
    }

    private function revision(
        int $organizationId,
        array $modules
    ): void {
        DB::table('academy_module_revisions')->insert([
            'organization_id' => $organizationId,
            'version' => 1,
            'enabled_modules' => json_encode(
                $modules,
                JSON_THROW_ON_ERROR
            ),
        ]);
    }

    public function test_enabled_finance_is_operational(): void
    {
        $this->revision(101, ['finance']);

        $this->assertSame(
            Policy::OPERATIONAL,
            $this->policy()->mode(101, 'finance')
        );
    }

    public function test_disabled_finance_is_settlement_candidate(): void
    {
        $this->revision(101, ['students']);

        $this->assertSame(
            Policy::SETTLEMENT_ONLY,
            $this->policy()->mode(101, 'finance')
        );
    }

    public function test_disabled_payroll_is_settlement_candidate(): void
    {
        $this->revision(
            101,
            ['coaching', 'finance', 'teaching']
        );

        $this->assertSame(
            Policy::SETTLEMENT_ONLY,
            $this->policy()->mode(101, 'payroll')
        );
    }

    public function test_mode_is_independent_per_academy(): void
    {
        $this->revision(101, ['finance']);
        $this->revision(202, ['students']);

        $this->assertSame(
            Policy::OPERATIONAL,
            $this->policy()->mode(101, 'finance')
        );

        $this->assertSame(
            Policy::SETTLEMENT_ONLY,
            $this->policy()->mode(202, 'finance')
        );
    }

    public function test_inactive_academy_is_denied(): void
    {
        $this->revision(303, ['finance']);

        $this->assertSame(
            Policy::DENIED,
            $this->policy()->mode(303, 'finance')
        );
    }

    public function test_missing_academy_is_denied(): void
    {
        $this->assertSame(
            Policy::DENIED,
            $this->policy()->mode(999, 'finance')
        );
    }

    public function test_invalid_academy_id_is_denied(): void
    {
        foreach ([0, -1] as $id) {
            $this->assertSame(
                Policy::DENIED,
                $this->policy()->mode($id, 'finance')
            );
        }
    }

    public function test_unknown_module_is_denied(): void
    {
        $this->revision(101, ['finance']);

        $this->assertSame(
            Policy::DENIED,
            $this->policy()->mode(101, 'unknown')
        );
    }

    public function test_unconfigured_academy_is_denied(): void
    {
        $this->assertSame(
            Policy::DENIED,
            $this->policy()->mode(101, 'finance')
        );
    }

    public function test_legacy_fallback_does_not_grant_settlement(): void
    {
        config([
            'academy-modules.legacy_unconfigured_enabled' => true,
        ]);

        $this->assertSame(
            Policy::DENIED,
            $this->policy()->mode(101, 'finance')
        );
    }

    public function test_missing_revision_schema_is_denied(): void
    {
        Schema::drop('academy_module_revisions');

        $this->assertSame(
            Policy::DENIED,
            $this->policy()->mode(101, 'finance')
        );
    }

    public function test_missing_organization_schema_is_denied(): void
    {
        Schema::drop('organizations');

        $this->assertSame(
            Policy::DENIED,
            $this->policy()->mode(101, 'finance')
        );
    }

    public function test_invalid_revision_json_is_denied(): void
    {
        DB::table('academy_module_revisions')->insert([
            'organization_id' => 101,
            'version' => 1,
            'enabled_modules' => '{invalid-json',
        ]);

        $this->assertSame(
            Policy::DENIED,
            $this->policy()->mode(101, 'finance')
        );
    }

    public function test_unknown_revision_module_is_denied(): void
    {
        $this->revision(
            101,
            ['finance', 'unknown-module']
        );

        $this->assertSame(
            Policy::DENIED,
            $this->policy()->mode(101, 'finance')
        );
    }

    public function test_invalid_dependency_revision_is_denied(): void
    {
        $this->revision(101, ['payroll']);

        $this->assertSame(
            Policy::DENIED,
            $this->policy()->mode(101, 'payroll')
        );

        $this->assertSame(
            Policy::DENIED,
            $this->policy()->mode(101, 'finance')
        );
    }

    public function test_organization_authorization_required(): void
    {
        $this->revision(101, ['finance']);

        config([
            'organization.authorization_enabled' => false,
        ]);

        $this->assertSame(
            Policy::DENIED,
            $this->policy()->mode(101, 'finance')
        );
    }

    public function test_disabled_enforcement_is_legacy_not_settlement(): void
    {
        config([
            'academy-modules.enforcement_enabled' => false,
        ]);

        $this->assertSame(
            Policy::LEGACY,
            $this->policy()->mode(101, 'finance')
        );

        $this->assertFalse(
            $this->policy()->permitsOperationClass(
                Policy::LEGACY,
                Policy::SUBMIT_INCOMING
            )
        );
    }

    public function test_operational_mode_recognizes_new_business(): void
    {
        foreach ([
            Policy::CREATE_INVOICE,
            Policy::CREATE_OBLIGATION,
            Policy::SUBMIT_INCOMING,
            Policy::SUBMIT_OUTGOING,
        ] as $operation) {
            $this->assertTrue(
                $this->policy()->permitsOperationClass(
                    Policy::OPERATIONAL,
                    $operation
                )
            );
        }
    }

    public function test_settlement_mode_rejects_new_business(): void
    {
        foreach ([
            Policy::CREATE_INVOICE,
            Policy::CREATE_OBLIGATION,
        ] as $operation) {
            $this->assertFalse(
                $this->policy()->permitsOperationClass(
                    Policy::SETTLEMENT_ONLY,
                    $operation
                )
            );
        }
    }

    public function test_settlement_mode_classifies_existing_payment_operations(): void
    {
        foreach ([
            Policy::SUBMIT_INCOMING,
            Policy::REVIEW_INCOMING,
            Policy::RECONCILE_INCOMING,
            Policy::SUBMIT_OUTGOING,
            Policy::REVIEW_OUTGOING,
            Policy::RECONCILE_OUTGOING,
            Policy::GENERATE_EARNED_PAYROLL,
            Policy::READ_HISTORY,
            Policy::AUTHORIZE_INCOMING_RETRY,
            Policy::AUTHORIZE_OUTGOING_RETRY,
        ] as $operation) {
            $this->assertTrue(
                $this->policy()->permitsOperationClass(
                    Policy::SETTLEMENT_ONLY,
                    $operation
                )
            );
        }
    }

    public function test_unknown_operations_fail_closed(): void
    {
        foreach ([
            Policy::OPERATIONAL,
            Policy::SETTLEMENT_ONLY,
            Policy::DENIED,
            Policy::LEGACY,
        ] as $mode) {
            foreach ([
                '',
                'create_teaching',
                'approve_new_grading',
                'delete_ledger',
                'arbitrary_operation',
            ] as $operation) {
                $this->assertFalse(
                    $this->policy()->permitsOperationClass(
                        $mode,
                        $operation
                    )
                );
            }
        }
    }

    public function test_denied_and_unknown_modes_reject_settlement(): void
    {
        foreach ([
            Policy::DENIED,
            'unknown',
            '',
        ] as $mode) {
            $this->assertFalse(
                $this->policy()->permitsOperationClass(
                    $mode,
                    Policy::REVIEW_INCOMING
                )
            );

            $this->assertFalse(
                $this->policy()->permitsOperationClass(
                    $mode,
                    Policy::READ_HISTORY
                )
            );
        }
    }

    public function test_policy_classification_does_not_mutate_configuration(): void
    {
        $this->revision(101, ['finance']);
        $this->revision(202, ['students']);

        $before = DB::table('academy_module_revisions')
            ->orderBy('id')
            ->get()
            ->toJson();

        $this->policy()->mode(101, 'finance');
        $this->policy()->mode(202, 'finance');
        $this->policy()->mode(999, 'finance');

        $this->assertSame(
            $before,
            DB::table('academy_module_revisions')
                ->orderBy('id')
                ->get()
                ->toJson()
        );
    }
}
