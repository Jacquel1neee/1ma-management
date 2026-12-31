<?php

namespace Tests\Feature\Authorization;

use App\Models\AcademyOutgoingObligation;
use App\Models\AcademyOutgoingRetryAuthorization;
use App\Models\AcademyOutgoingRetryTransferReservation;
use App\Models\AcademyOutgoingSubmission;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\ReceivingBankAccount;
use App\Models\User;
use App\Services\AcademyBillingPeriod;
use App\Services\AcademyModuleFinancialProtection;
use App\Services\AcademyModuleRegistry;
use App\Services\AcademyModuleRuntime;
use App\Services\AcademyOutgoingObligationService;
use App\Services\AcademyOutgoingPaymentService;
use App\Services\AcademyPaymentNotificationService;
use App\Services\AcademyPaymentProofStorage;
use App\Services\AcademyPaymentRetryAuthorizationService;
use App\Services\AcademyPaymentRetryLifecycle;
use App\Services\AcademyPayrollObligationOverview;
use App\Services\AcademyPayrollSettlementService;
use App\Services\AcademyRetryReservationGuard;
use App\Services\AcademyRetryTransferReservationLifecycle;
use App\Services\AcademySettlementAccessPolicy;
use App\Services\OrganizationAuthorization;
use App\Services\OrganizationContext;
use App\Services\OrganizationStaffAuthorization;
use App\Services\PlatformContext;
use App\Services\PlatformDeveloperAuthorization;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class AcademyOutgoingPaymentLifecycleHttpTest extends TestCase
{
    private Organization $academy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(
            ':memory:',
            config('database.connections.sqlite.database')
        );

        DB::purge('sqlite');

        $this->artisan('migrate', [
            '--database' => 'sqlite',
            '--force' => true,
        ])->assertSuccessful();

        $this->assertSame(0, DB::transactionLevel());

        $this->beforeApplicationDestroyed(
            fn () => DB::purge('sqlite')
        );

        Storage::fake('local');

        $this->seed(RolePermissionSeeder::class);

        config([
            'organization.authorization_enabled' => true,
            'organization.switching_enabled' => false,
            'organization.staff_routes_enabled' => false,
            'platform.monitoring_enabled' => false,
        ]);

        $this->academy = Organization::query()
            ->where('slug', '1ma-sungai-long')
            ->firstOrFail();

        Route::middleware(['web', 'auth'])
            ->post('/__tests/outgoing-obligation', function (
                Request $request,
                AcademyOutgoingObligationService $service
            ) {
                $data = $request->validate([
                    'organization_id' => 'required|integer',
                    'recipient_id' => 'required|integer',
                    'category' => 'required|string',
                    'description' => 'required|string',
                    'amount_minor' => 'required|integer',
                    'due_on' => 'nullable|string',
                ]);

                $id = $service->create(
                    $request,
                    (int) $data['organization_id'],
                    (int) $data['recipient_id'],
                    $data['category'],
                    $data['description'],
                    (int) $data['amount_minor'],
                    $data['due_on'] ?? null
                );

                return response()->json(['id' => $id], 201);
            });

        Route::middleware(['web', 'auth'])
            ->get('/__tests/outgoing-obligation/{org}/{id}', function (
                Request $request,
                AcademyOutgoingObligationService $service,
                int $org,
                int $id
            ) {
                return response()->json(
                    $service->outstanding($request, $org, $id)
                );
            });
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $user->assignRole($role);

        $membership = DB::table('organization_memberships')
            ->insertGetId([
                'organization_id' => $this->academy->id,
                'user_id' => $user->id,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        DB::table('organization_user_roles')->insert([
            'membership_id' => $membership,
            'role_id' => Role::findByName($role, 'web')->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }

    private function loginAs(User $user, string $role): void
    {
        $this->actingAs($user)->withSession([
            OrganizationContext::SESSION_KEY => [
                'user_id' => $user->id,
                'organization_id' => (int) $this->academy->id,
            ],
            config('active-role.session_key') => [
                'user_id' => $user->id,
                'role' => $role,
            ],
        ]);
    }

    private function payload(User $recipient): array
    {
        return [
            'organization_id' => $this->academy->id,
            'recipient_id' => $recipient->id,
            'category' => 'allowance',
            'description' => 'Management allowance',
            'amount_minor' => 20000,
        ];
    }

    private function createObligation(): array
    {
        $owner = $this->staff('owner');
        $coach = $this->staff('coach');

        $this->loginAs($owner, 'owner');

        $id = $this->postJson(
            '/__tests/outgoing-obligation',
            $this->payload($coach)
        )->assertCreated()->json('id');

        return [$owner, $coach, $id];
    }

    private function paymentFixture(): array
    {
        [$owner, $coach, $id] = $this->createObligation();

        $owner->forceFill([
            'password' => Hash::make('OutgoingTestPassword123!'),
        ])->save();

        $bank = new ReceivingBankAccount;

        $bank->forceFill([
            'organization_id' => $this->academy->id,
            'recipient_user_id' => $coach->id,
            'bank_name' => 'Test Bank',
            'account_holder' => 'Test Coach',
            'account_number' => '123456789012',
            'account_last_four' => '9012',
            'created_by' => $coach->id,
            'is_active' => true,
            'is_default' => true,
        ])->save();

        Route::middleware(['web', 'auth'])
            ->post('/__tests/outgoing-submit', function (
                Request $request,
                AcademyOutgoingPaymentService $service
            ) {
                $id = $service->submit(
                    $request,
                    (int) $request->input('organization_id'),
                    (int) $request->input('obligation_id'),
                    (int) $request->input('bank_id'),
                    (int) $request->input('amount_minor'),
                    $request->input('transferred_on'),
                    $request->input('reference'),
                    $request->file('proof'),
                    $request->input('password'),
                    $request->filled('previous_submission_id')
                        ? (int) $request->input('previous_submission_id')
                        : null
                );

                return response()->json(['id' => $id], 201);
            });

        Route::middleware(['web', 'auth'])
            ->post('/__tests/outgoing-review', function (
                Request $request,
                AcademyOutgoingPaymentService $service
            ) {
                $id = $service->review(
                    $request,
                    (int) $request->input('organization_id'),
                    (int) $request->input('submission_id'),
                    $request->input('operation'),
                    $request->filled('actual_minor')
                        ? (int) $request->input('actual_minor')
                        : null,
                    $request->input('received_on'),
                    $request->input('bank_reference'),
                    $request->input('issue_code'),
                    $request->input('remarks'),
                    $request->boolean('receipt_verified'),
                    $request->boolean('final_settlement_verified')
                );

                return response()->json(['id' => $id]);
            });

        return [
            'owner' => $owner,
            'coach' => $coach,
            'obligation_id' => $id,
            'bank_id' => $bank->id,
            'today' => now($this->academy->timezone)
                ->format('Y-m-d'),
        ];
    }

    private function transfer(
        array $fixture,
        array $overrides = []
    ) {
        $this->loginAs($fixture['owner'], 'owner');

        $proof = UploadedFile::fake()->createWithContent(
            'receipt.png',
            base64_decode(
                'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aSioAAAAASUVORK5CYII='
            )
        );

        return $this->post(
            '/__tests/outgoing-submit',
            array_merge([
                'organization_id' => $this->academy->id,
                'obligation_id' => $fixture['obligation_id'],
                'bank_id' => $fixture['bank_id'],
                'amount_minor' => 10000,
                'transferred_on' => $fixture['today'],
                'reference' => 'TRANSFER-'.uniqid(),
                'proof' => $proof,
                'password' => 'OutgoingTestPassword123!',
            ], $overrides),
            ['Accept' => 'application/json']
        );
    }

    private function pending(array $fixture): int
    {
        return (int) $this->transfer($fixture)
            ->assertCreated()->json('id');
    }

    private function receipt(
        array $fixture,
        int $submissionId,
        array $overrides = []
    ): array {
        return array_merge([
            'organization_id' => $this->academy->id,
            'submission_id' => $submissionId,
            'operation' => 'confirm',
            'actual_minor' => 10000,
            'received_on' => $fixture['today'],
            'bank_reference' => 'RECEIPT-'.uniqid(),
            'receipt_verified' => true,
        ], $overrides);
    }

    private function review(
        array $fixture,
        int $submissionId,
        array $overrides = []
    ) {
        $this->loginAs($fixture['coach'], 'coach');

        return $this->postJson(
            '/__tests/outgoing-review',
            $this->receipt(
                $fixture,
                $submissionId,
                $overrides
            )
        );
    }

    public function test_outgoing_proof_is_private_and_pending(): void
    {
        $f = $this->paymentFixture();
        $id = $this->pending($f);

        $row = DB::table('academy_outgoing_submissions')
            ->find($id);

        $this->assertSame('pending', $row->status);

        Storage::disk('local')->assertExists($row->proof_path);

        $this->assertStringNotContainsString(
            '123456789012',
            $row->bank_account_snapshot
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        $this->assertDatabaseHas('academy_outgoing_obligations', [
            'id' => $f['obligation_id'],
            'status' => 'issued',
        ]);
    }

    public function test_outgoing_requires_correct_password(): void
    {
        $f = $this->paymentFixture();

        $this->transfer($f, [
            'password' => 'incorrect',
        ])->assertForbidden();

        $this->assertDatabaseCount(
            'academy_outgoing_submissions',
            0
        );
    }

    public function test_outgoing_rejects_disabled_bank(): void
    {
        $f = $this->paymentFixture();

        DB::table('receiving_bank_accounts')
            ->where('id', $f['bank_id'])
            ->update(['is_active' => false]);

        $this->transfer($f)->assertForbidden();
    }

    public function test_outgoing_rejects_wrong_recipient_bank(): void
    {
        $f = $this->paymentFixture();

        DB::table('receiving_bank_accounts')
            ->where('id', $f['bank_id'])
            ->update(['recipient_user_id' => $f['owner']->id]);

        $this->transfer($f)->assertForbidden();
    }

    public function test_outgoing_rejects_second_pending_proof(): void
    {
        $f = $this->paymentFixture();

        $this->pending($f);
        $this->transfer($f)->assertStatus(422);

        $this->assertDatabaseCount(
            'academy_outgoing_submissions',
            1
        );
    }

    public function test_outgoing_rejects_overpayment(): void
    {
        $f = $this->paymentFixture();

        $this->transfer($f, [
            'amount_minor' => 20001,
        ])->assertStatus(422);
    }

    public function test_outgoing_rejects_future_transfer(): void
    {
        $f = $this->paymentFixture();

        $this->transfer($f, [
            'transferred_on' => '2099-01-01',
        ])->assertStatus(422);
    }

    public function test_outgoing_recipient_confirms_partial_payment(): void
    {
        $f = $this->paymentFixture();
        $id = $this->pending($f);

        $this->review($f, $id)->assertOk();

        $this->assertDatabaseHas('academy_outgoing_payments', [
            'submission_id' => $id,
            'amount_minor' => 10000,
            'confirmed_by' => $f['coach']->id,
        ]);

        $this->assertDatabaseHas('academy_outgoing_obligations', [
            'id' => $f['obligation_id'],
            'status' => 'partial',
        ]);

        $this->getJson(
            "/__tests/outgoing-obligation/{$this->academy->id}/{$f['obligation_id']}"
        )->assertOk()
            ->assertJsonPath('confirmed_minor', 10000)
            ->assertJsonPath('outstanding_minor', 10000);
    }

    public function test_outgoing_full_payment_clears_obligation(): void
    {
        $f = $this->paymentFixture();

        $first = $this->pending($f);
        $this->review($f, $first)->assertOk();

        $second = $this->pending($f);
        $this->review($f, $second)->assertOk();

        $this->assertDatabaseHas('academy_outgoing_obligations', [
            'id' => $f['obligation_id'],
            'status' => 'paid',
        ]);

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            2
        );

        $this->transfer($f)->assertStatus(422);
    }

    public function test_outgoing_payer_cannot_confirm_receipt(): void
    {
        $f = $this->paymentFixture();
        $id = $this->pending($f);

        $this->loginAs($f['owner'], 'owner');

        $this->postJson(
            '/__tests/outgoing-review',
            $this->receipt($f, $id)
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }

    public function test_outgoing_other_coach_cannot_confirm(): void
    {
        $f = $this->paymentFixture();
        $id = $this->pending($f);

        $other = $this->staff('coach');

        $this->loginAs($other, 'coach');

        $this->postJson(
            '/__tests/outgoing-review',
            $this->receipt($f, $id)
        )->assertForbidden();
    }

    public function test_outgoing_requires_receipt_acknowledgement(): void
    {
        $f = $this->paymentFixture();
        $id = $this->pending($f);

        $this->review($f, $id, [
            'receipt_verified' => false,
        ])->assertStatus(422);
    }

    public function test_outgoing_amount_mismatch_requires_issue(): void
    {
        $f = $this->paymentFixture();
        $id = $this->pending($f);

        $this->review($f, $id, [
            'actual_minor' => 9999,
        ])->assertStatus(422);
    }

    public function test_outgoing_duplicate_confirmation_is_rejected(): void
    {
        $f = $this->paymentFixture();
        $id = $this->pending($f);

        $this->review($f, $id)->assertOk();
        $this->review($f, $id)->assertStatus(422);

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            1
        );
    }

    public function test_outgoing_dispute_does_not_reduce_balance(): void
    {
        $f = $this->paymentFixture();
        $id = $this->pending($f);

        $this->review($f, $id, [
            'operation' => 'issue',
            'actual_minor' => 0,
            'issue_code' => 'not_received',
            'remarks' => 'No transfer received.',
        ])->assertOk();

        $this->assertDatabaseHas('academy_outgoing_submissions', [
            'id' => $id,
            'status' => 'disputed',
        ]);

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        $this->assertDatabaseHas('academy_outgoing_obligations', [
            'id' => $f['obligation_id'],
            'status' => 'issued',
        ]);
    }

    public function test_outgoing_resubmission_preserves_history(): void
    {
        $f = $this->paymentFixture();
        $first = $this->pending($f);

        $this->review($f, $first, [
            'operation' => 'issue',
            'actual_minor' => 0,
            'issue_code' => 'not_received',
            'remarks' => 'Previous transfer was not received.',
        ])->assertOk();

        $this->transfer($f)->assertStatus(422);

        $f['retry_submission_id'] = $first;

        $this->loginAs($f['coach'], 'coach');

        $this->postJson(
            route('academy.payments.retry.change'),
            $this->outgoingRetryAuthorizationPayload($f)
        )->assertOk();

        $second = (int) $this->transfer($f, [
            'previous_submission_id' => $first,
        ])->assertCreated()->json('id');

        $this->review($f, $second)->assertOk();

        $this->assertDatabaseHas('academy_outgoing_submissions', [
            'id' => $first,
            'status' => 'disputed',
        ]);

        $this->assertDatabaseHas('academy_outgoing_submissions', [
            'id' => $second,
            'previous_submission_id' => $first,
            'status' => 'confirmed',
        ]);

        $this->assertDatabaseCount(
            'academy_outgoing_receipt_events',
            4
        );
    }

    public function test_outgoing_tampered_proof_blocks_confirmation(): void
    {
        $f = $this->paymentFixture();
        $id = $this->pending($f);

        $path = DB::table('academy_outgoing_submissions')
            ->where('id', $id)
            ->value('proof_path');

        Storage::disk('local')->put($path, 'tampered');

        $this->review($f, $id)->assertStatus(422);

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }

    public function test_outgoing_confirmation_audit_failure_rolls_back(): void
    {
        $f = $this->paymentFixture();
        $id = $this->pending($f);

        config(['audit.modules.outgoing_payments.actions' => []]);

        $this->review($f, $id)->assertStatus(500);

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        $this->assertDatabaseHas('academy_outgoing_submissions', [
            'id' => $id,
            'status' => 'pending',
        ]);
    }

    public function test_outgoing_submission_audit_failure_cleans_proof(): void
    {
        $f = $this->paymentFixture();

        config(['audit.modules.outgoing_payments.actions' => []]);

        $this->transfer($f)->assertStatus(500);

        $this->assertDatabaseCount(
            'academy_outgoing_submissions',
            0
        );

        $this->assertSame(
            [],
            Storage::disk('local')->allFiles('payment-proofs')
        );
    }

    public function test_outgoing_duplicate_reference_is_rejected(): void
    {
        $f = $this->paymentFixture();

        $id = (int) $this->transfer($f, [
            'reference' => 'BANK-REFERENCE-001',
        ])->assertCreated()->json('id');

        $this->review($f, $id)->assertOk();

        $this->transfer($f, [
            'reference' => 'bank-reference-001',
        ])->assertStatus(422);
    }

    public function test_outgoing_partial_dispute_blocks_resubmission(): void
    {
        $f = $this->paymentFixture();
        $id = $this->pending($f);

        $this->review($f, $id, [
            'operation' => 'issue',
            'actual_minor' => 5000,
            'issue_code' => 'wrong_amount',
            'remarks' => 'Only part of the transfer was received.',
        ])->assertOk();

        $this->transfer($f, [
            'previous_submission_id' => $id,
        ])->assertStatus(409);

        $this->assertDatabaseCount(
            'academy_outgoing_submissions',
            1
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }

    public function test_outgoing_unknown_receipt_blocks_resubmission(): void
    {
        $f = $this->paymentFixture();
        $id = $this->pending($f);

        $this->review($f, $id, [
            'operation' => 'issue',
            'actual_minor' => null,
            'issue_code' => 'other',
            'remarks' => 'Bank receipt remains uncertain.',
        ])->assertOk();

        $this->transfer($f, [
            'previous_submission_id' => $id,
        ])->assertStatus(409);

        $this->assertDatabaseCount(
            'academy_outgoing_submissions',
            1
        );
    }

    public function test_outgoing_wrong_proof_can_be_corrected(): void
    {
        $f = $this->paymentFixture();
        $id = $this->pending($f);

        $original = AcademyOutgoingSubmission::findOrFail($id);

        $this->review($f, $id, [
            'operation' => 'issue',
            'actual_minor' => 0,
            'issue_code' => 'wrong_proof',
            'remarks' => 'Please upload the correct transfer proof.',
        ])->assertOk();

        $details = [
            'previous_submission_id' => $id,
            'reference' => $original->transfer_reference,
        ];

        $this->transfer($f, array_merge($details, [
            'reference' => 'DIFFERENT-TRANSFER-REFERENCE',
        ]))->assertStatus(422);

        $this->transfer($f, array_merge($details, [
            'amount_minor' => 9000,
        ]))->assertStatus(422);

        $this->assertDatabaseCount(
            'academy_outgoing_submissions',
            1
        );

        $replacementId = (int) $this->transfer(
            $f,
            $details
        )->assertCreated()->json('id');

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $replacementId,
                'previous_submission_id' => $id,
                'status' => 'pending',
                'transfer_reference' => $original->transfer_reference,
                'amount_minor' => $original->amount_minor,
            ]
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'status' => 'disputed',
                'issue_code' => 'wrong_proof',
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_retry_authorizations',
            0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        // A second correction must also preserve the same transfer.
        $this->review($f, $replacementId, [
            'operation' => 'issue',
            'actual_minor' => 0,
            'issue_code' => 'wrong_proof',
            'remarks' => 'Please provide a clearer proof.',
        ])->assertOk();

        $finalId = (int) $this->transfer($f, [
            'previous_submission_id' => $replacementId,
            'reference' => $original->transfer_reference,
        ])->assertCreated()->json('id');

        $this->assertDatabaseCount(
            'academy_outgoing_submissions',
            3
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        $this->review($f, $finalId)->assertOk();

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            1
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $finalId,
                'status' => 'confirmed',
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_retry_authorizations',
            0
        );

        $this->assertSame(
            0,
            DB::transactionLevel()
        );
    }

    public function test_outgoing_production_proof_download_payer(): void
    {
        $fixture = $this->paymentFixture();
        $id = $this->pending($fixture);

        $this->loginAs($fixture['owner'], 'owner');

        $response = $this->get(route(
            'academy.operations.outgoing.proof.download',
            [
                'organizationId' => $this->academy->id,
                'submissionId' => $id,
            ]
        ));

        $response->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Type', 'application/octet-stream');

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );

        $submission = AcademyOutgoingSubmission::findOrFail($id);

        $this->assertSame(
            $submission->proof_sha256,
            hash('sha256', $response->getContent())
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );
    }

    public function test_outgoing_production_proof_download_recipient(): void
    {
        $fixture = $this->paymentFixture();
        $id = $this->pending($fixture);

        $this->loginAs($fixture['coach'], 'coach');

        $this->get(route(
            'academy.operations.outgoing.proof.download',
            [
                'organizationId' => $this->academy->id,
                'submissionId' => $id,
            ]
        ))->assertOk();

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );
    }

    public function test_outgoing_production_proof_download_other_coach_denied(): void
    {
        $fixture = $this->paymentFixture();
        $id = $this->pending($fixture);

        $other = $this->staff('coach');

        $this->loginAs($other, 'coach');

        $this->get(route(
            'academy.operations.outgoing.proof.download',
            [
                'organizationId' => $this->academy->id,
                'submissionId' => $id,
            ]
        ))->assertNotFound();
    }

    public function test_outgoing_production_proof_download_other_owner_denied(): void
    {
        $fixture = $this->paymentFixture();
        $id = $this->pending($fixture);

        $other = $this->staff('owner');

        $this->loginAs($other, 'owner');

        $this->get(route(
            'academy.operations.outgoing.proof.download',
            [
                'organizationId' => $this->academy->id,
                'submissionId' => $id,
            ]
        ))->assertNotFound();
    }

    public function test_outgoing_production_proof_download_wrong_organization(): void
    {
        $fixture = $this->paymentFixture();
        $id = $this->pending($fixture);

        $this->loginAs($fixture['owner'], 'owner');

        $this->get(route(
            'academy.operations.outgoing.proof.download',
            [
                'organizationId' => $this->academy->id + 99999,
                'submissionId' => $id,
            ]
        ))->assertNotFound();
    }

    public function test_outgoing_production_proof_download_tampered_file(): void
    {
        $fixture = $this->paymentFixture();
        $id = $this->pending($fixture);

        $submission = AcademyOutgoingSubmission::findOrFail($id);

        Storage::disk('local')->put(
            $submission->proof_path,
            'modified payment proof'
        );

        $this->loginAs($fixture['coach'], 'coach');

        $this->get(route(
            'academy.operations.outgoing.proof.download',
            [
                'organizationId' => $this->academy->id,
                'submissionId' => $id,
            ]
        ))->assertNotFound();
    }

    public function test_outgoing_production_proof_download_missing_file(): void
    {
        $fixture = $this->paymentFixture();
        $id = $this->pending($fixture);

        $submission = AcademyOutgoingSubmission::findOrFail($id);

        Storage::disk('local')->delete(
            $submission->proof_path
        );

        $this->loginAs($fixture['coach'], 'coach');

        $this->get(route(
            'academy.operations.outgoing.proof.download',
            [
                'organizationId' => $this->academy->id,
                'submissionId' => $id,
            ]
        ))->assertNotFound();
    }

    public function test_outgoing_production_proof_download_feature_locked(): void
    {
        $fixture = $this->paymentFixture();
        $id = $this->pending($fixture);

        $this->loginAs($fixture['owner'], 'owner');

        config([
            'organization.authorization_enabled' => false,
        ]);

        $this->get(route(
            'academy.operations.outgoing.proof.download',
            [
                'organizationId' => $this->academy->id,
                'submissionId' => $id,
            ]
        ))->assertNotFound();
    }

    private function productionBankPayload(
        array $fixture,
        array $overrides = []
    ): array {
        return array_replace([
            'organization_id' => $this->academy->id,
            'obligation_id' => $fixture['obligation_id'],
            'bank_id' => $fixture['bank_id'],
            'password' => 'OutgoingTestPassword123!',
        ], $overrides);
    }

    public function test_outgoing_production_bank_reveal_authorized_owner(): void
    {
        $f = $this->paymentFixture();

        $this->loginAs($f['owner'], 'owner');

        $response = $this->post(
            route('academy.operations.outgoing.bank.reveal'),
            $this->productionBankPayload($f)
        );

        $response->assertOk()
            ->assertSee('Test Bank')
            ->assertSee('Test Coach')
            ->assertSee('123456789012');

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_submissions', 0
        );
    }

    public function test_outgoing_production_bank_reveal_wrong_password(): void
    {
        $f = $this->paymentFixture();

        $this->loginAs($f['owner'], 'owner');

        $this->post(
            route('academy.operations.outgoing.bank.reveal'),
            $this->productionBankPayload($f, [
                'password' => 'incorrect-password',
            ])
        )->assertForbidden()
            ->assertDontSee('123456789012');
    }

    public function test_outgoing_production_bank_reveal_coach_denied(): void
    {
        $f = $this->paymentFixture();

        $this->loginAs($f['coach'], 'coach');

        $this->post(
            route('academy.operations.outgoing.bank.reveal'),
            $this->productionBankPayload($f)
        )->assertForbidden()
            ->assertDontSee('123456789012');
    }

    public function test_outgoing_production_bank_reveal_admin_denied(): void
    {
        $f = $this->paymentFixture();

        $admin = $this->staff('admin');

        $this->loginAs($admin, 'admin');

        $this->post(
            route('academy.operations.outgoing.bank.reveal'),
            $this->productionBankPayload($f)
        )->assertForbidden()
            ->assertDontSee('123456789012');
    }

    public function test_outgoing_production_bank_reveal_external_context(): void
    {
        $f = $this->paymentFixture();

        $this->loginAs($f['owner'], 'owner');

        $this->post(
            route('academy.operations.outgoing.bank.reveal'),
            $this->productionBankPayload($f, [
                'organization_id' => $this->academy->id + 99999,
            ])
        )->assertForbidden()
            ->assertDontSee('123456789012');
    }

    public function test_outgoing_production_bank_reveal_disabled_bank(): void
    {
        $f = $this->paymentFixture();

        ReceivingBankAccount::findOrFail(
            $f['bank_id']
        )->forceFill([
            'is_active' => false,
        ])->save();

        $this->loginAs($f['owner'], 'owner');

        $this->post(
            route('academy.operations.outgoing.bank.reveal'),
            $this->productionBankPayload($f)
        )->assertForbidden()
            ->assertDontSee('123456789012');
    }

    public function test_outgoing_production_bank_reveal_wrong_recipient_bank(): void
    {
        $f = $this->paymentFixture();

        $other = $this->staff('coach');

        $bank = ReceivingBankAccount::findOrFail(
            $f['bank_id']
        );

        $bank->forceFill([
            'recipient_user_id' => $other->id,
        ])->save();

        $this->loginAs($f['owner'], 'owner');

        $this->post(
            route('academy.operations.outgoing.bank.reveal'),
            $this->productionBankPayload($f)
        )->assertForbidden()
            ->assertDontSee('123456789012');
    }

    public function test_outgoing_production_bank_reveal_pending_blocks_transfer(): void
    {
        $f = $this->paymentFixture();

        $this->pending($f);

        $this->loginAs($f['owner'], 'owner');

        $this->post(
            route('academy.operations.outgoing.bank.reveal'),
            $this->productionBankPayload($f)
        )->assertConflict()
            ->assertHeader(
                'Content-Type',
                'text/plain; charset=UTF-8'
            )
            ->assertSee('This payment is not currently eligible for another transfer.')
            ->assertDontSee('Stack trace')
            ->assertDontSee('AcademyOutgoingBankAccessService.php')
            ->assertDontSee('123456789012');
    }

    public function test_outgoing_production_bank_reveal_paid_obligation_denied(): void
    {
        $f = $this->paymentFixture();

        AcademyOutgoingObligation::findOrFail(
            $f['obligation_id']
        )->forceFill([
            'status' => 'paid',
        ])->save();

        $this->loginAs($f['owner'], 'owner');

        $this->post(
            route('academy.operations.outgoing.bank.reveal'),
            $this->productionBankPayload($f)
        )->assertConflict()
            ->assertHeader(
                'Content-Type',
                'text/plain; charset=UTF-8'
            )
            ->assertSee('This payment is not currently eligible for another transfer.')
            ->assertDontSee('Stack trace')
            ->assertDontSee('AcademyOutgoingBankAccessService.php')
            ->assertDontSee('123456789012');
    }

    public function test_outgoing_production_bank_reveal_feature_locked(): void
    {
        $f = $this->paymentFixture();

        $this->loginAs($f['owner'], 'owner');

        config([
            'organization.authorization_enabled' => false,
        ]);

        $this->post(
            route('academy.operations.outgoing.bank.reveal'),
            $this->productionBankPayload($f)
        )->assertNotFound();
    }

    public function test_outgoing_production_bank_reveal_audit_failure_blocks_response(): void
    {
        $f = $this->paymentFixture();

        $this->loginAs($f['owner'], 'owner');

        $actions = config('audit.modules.outgoing_payments.actions');

        config([
            'audit.modules.outgoing_payments.actions' => array_values(array_diff(
                $actions,
                ['bank_details_viewed']
            )),
            'app.debug' => false,
        ]);

        $this->post(
            route('academy.operations.outgoing.bank.reveal'),
            $this->productionBankPayload($f)
        )->assertStatus(500)
            ->assertDontSee('123456789012');

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );
    }

    public function test_outgoing_production_proof_download_audit_failure_blocks_response(): void
    {
        $f = $this->paymentFixture();

        $id = $this->pending($f);

        $this->loginAs($f['coach'], 'coach');

        $actions = config('audit.modules.outgoing_payments.actions');

        config([
            'audit.modules.outgoing_payments.actions' => array_values(array_diff(
                $actions,
                ['proof_downloaded']
            )),
            'app.debug' => false,
        ]);

        $response = $this->get(route(
            'academy.operations.outgoing.proof.download',
            [
                'organizationId' => $this->academy->id,
                'submissionId' => $id,
            ]
        ));

        $response->assertStatus(500);

        $this->assertNotSame(
            'application/octet-stream',
            $response->headers->get('Content-Type')
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );
    }

    public function test_outgoing_production_access_panel_owner(): void
    {
        $f = $this->paymentFixture();

        $this->loginAs($f['owner'], 'owner');

        $this->get(route('academy.operations.outgoing.index'))
            ->assertOk()
            ->assertSee('View Receiving Bank Details')
            ->assertSee('Private Payment Proof History')
            ->assertSee('9012')
            ->assertDontSee('123456789012');
    }

    public function test_outgoing_production_access_panel_pending(): void
    {
        $f = $this->paymentFixture();
        $id = $this->pending($f);

        $this->loginAs($f['owner'], 'owner');

        $this->get(route('academy.operations.outgoing.index'))
            ->assertOk()
            ->assertDontSee('View Receiving Bank Details')
            ->assertSee('Download Payment Proof')
            ->assertSee(route(
                'academy.operations.outgoing.proof.download',
                [
                    'organizationId' => $this->academy->id,
                    'submissionId' => $id,
                ]
            ))
            ->assertDontSee('123456789012');
    }

    public function test_outgoing_production_access_panel_recipient(): void
    {
        $f = $this->paymentFixture();
        $id = $this->pending($f);

        $this->loginAs($f['coach'], 'coach');

        $this->get(route('academy.operations.outgoing.index'))
            ->assertOk()
            ->assertSee('Private Payment Proof History')
            ->assertSee(route(
                'academy.operations.outgoing.proof.download',
                [
                    'organizationId' => $this->academy->id,
                    'submissionId' => $id,
                ]
            ))
            ->assertDontSee('View Receiving Bank Details')
            ->assertDontSee('123456789012');
    }

    public function test_outgoing_production_access_panel_other_coach(): void
    {
        $f = $this->paymentFixture();
        $id = $this->pending($f);

        $other = $this->staff('coach');

        $this->loginAs($other, 'coach');

        $this->get(route('academy.operations.outgoing.index'))
            ->assertOk()
            ->assertSee('No private payment proofs available.')
            ->assertDontSee(route(
                'academy.operations.outgoing.proof.download',
                [
                    'organizationId' => $this->academy->id,
                    'submissionId' => $id,
                ]
            ))
            ->assertDontSee('123456789012');
    }

    public function test_outgoing_production_access_panel_other_owner(): void
    {
        $f = $this->paymentFixture();
        $id = $this->pending($f);

        $other = $this->staff('owner');

        $this->loginAs($other, 'owner');

        $this->get(route('academy.operations.outgoing.index'))
            ->assertOk()
            ->assertSee('No private payment proofs available.')
            ->assertDontSee(route(
                'academy.operations.outgoing.proof.download',
                [
                    'organizationId' => $this->academy->id,
                    'submissionId' => $id,
                ]
            ))
            ->assertDontSee('123456789012');
    }

    private function productionTransferPayload(
        array $fixture,
        array $overrides = []
    ): array {
        return array_replace([
            'organization_id' => $this->academy->id,
            'obligation_id' => $fixture['obligation_id'],
            'bank_id' => $fixture['bank_id'],
            'amount' => '100.00',
            'transferred_on' => $fixture['today'],
            'transfer_reference' => 'PRODUCTION-'.uniqid(),
            'proof' => UploadedFile::fake()
                ->createWithContent(
                    'receipt.png',
                    base64_decode(
                        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aSioAAAAASUVORK5CYII='
                    )
                ),
            'password' => 'OutgoingTestPassword123!',
            'transfer_completed' => '1',
        ], $overrides);
    }

    private function productionTransfer(
        array $fixture,
        array $overrides = []
    ) {
        $this->loginAs($fixture['owner'], 'owner');

        return $this->post(
            route('academy.operations.outgoing.submit'),
            $this->productionTransferPayload(
                $fixture,
                $overrides
            )
        );
    }

    private function productionPending(
        array $fixture,
        array $overrides = []
    ): int {
        $this->productionTransfer(
            $fixture,
            $overrides
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $submission = AcademyOutgoingSubmission::query()
            ->where('organization_id', $this->academy->id)
            ->where('obligation_id', $fixture['obligation_id'])
            ->where('status', 'pending')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame(
            (int) $fixture['owner']->id,
            (int) $submission->payer_user_id
        );

        $this->assertSame(
            (int) $fixture['coach']->id,
            (int) $submission->recipient_user_id
        );

        Storage::disk('local')
            ->assertExists($submission->proof_path);

        return (int) $submission->id;
    }

    private function productionReviewPayload(
        array $fixture,
        int $submissionId,
        array $overrides = []
    ): array {
        return array_replace([
            'organization_id' => $this->academy->id,
            'submission_id' => $submissionId,
            'operation' => 'confirm',
            'actual_amount' => '100.00',
            'received_on' => $fixture['today'],
            'bank_reference' => 'RECEIVED-'.uniqid(),
            'receipt_verified' => '1',
        ], $overrides);
    }

    private function productionReview(
        array $fixture,
        int $submissionId,
        array $overrides = []
    ) {
        $this->loginAs($fixture['coach'], 'coach');

        return $this->post(
            route('academy.operations.outgoing.review'),
            $this->productionReviewPayload(
                $fixture,
                $submissionId,
                $overrides
            )
        );
    }

    public function test_outgoing_production_lifecycle_full_payment(): void
    {
        $f = $this->paymentFixture();

        $this->loginAs($f['owner'], 'owner');

        $this->get(
            route('academy.operations.outgoing.index')
        )->assertOk()
            ->assertSee('View Receiving Bank Details');

        $this->post(
            route('academy.operations.outgoing.bank.reveal'),
            $this->productionBankPayload($f)
        )->assertOk()
            ->assertSee('123456789012');

        $first = $this->productionPending($f);

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $f['obligation_id'],
                'status' => 'issued',
            ]
        );

        $this->loginAs($f['coach'], 'coach');

        $this->get(
            route('academy.operations.outgoing.index')
        )->assertOk()
            ->assertSee('Download Payment Proof');

        $this->get(route(
            'academy.operations.outgoing.proof.download',
            [
                'organizationId' => $this->academy->id,
                'submissionId' => $first,
            ]
        ))->assertOk();

        $this->productionReview(
            $f,
            $first
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas(
            'academy_outgoing_payments',
            [
                'submission_id' => $first,
                'amount_minor' => 10000,
                'confirmed_by' => $f['coach']->id,
            ]
        );

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $f['obligation_id'],
                'status' => 'partial',
            ]
        );

        $second = $this->productionPending($f);

        $this->assertNotSame($first, $second);

        $this->productionReview(
            $f,
            $second
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $f['obligation_id'],
                'status' => 'paid',
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 2
        );

        $this->assertSame(
            20000,
            (int) DB::table(
                'academy_outgoing_payments'
            )->where(
                'obligation_id',
                $f['obligation_id']
            )->sum('amount_minor')
        );

        $this->loginAs($f['owner'], 'owner');

        $this->get(
            route('academy.operations.outgoing.index')
        )->assertOk()
            ->assertDontSee('View Receiving Bank Details')
            ->assertSee('Download Payment Proof');

        foreach ([$first, $second] as $id) {
            $this->get(route(
                'academy.operations.outgoing.proof.download',
                [
                    'organizationId' => $this->academy->id,
                    'submissionId' => $id,
                ]
            ))->assertOk();
        }
    }

    public function test_outgoing_production_lifecycle_requires_transfer_acknowledgement(): void
    {
        $f = $this->paymentFixture();

        $this->loginAs($f['owner'], 'owner');

        $data = $this->productionTransferPayload($f);

        unset($data['transfer_completed']);

        $this->post(
            route('academy.operations.outgoing.submit'),
            $data,
            ['Accept' => 'application/json']
        )->assertUnprocessable()
            ->assertJsonValidationErrors('transfer_completed');

        $this->assertDatabaseCount(
            'academy_outgoing_submissions', 0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );
    }

    public function test_outgoing_production_lifecycle_requires_receipt_acknowledgement(): void
    {
        $f = $this->paymentFixture();

        $id = $this->productionPending($f);

        $this->loginAs($f['coach'], 'coach');

        $data = $this->productionReviewPayload($f, $id);

        unset($data['receipt_verified']);

        $this->postJson(
            route('academy.operations.outgoing.review'),
            $data
        )->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'status' => 'pending',
            ]
        );
    }

    public function test_outgoing_production_lifecycle_payer_cannot_confirm(): void
    {
        $f = $this->paymentFixture();

        $id = $this->productionPending($f);

        $this->loginAs($f['owner'], 'owner');

        $this->postJson(
            route('academy.operations.outgoing.review'),
            $this->productionReviewPayload($f, $id)
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );
    }

    public function test_outgoing_production_lifecycle_other_coach_cannot_confirm(): void
    {
        $f = $this->paymentFixture();

        $id = $this->productionPending($f);

        $other = $this->staff('coach');

        $this->loginAs($other, 'coach');

        $this->postJson(
            route('academy.operations.outgoing.review'),
            $this->productionReviewPayload($f, $id)
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );
    }

    public function test_outgoing_production_lifecycle_duplicate_confirmation(): void
    {
        $f = $this->paymentFixture();

        $id = $this->productionPending($f);

        $this->productionReview(
            $f,
            $id
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->loginAs($f['coach'], 'coach');

        $response = $this->postJson(
            route('academy.operations.outgoing.review'),
            $this->productionReviewPayload($f, $id)
        );

        $this->assertContains(
            $response->getStatusCode(),
            [409, 422]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 1
        );
    }

    public function test_outgoing_production_lifecycle_dispute_and_resubmit(): void
    {
        $f = $this->paymentFixture();

        $first = $this->productionPending($f);

        $this->productionReview(
            $f,
            $first,
            [
                'operation' => 'issue',
                'actual_amount' => '0.00',
                'issue_code' => 'not_received',
                'remarks' => 'Checked bank account; transfer not received.',
                'receipt_verified' => null,
                'received_on' => null,
                'bank_reference' => null,
            ]
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $first,
                'status' => 'disputed',
                'actual_received_minor' => 0,
                'issue_code' => 'not_received',
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );

        $f['retry_submission_id'] = $first;

        $this->loginAs($f['coach'], 'coach');

        $this->postJson(
            route('academy.payments.retry.change'),
            $this->outgoingRetryAuthorizationPayload($f)
        )->assertOk();

        $second = $this->productionPending(
            $f,
            [
                'previous_submission_id' => $first,
            ]
        );

        $this->assertNotSame($first, $second);

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $second,
                'previous_submission_id' => $first,
                'status' => 'pending',
            ]
        );

        $this->productionReview(
            $f,
            $second
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 1
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $first,
                'status' => 'disputed',
            ]
        );

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $f['obligation_id'],
                'status' => 'partial',
            ]
        );

        $this->get(
            route('academy.operations.outgoing.index')
        )->assertOk()
            ->assertSee('Resubmission of #'.$first)
            ->assertSee('Submission #'.$first)
            ->assertSee('Submission #'.$second);

        foreach ([$first, $second] as $id) {
            $this->get(route(
                'academy.operations.outgoing.proof.download',
                [
                    'organizationId' => $this->academy->id,
                    'submissionId' => $id,
                ]
            ))->assertOk();
        }
    }

    public function test_outgoing_production_lifecycle_rejects_invalid_amount(): void
    {
        $f = $this->paymentFixture();

        $this->loginAs($f['owner'], 'owner');

        $this->post(
            route('academy.operations.outgoing.submit'),
            $this->productionTransferPayload(
                $f,
                ['amount' => '100.001']
            ),
            ['Accept' => 'application/json']
        )->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $this->assertDatabaseCount(
            'academy_outgoing_submissions', 0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );
    }

    public function test_outgoing_production_lifecycle_external_organization_denied(): void
    {
        $f = $this->paymentFixture();

        $this->loginAs($f['owner'], 'owner');

        $this->post(
            route('academy.operations.outgoing.submit'),
            $this->productionTransferPayload(
                $f,
                [
                    'organization_id' => $this->academy->id + 99999,
                ]
            ),
            ['Accept' => 'application/json']
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_outgoing_submissions', 0
        );
    }

    public function test_outgoing_production_lifecycle_tampered_proof_denied(): void
    {
        $f = $this->paymentFixture();

        $id = $this->productionPending($f);

        $submission = AcademyOutgoingSubmission::findOrFail(
            $id
        );

        Storage::disk('local')->put(
            $submission->proof_path,
            'modified proof'
        );

        $this->loginAs($f['coach'], 'coach');

        $response = $this->postJson(
            route('academy.operations.outgoing.review'),
            $this->productionReviewPayload($f, $id)
        );

        $this->assertContains(
            $response->getStatusCode(),
            [404, 409, 422]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'status' => 'pending',
            ]
        );
    }

    private function reconciliationIssue(
        array $fixture,
        int $id,
        ?string $actual,
        string $code = 'wrong_amount'
    ) {
        return $this->productionReview(
            $fixture,
            $id,
            [
                'operation' => 'issue',
                'actual_amount' => $actual,
                'issue_code' => $code,
                'remarks' => 'Recipient manually checked the bank transaction.',
                'receipt_verified' => null,
                'received_on' => null,
                'bank_reference' => null,
            ]
        );
    }

    public function test_outgoing_reconciliation_partial_receipt_remains_uncredited(): void
    {
        $f = $this->paymentFixture();
        $id = $this->productionPending($f);

        $this->reconciliationIssue($f, $id, '40.00')
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->reconciliationIssue($f, $id, '60.00')
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'status' => 'disputed',
                'actual_received_minor' => 6000,
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );

        $this->assertDatabaseHas(
            'academy_outgoing_receipt_events',
            [
                'submission_id' => $id,
                'previous_status' => 'pending',
                'new_status' => 'disputed',
                'actual_received_minor' => 4000,
            ]
        );

        $this->assertDatabaseHas(
            'academy_outgoing_receipt_events',
            [
                'submission_id' => $id,
                'previous_status' => 'disputed',
                'new_status' => 'disputed',
                'actual_received_minor' => 6000,
            ]
        );
    }

    public function test_outgoing_reconciliation_unknown_to_verified_zero(): void
    {
        $f = $this->paymentFixture();
        $id = $this->productionPending($f);

        $this->reconciliationIssue(
            $f, $id, null, 'other'
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->reconciliationIssue(
            $f, $id, '0.00', 'not_received'
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'status' => 'disputed',
                'actual_received_minor' => 0,
                'issue_code' => 'not_received',
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );

        $f['retry_submission_id'] = $id;

        $this->loginAs($f['coach'], 'coach');

        $this->postJson(
            route('academy.payments.retry.change'),
            $this->outgoingRetryAuthorizationPayload($f)
        )->assertOk();

        $replacement = $this->productionPending(
            $f,
            ['previous_submission_id' => $id]
        );

        $this->assertNotSame($id, $replacement);

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $replacement,
                'previous_submission_id' => $id,
                'status' => 'pending',
            ]
        );
    }

    public function test_outgoing_reconciliation_replaced_submission_cannot_change(): void
    {
        $f = $this->paymentFixture();
        $id = $this->productionPending($f);

        $this->reconciliationIssue(
            $f, $id, '0.00', 'not_received'
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $f['retry_submission_id'] = $id;

        $this->loginAs($f['coach'], 'coach');

        $authorization = $this->postJson(
            route('academy.payments.retry.change'),
            $this->outgoingRetryAuthorizationPayload($f)
        )->assertOk();

        $this->assertNotNull(
            $authorization->json('authorization_id')
        );

        $this->productionPending(
            $f,
            ['previous_submission_id' => $id]
        );

        $this->reconciliationIssue(
            $f, $id, '50.00'
        )->assertConflict();

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'actual_received_minor' => 0,
                'issue_code' => 'not_received',
            ]
        );
    }

    public function test_outgoing_reconciliation_payer_cannot_reassess(): void
    {
        $f = $this->paymentFixture();
        $id = $this->productionPending($f);

        $this->reconciliationIssue($f, $id, '40.00')
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->loginAs($f['owner'], 'owner');

        $this->postJson(
            route('academy.operations.outgoing.review'),
            $this->productionReviewPayload(
                $f,
                $id,
                [
                    'operation' => 'issue',
                    'actual_amount' => '0.00',
                    'issue_code' => 'not_received',
                    'remarks' => 'Unauthorized reassessment.',
                ]
            )
        )->assertForbidden();

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'actual_received_minor' => 4000,
            ]
        );
    }

    public function test_outgoing_reconciliation_confirmed_payment_cannot_change(): void
    {
        $f = $this->paymentFixture();
        $id = $this->productionPending($f);

        $this->productionReview($f, $id)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->reconciliationIssue(
            $f, $id, '0.00', 'not_received'
        )->assertUnprocessable();

        $this->assertDatabaseHas(
            'academy_outgoing_payments',
            [
                'submission_id' => $id,
                'amount_minor' => 10000,
            ]
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'status' => 'confirmed',
            ]
        );
    }

    public function test_outgoing_reconciliation_positive_receipt_cannot_reset_to_zero(): void
    {
        $f = $this->paymentFixture();
        $id = $this->productionPending($f);

        $this->reconciliationIssue($f, $id, '40.00')
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->reconciliationIssue(
            $f, $id, '0.00', 'not_received'
        )->assertUnprocessable();

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'status' => 'disputed',
                'actual_received_minor' => 4000,
                'issue_code' => 'wrong_amount',
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );
    }

    public function test_outgoing_reconciliation_positive_receipt_cannot_reset_to_unknown(): void
    {
        $f = $this->paymentFixture();
        $id = $this->productionPending($f);

        $this->reconciliationIssue($f, $id, '40.00')
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->reconciliationIssue(
            $f, $id, null, 'other'
        )->assertUnprocessable();

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'status' => 'disputed',
                'actual_received_minor' => 4000,
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );
    }

    private function formalReconciliation(
        array $fixture,
        int $id,
        array $overrides = []
    ) {
        return $this->productionReview(
            $fixture,
            $id,
            array_replace([
                'operation' => 'reconcile',
                'actual_amount' => '60.00',
                'receipt_verified' => '1',
                'final_settlement_verified' => '1',
                'remarks' => 'Bank confirmed final settled amount.',
            ], $overrides)
        );
    }

    public function test_outgoing_formal_reconciliation_credits_actual_receipt(): void
    {
        $f = $this->paymentFixture();
        $id = $this->productionPending($f);

        $this->reconciliationIssue($f, $id, '60.00')
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->formalReconciliation($f, $id)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas(
            'academy_outgoing_payments',
            [
                'submission_id' => $id,
                'amount_minor' => 6000,
                'confirmed_by' => $f['coach']->id,
            ]
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'amount_minor' => 10000,
                'actual_received_minor' => 6000,
                'status' => 'confirmed',
            ]
        );

        $this->assertDatabaseHas(
            'academy_outgoing_receipt_events',
            [
                'submission_id' => $id,
                'previous_status' => 'disputed',
                'new_status' => 'confirmed',
                'actual_received_minor' => 6000,
            ]
        );

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $f['obligation_id'],
                'status' => 'partial',
            ]
        );

        $second = $this->productionPending(
            $f,
            ['amount' => '140.00']
        );

        $this->productionReview(
            $f,
            $second,
            ['actual_amount' => '140.00']
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $f['obligation_id'],
                'status' => 'paid',
            ]
        );

        $this->assertSame(
            20000,
            (int) DB::table(
                'academy_outgoing_payments'
            )->where(
                'obligation_id',
                $f['obligation_id']
            )->sum('amount_minor')
        );
    }

    public function test_outgoing_formal_reconciliation_requires_final_acknowledgement(): void
    {
        $f = $this->paymentFixture();
        $id = $this->productionPending($f);

        $this->reconciliationIssue($f, $id, '60.00')
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->loginAs($f['coach'], 'coach');

        $this->postJson(
            route('academy.operations.outgoing.review'),
            $this->productionReviewPayload(
                $f,
                $id,
                [
                    'operation' => 'reconcile',
                    'actual_amount' => '60.00',
                    'remarks' => 'Checked receipt.',
                ]
            )
        )->assertUnprocessable()
            ->assertJsonValidationErrors(
                'final_settlement_verified'
            );

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );
    }

    public function test_outgoing_formal_reconciliation_cannot_inflate_receipt(): void
    {
        $f = $this->paymentFixture();
        $id = $this->productionPending($f);

        $this->reconciliationIssue($f, $id, '60.00')
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->formalReconciliation(
            $f,
            $id,
            ['actual_amount' => '80.00']
        )->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );
    }

    public function test_outgoing_formal_reconciliation_cannot_reduce_receipt(): void
    {
        $f = $this->paymentFixture();
        $id = $this->productionPending($f);

        $this->reconciliationIssue($f, $id, '60.00')
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->formalReconciliation(
            $f,
            $id,
            ['actual_amount' => '40.00']
        )->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );
    }

    public function test_outgoing_formal_reconciliation_requires_dispute(): void
    {
        $f = $this->paymentFixture();
        $id = $this->productionPending($f);

        $this->formalReconciliation(
            $f,
            $id,
            ['actual_amount' => '100.00']
        )->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );
    }

    public function test_outgoing_formal_reconciliation_cannot_confirm_unknown_amount(): void
    {
        $f = $this->paymentFixture();
        $id = $this->productionPending($f);

        $this->reconciliationIssue(
            $f, $id, null, 'other'
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->formalReconciliation(
            $f, $id
        )->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );
    }

    public function test_outgoing_formal_reconciliation_payer_denied(): void
    {
        $f = $this->paymentFixture();
        $id = $this->productionPending($f);

        $this->reconciliationIssue($f, $id, '60.00')
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->loginAs($f['owner'], 'owner');

        $this->postJson(
            route('academy.operations.outgoing.review'),
            $this->productionReviewPayload(
                $f,
                $id,
                [
                    'operation' => 'reconcile',
                    'actual_amount' => '60.00',
                    'final_settlement_verified' => '1',
                    'remarks' => 'Unauthorized reconciliation.',
                ]
            )
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );
    }

    public function test_outgoing_formal_reconciliation_duplicate_denied(): void
    {
        $f = $this->paymentFixture();
        $id = $this->productionPending($f);

        $this->reconciliationIssue($f, $id, '60.00')
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->formalReconciliation($f, $id)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->formalReconciliation($f, $id)
            ->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 1
        );
    }

    public function test_outgoing_formal_reconciliation_tampered_proof_denied(): void
    {
        $f = $this->paymentFixture();
        $id = $this->productionPending($f);

        $this->reconciliationIssue($f, $id, '60.00')
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $submission = AcademyOutgoingSubmission::findOrFail(
            $id
        );

        Storage::disk('local')->put(
            $submission->proof_path,
            'modified proof'
        );

        $this->formalReconciliation($f, $id)
            ->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'status' => 'disputed',
            ]
        );
    }

    public function test_outgoing_reconciliation_workspace_recipient_can_settle(): void
    {
        $f = $this->paymentFixture();
        $id = $this->productionPending($f);

        $this->reconciliationIssue($f, $id, '60.00')
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->get(
            route('academy.operations.outgoing.index')
        )->assertOk()
            ->assertSee('Receipt Reconciliation')
            ->assertSee('Reassess Payment Issue')
            ->assertSee('Confirm Final Reconciliation')
            ->assertSee('Confirm Reconciled Receipt')
            ->assertSee('final_settlement_verified')
            ->assertSee('60.00');

        $this->formalReconciliation($f, $id)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->get(
            route('academy.operations.outgoing.index')
        )->assertOk()
            ->assertDontSee('Confirm Reconciled Receipt');
    }

    public function test_outgoing_reconciliation_workspace_owner_cannot_settle(): void
    {
        $f = $this->paymentFixture();
        $id = $this->productionPending($f);

        $this->reconciliationIssue($f, $id, '60.00')
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->loginAs($f['owner'], 'owner');

        $this->get(
            route('academy.operations.outgoing.index')
        )->assertOk()
            ->assertDontSee('Confirm Reconciled Receipt')
            ->assertDontSee('Reassess Payment Issue');
    }

    public function test_outgoing_reconciliation_workspace_other_coach_is_denied(): void
    {
        $f = $this->paymentFixture();
        $id = $this->productionPending($f);

        $this->reconciliationIssue($f, $id, '60.00')
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->loginAs(
            $this->staff('coach'),
            'coach'
        );

        $this->get(
            route('academy.operations.outgoing.index')
        )->assertOk()
            ->assertDontSee('Receipt Reconciliation')
            ->assertDontSee('Confirm Reconciled Receipt')
            ->assertDontSee('Reassess Payment Issue');
    }

    public function test_outgoing_reconciliation_workspace_unknown_cannot_settle(): void
    {
        $f = $this->paymentFixture();
        $id = $this->productionPending($f);

        $this->reconciliationIssue(
            $f, $id, null, 'other'
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->get(
            route('academy.operations.outgoing.index')
        )->assertOk()
            ->assertSee('Receipt Reconciliation')
            ->assertSee('Reassess Payment Issue')
            ->assertDontSee('Confirm Reconciled Receipt');
    }

    public function test_outgoing_reconciliation_workspace_replaced_is_hidden(): void
    {
        $f = $this->paymentFixture();
        $id = $this->productionPending($f);

        $this->reconciliationIssue(
            $f, $id, '0.00', 'not_received'
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $f['retry_submission_id'] = $id;

        $this->loginAs($f['coach'], 'coach');

        $authorization = $this->postJson(
            route('academy.payments.retry.change'),
            $this->outgoingRetryAuthorizationPayload($f)
        )->assertOk();

        $this->assertNotNull(
            $authorization->json('authorization_id')
        );

        $this->productionPending(
            $f,
            ['previous_submission_id' => $id]
        );

        $this->loginAs($f['coach'], 'coach');

        $this->get(
            route('academy.operations.outgoing.index')
        )->assertOk()
            ->assertDontSee('Reassess Payment Issue');
    }

    public function test_outgoing_reconciliation_service_requires_final_acknowledgement(): void
    {
        $f = $this->paymentFixture();
        $id = $this->productionPending($f);

        $this->reconciliationIssue($f, $id, '60.00')
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        Route::middleware(
            ['web', 'auth']
        )->post(
            '/__tests/outgoing-reconcile-service',
            function (Request $request) use ($f, $id) {
                return app(
                    AcademyOutgoingPaymentService::class
                )->review(
                    $request,
                    (int) $this->academy->id,
                    $id,
                    'reconcile',
                    6000,
                    $f['today'],
                    'SERVICE-RECONCILIATION-TEST',
                    null,
                    'Checked final receipt.',
                    true
                );
            }
        );

        $this->loginAs($f['coach'], 'coach');

        $this->postJson(
            '/__tests/outgoing-reconcile-service'
        )->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'status' => 'disputed',
                'actual_received_minor' => 6000,
            ]
        );
    }

    public function test_outgoing_reconciliation_workspace_final_acknowledgement_cannot_be_false(): void
    {
        $f = $this->paymentFixture();
        $id = $this->productionPending($f);

        $this->reconciliationIssue($f, $id, '60.00')
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->formalReconciliation(
            $f,
            $id,
            ['final_settlement_verified' => '0']
        )->assertRedirect()
            ->assertSessionHasErrors(
                'final_settlement_verified'
            );

        $this->assertDatabaseCount(
            'academy_outgoing_payments', 0
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'status' => 'disputed',
                'actual_received_minor' => 6000,
            ]
        );
    }

    public function test_outgoing_bank_dispute_safety_positive_receipt(): void
    {
        $f = $this->paymentFixture();

        $this->pending($f);

        $this->loginAs($f['owner'], 'owner');

        $disputedSubmission = DB::table(
            'academy_outgoing_submissions'
        )->where(
            'organization_id',
            $this->academy->id
        )->where(
            'status',
            'pending'
        )->sole();

        $this->assertSame(
            1,
            DB::table('academy_outgoing_submissions')
                ->where('organization_id', $this->academy->id)
                ->where('id', $disputedSubmission->id)
                ->update([
                    'status' => 'disputed',
                    'actual_received_minor' => 4000,
                    'issue_code' => 'wrong_amount',
                    'review_reason' => 'Unresolved outgoing transfer.',
                ])
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $disputedSubmission->id,
                'status' => 'disputed',
                'actual_received_minor' => 4000,
            ]
        );

        $this->post(
            route('academy.operations.outgoing.bank.reveal'),
            $this->productionBankPayload($f)
        )->assertConflict()
            ->assertHeader(
                'Content-Type',
                'text/plain; charset=UTF-8'
            )
            ->assertSee('This payment is not currently eligible for another transfer.')
            ->assertDontSee('Stack trace')
            ->assertDontSee('AcademyOutgoingBankAccessService.php')
            ->assertDontSee('123456789012');
    }

    public function test_outgoing_bank_dispute_safety_unknown_receipt(): void
    {
        $f = $this->paymentFixture();

        $this->pending($f);

        $this->loginAs($f['owner'], 'owner');

        $disputedSubmission = DB::table(
            'academy_outgoing_submissions'
        )->where(
            'organization_id',
            $this->academy->id
        )->where(
            'status',
            'pending'
        )->sole();

        $this->assertSame(
            1,
            DB::table('academy_outgoing_submissions')
                ->where('organization_id', $this->academy->id)
                ->where('id', $disputedSubmission->id)
                ->update([
                    'status' => 'disputed',
                    'actual_received_minor' => null,
                    'issue_code' => 'not_received',
                    'review_reason' => 'Unresolved outgoing transfer.',
                ])
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $disputedSubmission->id,
                'status' => 'disputed',
                'actual_received_minor' => null,
            ]
        );

        $this->post(
            route('academy.operations.outgoing.bank.reveal'),
            $this->productionBankPayload($f)
        )->assertConflict()
            ->assertHeader(
                'Content-Type',
                'text/plain; charset=UTF-8'
            )
            ->assertSee('This payment is not currently eligible for another transfer.')
            ->assertDontSee('Stack trace')
            ->assertDontSee('AcademyOutgoingBankAccessService.php')
            ->assertDontSee('123456789012');
    }

    public function test_outgoing_bank_dispute_safety_zero_receipt(): void
    {
        $f = $this->paymentFixture();

        $this->pending($f);

        $this->loginAs($f['owner'], 'owner');

        $disputedSubmission = DB::table(
            'academy_outgoing_submissions'
        )->where(
            'organization_id',
            $this->academy->id
        )->where(
            'status',
            'pending'
        )->sole();

        $this->assertSame(
            1,
            DB::table('academy_outgoing_submissions')
                ->where('organization_id', $this->academy->id)
                ->where('id', $disputedSubmission->id)
                ->update([
                    'status' => 'disputed',
                    'actual_received_minor' => 0,
                    'issue_code' => 'not_received',
                    'review_reason' => 'Unresolved outgoing transfer.',
                ])
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $disputedSubmission->id,
                'status' => 'disputed',
                'actual_received_minor' => 0,
            ]
        );

        $this->post(
            route('academy.operations.outgoing.bank.reveal'),
            $this->productionBankPayload($f)
        )->assertConflict()
            ->assertHeader(
                'Content-Type',
                'text/plain; charset=UTF-8'
            )
            ->assertSee('This payment is not currently eligible for another transfer.')
            ->assertDontSee('Stack trace')
            ->assertDontSee('AcademyOutgoingBankAccessService.php')
            ->assertDontSee('123456789012');
    }

    public function test_outgoing_reconciliation_audit_integrity_rollback(): void
    {
        $f = $this->paymentFixture();
        $id = $this->productionPending($f);

        $this->reconciliationIssue($f, $id, '60.00')
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $before = DB::table('academy_outgoing_submissions')
            ->where('organization_id', $this->academy->id)
            ->where('id', $id)
            ->sole();

        $obligation = DB::table('academy_outgoing_obligations')
            ->where('organization_id', $this->academy->id)
            ->where('id', $before->obligation_id)
            ->sole();

        $eventCount = DB::table(
            'academy_outgoing_receipt_events'
        )->count();

        $auditCount = AuditLog::query()->count();

        $auditAttempted = false;

        AuditLog::creating(
            function () use (&$auditAttempted): never {
                $auditAttempted = true;

                throw new \DomainException(
                    'Simulated outgoing reconciliation audit failure.'
                );
            }
        );

        $response = $this->formalReconciliation(
            $f,
            $id
        );

        $this->assertContains(
            $response->getStatusCode(),
            [422, 500]
        );

        $this->assertTrue(
            $auditAttempted,
            'Reconciliation must reach the audit write.'
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'organization_id' => $this->academy->id,
                'status' => 'disputed',
                'actual_received_minor' => $before->actual_received_minor,
                'review_reason' => $before->review_reason,
            ]
        );

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $obligation->id,
                'organization_id' => $this->academy->id,
                'status' => $obligation->status,
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_receipt_events',
            $eventCount
        );

        $this->assertSame(
            $auditCount,
            AuditLog::query()->count()
        );

        Storage::disk('local')->assertExists(
            $before->proof_path
        );
    }

    private function outgoingRetryAuthorizationFixture(): array
    {
        $f = $this->paymentFixture();

        $id = $this->productionPending($f);

        $this->productionReview($f, $id, [
            'operation' => 'issue',
            'actual_amount' => '0.00',
            'issue_code' => 'not_received',
            'remarks' => 'Original transfer has not arrived.',
        ])->assertRedirect();

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'status' => 'disputed',
                'actual_received_minor' => 0,
                'issue_code' => 'not_received',
            ]
        );

        $f['retry_submission_id'] = $id;

        return $f;
    }

    private function outgoingRetryAuthorizationPayload(
        array $f,
        array $overrides = []
    ): array {
        return array_replace([
            'direction' => 'outgoing',
            'organization_id' => $this->academy->id,
            'submission_id' => $f['retry_submission_id'],
            'operation' => 'issue',
            'resolution' => 'transfer_failed',
            'reason' => 'Original transfer verified as failed.',
            'maximum_amount' => '100.00',
            'final_transfer_verified' => true,
        ], $overrides);
    }

    public function test_outgoing_retry_authorization_recipient_can_issue(): void
    {
        $f = $this->outgoingRetryAuthorizationFixture();

        $this->loginAs($f['coach'], 'coach');

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $this->outgoingRetryAuthorizationPayload($f)
        )->assertOk();

        $grant = AcademyOutgoingRetryAuthorization::findOrFail(
            $response->json('authorization_id')
        );

        $this->assertSame(10000, $grant->maximum_minor);

        $this->assertSame(
            (int) $f['coach']->id,
            (int) $grant->authorized_by
        );

        $this->assertNull($grant->consumed_at_utc);

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }

    public function test_outgoing_retry_authorization_payer_denied(): void
    {
        $f = $this->outgoingRetryAuthorizationFixture();

        $this->loginAs($f['owner'], 'owner');

        $this->postJson(
            route('academy.payments.retry.change'),
            $this->outgoingRetryAuthorizationPayload($f)
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_outgoing_retry_authorizations',
            0
        );
    }

    public function test_outgoing_retry_authorization_other_coach_denied(): void
    {
        $f = $this->outgoingRetryAuthorizationFixture();

        $this->loginAs($this->staff('coach'), 'coach');

        $this->postJson(
            route('academy.payments.retry.change'),
            $this->outgoingRetryAuthorizationPayload($f)
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_outgoing_retry_authorizations',
            0
        );
    }

    public function test_outgoing_retry_authorization_recipient_can_revoke(): void
    {
        $f = $this->outgoingRetryAuthorizationFixture();

        $this->loginAs($f['coach'], 'coach');

        $payload = $this->outgoingRetryAuthorizationPayload($f);

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $payload
        )->assertOk();

        $id = $response->json('authorization_id');

        $this->postJson(
            route('academy.payments.retry.change'),
            array_replace($payload, [
                'operation' => 'revoke',
                'authorization_id' => $id,
            ])
        )->assertOk();

        $this->assertNotNull(
            AcademyOutgoingRetryAuthorization::findOrFail(
                $id
            )->revoked_at_utc
        );
    }

    public function test_outgoing_rejected_payment_can_resubmit_without_retry_authorization(): void
    {
        $f = $this->outgoingRetryAuthorizationFixture();

        $this->transfer($f, [
            'previous_submission_id' => $f['retry_submission_id'],
        ])->assertStatus(201);

        $this->assertDatabaseCount('academy_outgoing_submissions', 2);
        $this->assertDatabaseCount('academy_outgoing_payments', 0);

        $source = DB::table(
            'academy_outgoing_submissions'
        )->where(
            'id',
            $f['retry_submission_id']
        )->sole();

        $replacement = DB::table(
            'academy_outgoing_submissions'
        )->where(
            'organization_id',
            $source->organization_id
        )->where(
            'previous_submission_id',
            $source->id
        )->sole();

        $this->assertSame('disputed', $source->status);
        $this->assertSame('pending', $replacement->status);

        $this->assertSame(
            (int) $source->payer_user_id,
            (int) $replacement->payer_user_id
        );

        $this->assertSame(
            (int) $source->recipient_user_id,
            (int) $replacement->recipient_user_id
        );

        $this->assertSame(
            (int) $source->obligation_id,
            (int) $replacement->obligation_id
        );

        $this->assertDatabaseCount(
            'academy_outgoing_retry_authorizations',
            0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_retry_reservations',
            0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        $this->assertSame(
            0,
            DB::transactionLevel()
        );

    }

    public function test_outgoing_atomic_retry_consumes_authorization(): void
    {
        $f = $this->outgoingRetryAuthorizationFixture();

        $this->loginAs($f['coach'], 'coach');

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $this->outgoingRetryAuthorizationPayload($f)
        )->assertOk();

        $grant = AcademyOutgoingRetryAuthorization::findOrFail(
            $response->json('authorization_id')
        );

        $replacement = $this->productionPending($f, [
            'previous_submission_id' => $f['retry_submission_id'],
        ]);

        $grant->refresh();

        $this->assertNotNull($grant->consumed_at_utc);
        $this->assertSame(
            $replacement,
            (int) $grant->replacement_submission_id
        );

        $this->assertDatabaseHas('academy_outgoing_submissions', [
            'id' => $replacement,
            'previous_submission_id' => $f['retry_submission_id'],
            'status' => 'pending',
        ]);

        $this->transfer($f, [
            'previous_submission_id' => $f['retry_submission_id'],
        ])->assertUnprocessable();

        $this->assertDatabaseCount('academy_outgoing_submissions', 2);
        $this->assertDatabaseCount('academy_outgoing_payments', 0);
    }

    public function test_outgoing_atomic_retry_rejects_excess_amount(): void
    {
        $f = $this->outgoingRetryAuthorizationFixture();

        $this->loginAs($f['coach'], 'coach');

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $this->outgoingRetryAuthorizationPayload($f, [
                'maximum_amount' => '50.00',
            ])
        )->assertOk();

        $this->transfer($f, [
            'previous_submission_id' => $f['retry_submission_id'],
        ])->assertUnprocessable();

        $grant = AcademyOutgoingRetryAuthorization::findOrFail(
            $response->json('authorization_id')
        );

        $this->assertNull($grant->consumed_at_utc);
        $this->assertDatabaseCount('academy_outgoing_submissions', 1);
    }

    public function test_outgoing_atomic_retry_rejects_revoked_authorization(): void
    {
        $f = $this->outgoingRetryAuthorizationFixture();

        $this->loginAs($f['coach'], 'coach');

        $payload = $this->outgoingRetryAuthorizationPayload($f);

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $payload
        )->assertOk();

        $id = $response->json('authorization_id');

        $this->postJson(
            route('academy.payments.retry.change'),
            array_replace($payload, [
                'operation' => 'revoke',
                'authorization_id' => $id,
            ])
        )->assertOk();

        $this->transfer($f, [
            'previous_submission_id' => $f['retry_submission_id'],
        ])->assertUnprocessable();

        $this->assertNull(
            AcademyOutgoingRetryAuthorization::findOrFail($id)
                ->consumed_at_utc
        );

        $this->assertDatabaseCount('academy_outgoing_submissions', 1);
    }

    public function test_outgoing_atomic_retry_consumption_failure_rolls_back(): void
    {
        $injected = false;
        $snapshot = null;

        AcademyOutgoingRetryAuthorization::updating(
            function ($authorization) use (
                &$injected,
                &$snapshot
            ): never {
                $this->assertTrue(
                    $authorization->isDirty('consumed_at_utc')
                );

                $this->assertNotNull(
                    $authorization->replacement_submission_id
                );

                $original = DB::table(
                    'academy_outgoing_submissions'
                )->where(
                    'organization_id',
                    $authorization->organization_id
                )->where(
                    'id',
                    $authorization->submission_id
                )->first();

                $this->assertNotNull($original);
                $this->assertSame('disputed', $original->status);

                $replacement = DB::table(
                    'academy_outgoing_submissions'
                )->where(
                    'organization_id',
                    $authorization->organization_id
                )->where(
                    'id',
                    $authorization->replacement_submission_id
                )->first();

                $this->assertNotNull($replacement);
                $this->assertNotSame(
                    $original->proof_path,
                    $replacement->proof_path
                );

                Storage::disk('local')
                    ->assertExists($replacement->proof_path);

                $snapshot = [
                    'replacement_proof_path' => $replacement->proof_path,
                    'authorization_id' => $authorization->id,
                    'organization_id' => $authorization->organization_id,
                    'original_id' => $original->id,
                    'replacement_id' => $authorization->replacement_submission_id,
                    'proof_path' => $original->proof_path,
                    'proof_hash' => hash(
                        'sha256',
                        Storage::disk('local')
                            ->get($original->proof_path)
                    ),
                ];

                $injected = true;

                throw new \DomainException(
                    'Simulated atomic retry consumption failure.'
                );
            }
        );

        $this->withoutExceptionHandling();

        $failure = null;

        try {
            $this->test_outgoing_atomic_retry_consumes_authorization();
        } catch (\Throwable $exception) {
            $failure = $exception;
        }

        $this->assertTrue(
            $injected,
            'The retry consumption failure was not reached.'
        );

        $this->assertNotNull($failure);
        $this->assertNotNull($snapshot);

        $grant = AcademyOutgoingRetryAuthorization::findOrFail(
            $snapshot['authorization_id']
        );

        $this->assertNull($grant->consumed_at_utc);
        $this->assertNull($grant->replacement_submission_id);
        $this->assertNull($grant->revoked_at_utc);

        $this->assertDatabaseMissing('academy_outgoing_submissions', [
            'id' => $snapshot['replacement_id'],
            'organization_id' => $snapshot['organization_id'],
        ]);

        $this->assertDatabaseHas('academy_outgoing_submissions', [
            'id' => $snapshot['original_id'],
            'organization_id' => $snapshot['organization_id'],
            'status' => 'disputed',
            'actual_received_minor' => 0,
            'issue_code' => 'not_received',
        ]);

        $this->assertDatabaseMissing('academy_outgoing_receipt_events', [
            'submission_id' => $snapshot['replacement_id'],
            'organization_id' => $snapshot['organization_id'],
        ]);

        $this->assertDatabaseCount('academy_outgoing_payments', 0);

        $disk = Storage::disk('local');

        $disk->assertExists($snapshot['proof_path']);

        $disk->assertMissing(
            $snapshot['replacement_proof_path']
        );

        $this->assertSame(
            [$snapshot['proof_path']],
            array_values(
                $disk->allFiles(
                    'payment-proofs/'.$snapshot['organization_id']
                )
            )
        );

        $this->assertSame(
            $snapshot['proof_hash'],
            hash('sha256', $disk->get($snapshot['proof_path']))
        );

        $this->assertSame(
            0,
            DB::transactionLevel()
        );

        $this->assertSame(
            1,
            DB::table('academy_outgoing_submissions')
                ->where(
                    'organization_id',
                    $snapshot['organization_id']
                )->count()
        );
    }

    public function test_outgoing_retry_workspace_hides_legacy_controls(): void
    {
        $f = $this->outgoingRetryAuthorizationFixture();

        $this->loginAs($f['coach'], 'coach');

        $this->get(route('academy.operations.outgoing.index'))
            ->assertOk()
            ->assertDontSee('Authorize payment retry')
            ->assertDontSee('final_transfer_verified', false);

        $this->postJson(
            route('academy.payments.retry.change'),
            $this->outgoingRetryAuthorizationPayload($f)
        )->assertOk();

        $this->get(route('academy.operations.outgoing.index'))
            ->assertOk()
            ->assertDontSee('Revoke retry authorization')
            ->assertDontSee('Original transfer verified as failed.')
            ->assertDontSee('Authorize payment retry');

        $this->assertDatabaseCount('academy_outgoing_payments', 0);

        $this->assertDatabaseCount(
            'academy_outgoing_retry_authorizations',
            1
        );

        $this->assertDatabaseHas(
            'academy_outgoing_retry_authorizations',
            [
                'resolution' => 'transfer_failed',
                'consumed_at_utc' => null,
                'revoked_at_utc' => null,
                'replacement_submission_id' => null,
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_retry_reservations',
            0
        );

        $this->assertSame(
            0,
            DB::transactionLevel()
        );

    }

    public function test_outgoing_retry_workspace_payer_cannot_authorize(): void
    {
        $f = $this->outgoingRetryAuthorizationFixture();

        $this->loginAs($f['owner'], 'owner');

        $this->get(route('academy.operations.outgoing.index'))
            ->assertOk()
            ->assertDontSee('Authorize payment retry')
            ->assertDontSee('Revoke retry authorization');

        $this->assertDatabaseCount(
            'academy_outgoing_retry_authorizations',
            0
        );
    }

    public function test_outgoing_retry_workspace_other_coach_cannot_authorize(): void
    {
        $f = $this->outgoingRetryAuthorizationFixture();

        $other = $this->staff('coach');

        $this->loginAs($other, 'coach');

        $this->get(route('academy.operations.outgoing.index'))
            ->assertOk()
            ->assertDontSee('Authorize payment retry')
            ->assertDontSee('Revoke retry authorization');
    }

    public function test_outgoing_atomic_retry_rejects_expired_authorization(): void
    {
        $f = $this->outgoingRetryAuthorizationFixture();

        $this->loginAs($f['coach'], 'coach');

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $this->outgoingRetryAuthorizationPayload($f, [
                'valid_hours' => 1,
            ])
        )->assertOk();

        $grant = AcademyOutgoingRetryAuthorization::findOrFail(
            $response->json('authorization_id')
        );

        $this->assertNull($grant->consumed_at_utc);

        $this->travel(2)->hours();

        try {
            $this->transfer($f, [
                'previous_submission_id' => $f['retry_submission_id'],
            ])->assertUnprocessable();

            $grant->refresh();

            $this->assertNull($grant->consumed_at_utc);
            $this->assertNull($grant->replacement_submission_id);
            $this->assertNull($grant->revoked_at_utc);

            $this->assertDatabaseCount('academy_outgoing_submissions', 1);
            $this->assertDatabaseCount('academy_outgoing_payments', 0);

            $this->assertDatabaseHas('academy_outgoing_submissions', [
                'id' => $f['retry_submission_id'],
                'status' => 'disputed',
                'actual_received_minor' => 0,
                'issue_code' => 'not_received',
            ]);
        } finally {
            $this->travelBack();
        }
    }

    public function test_outgoing_atomic_retry_renewal_after_expiration(): void
    {
        $f = $this->outgoingRetryAuthorizationFixture();

        $this->loginAs($f['coach'], 'coach');

        $first = $this->postJson(
            route('academy.payments.retry.change'),
            $this->outgoingRetryAuthorizationPayload($f, [
                'valid_hours' => 1,
            ])
        )->assertOk();

        $old = AcademyOutgoingRetryAuthorization::findOrFail(
            $first->json('authorization_id')
        );

        $this->travel(2)->hours();

        try {
            $this->loginAs($f['coach'], 'coach');

            $second = $this->postJson(
                route('academy.payments.retry.change'),
                $this->outgoingRetryAuthorizationPayload($f, [
                    'valid_hours' => 24,
                ])
            )->assertOk();

            $new = AcademyOutgoingRetryAuthorization::findOrFail(
                $second->json('authorization_id')
            );

            $this->assertNotSame($old->id, $new->id);

            $this->assertNull($old->fresh()->consumed_at_utc);
            $this->assertNull($new->consumed_at_utc);

            $this->productionPending($f, [
                'previous_submission_id' => $f['retry_submission_id'],
            ]);

            $old->refresh();
            $new->refresh();

            $this->assertNull($old->consumed_at_utc);
            $this->assertNull($old->replacement_submission_id);

            $this->assertNotNull($new->consumed_at_utc);
            $this->assertNotNull(
                $new->replacement_submission_id
            );

            $this->assertDatabaseHas('academy_outgoing_submissions', [
                'id' => $new->replacement_submission_id,
                'previous_submission_id' => $f['retry_submission_id'],
                'status' => 'pending',
            ]);

            $this->assertDatabaseCount('academy_outgoing_submissions', 2);
            $this->assertDatabaseCount('academy_outgoing_payments', 0);
        } finally {
            $this->travelBack();
        }
    }

    public function test_outgoing_reservation_lifecycle_real_transaction(): void
    {
        $f = $this->outgoingRetryAuthorizationFixture();
        $this->loginAs($f['coach'], 'coach');

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $this->outgoingRetryAuthorizationPayload($f)
        )->assertOk();

        $authorizationId = (int) $response->json('authorization_id');

        $authorization = DB::table(
            'academy_outgoing_retry_authorizations'
        )->where('id', $authorizationId)->first();

        $this->assertNotNull($authorization);

        $organizationId = (int) $authorization->organization_id;
        $submissionId = (int) $authorization->submission_id;
        $payerId = (int) $authorization->payer_user_id;
        $recipientId = (int) $authorization->recipient_user_id;
        $amount = (int) $authorization->maximum_minor;

        $bankId = (int) DB::table(
            'receiving_bank_accounts'
        )->where('organization_id', $organizationId)
            ->where('recipient_user_id', $recipientId)
            ->where('is_active', true)
            ->value('id');

        $this->assertGreaterThan(0, $bankId);

        $service = app(
            AcademyRetryTransferReservationLifecycle::class
        );

        $reserve = fn () => DB::transaction(
            fn () => $service->reserveLocked(
                'outgoing',
                $organizationId,
                $submissionId,
                $payerId,
                $recipientId,
                $bankId,
                $authorization->currency,
                $amount,
                $amount
            )
        );

        $reservation = $reserve();

        // Reserved proof acceptance.
        $proofReservation = $reservation->fresh();

        $proofLifecycle = app(
            AcademyRetryTransferReservationLifecycle::class
        );

        $proofGrantQuery = DB::table(
            'academy_outgoing_retry_authorizations'
        )->where(
            'organization_id',
            $proofReservation->organization_id
        )->where(
            'id',
            $proofReservation->authorization_id
        );

        $proofGrant = (clone $proofGrantQuery)->sole();

        $proofArguments = [
            'outgoing',
            (int) $proofReservation->organization_id,
            (int) $proofReservation->id,
            (int) $proofGrant->submission_id,
            (int) $proofReservation->payer_user_id,
            (int) $proofReservation->recipient_user_id,
            (int) $proofReservation->receiving_bank_account_id,
            $proofReservation->currency,
            (int) $proofReservation->amount_minor,
        ];

        $validateReservedProof = function (
            array $arguments
        ) use ($proofLifecycle): array {
            return DB::transaction(
                fn () => $proofLifecycle
                    ->requireReservedProofLocked(...$arguments)
            );
        };

        $proofResult = $validateReservedProof($proofArguments);

        $this->assertSame(
            (int) $proofReservation->id,
            (int) $proofResult[0]->id
        );

        $this->assertSame(
            (int) $proofGrant->id,
            (int) $proofResult[1]->id
        );

        $expectedSnapshot = json_decode(
            Crypt::decryptString(
                $proofReservation->bank_snapshot
            ),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $this->assertSame(
            $expectedSnapshot,
            $proofResult[2]
        );

        $this->assertArrayNotHasKey(
            'bank_snapshot',
            $proofReservation->toArray()
        );

        foreach ([
            [1, $proofArguments[1] + 999999],
            [2, $proofArguments[2] + 999999],
            [3, $proofArguments[3] + 999999],
            [4, $proofArguments[5]],
            [5, $proofArguments[4]],
            [6, $proofArguments[6] + 999999],
            [7, 'ZZZ'],
            [8, $proofArguments[8] + 1],
            [8, $proofArguments[8] - 1],
        ] as [$position, $invalidValue]) {
            $invalidArguments = $proofArguments;
            $invalidArguments[$position] = $invalidValue;

            try {
                $validateReservedProof($invalidArguments);

                $this->fail(
                    'Invalid reserved proof was accepted: '.$position
                );
            } catch (\DomainException $exception) {
                $this->assertNotEmpty(
                    $exception->getMessage()
                );
            }

            $this->assertSame(
                0,
                DB::transactionLevel()
            );
        }

        // An expired authorization must not lose evidence
        // of a transfer which has already been reserved.
        $this->travel(73)->hours();

        try {
            $lateProofResult = $validateReservedProof(
                $proofArguments
            );

            $this->assertTrue(
                $lateProofResult[1]->expires_at_utc
                    ->isPast()
            );

            $this->assertSame(
                $expectedSnapshot,
                $lateProofResult[2]
            );

            $this->assertSame(
                'reserved',
                $lateProofResult[0]->status
            );
        } finally {
            $this->travelBack();
        }

        // Validate historical evidence without depending on
        // the bank account's current enabled state.
        $proofBankQuery = DB::table(
            'receiving_bank_accounts'
        )->where(
            'organization_id',
            $proofReservation->organization_id
        )->where(
            'id',
            $proofReservation->receiving_bank_account_id
        );

        $originalBank = (clone $proofBankQuery)->sole();

        try {
            (clone $proofBankQuery)->update([
                'is_active' => false,
                'bank_name' => Crypt::encryptString(
                    'Updated Test Bank'
                ),
            ]);

            $historicalProofResult = $validateReservedProof(
                $proofArguments
            );

            $this->assertSame(
                $expectedSnapshot,
                $historicalProofResult[2]
            );
        } finally {
            (clone $proofBankQuery)->update([
                'is_active' => $originalBank->is_active,
                'bank_name' => $originalBank->bank_name,
            ]);
        }

        // Validation must never consume an authorization.
        $this->assertEquals(
            $proofGrant,
            (clone $proofGrantQuery)->sole()
        );

        $this->assertSame(
            'reserved',
            $proofReservation->fresh()->status
        );

        $this->assertSame(
            $proofReservation->bank_snapshot,
            $proofReservation->fresh()->bank_snapshot
        );

        $this->assertSame(
            0,
            DB::transactionLevel()
        );

        // Occupied reservation HTTP acceptance.
        $httpGrant = DB::table(
            'academy_outgoing_retry_authorizations'
        )
            ->where('organization_id', $organizationId)
            ->where('id', $reservation->authorization_id)
            ->sole();

        $httpSourceId = (int) $httpGrant->submission_id;

        $httpQuery = DB::table(
            'academy_outgoing_submissions'
        )
            ->where('organization_id', $organizationId)
            ->where('id', $httpSourceId);

        $httpBefore = (clone $httpQuery)->sole();

        $this->loginAs($f['coach'], 'coach');

        $this->postJson(
            route('academy.operations.outgoing.review'),
            [
                'organization_id' => $organizationId,
                'submission_id' => $httpSourceId,
                'operation' => 'issue',
                'issue_code' => 'wrong_amount',
                'actual_amount' => '10.00',
                'remarks' => 'Recipient checked the bank receipt.',
            ]
        )->assertStatus(409)
            ->assertSee(
                'An existing transfer reservation must be resolved before this operation.'
            );

        $this->assertEquals(
            $httpBefore,
            (clone $httpQuery)->sole()
        );

        $this->assertDatabaseMissing(
            'academy_outgoing_payments',
            [
                'organization_id' => $organizationId,
                'submission_id' => $httpSourceId,
            ]
        );

        $this->assertSame(
            'reserved',
            $reservation->fresh()->status
        );

        $this->assertDatabaseHas(
            'academy_outgoing_retry_authorizations',
            [
                'id' => $httpGrant->id,
                'organization_id' => $organizationId,
                'revoked_at_utc' => null,
                'consumed_at_utc' => null,
                'replacement_submission_id' => null,
            ]
        );

        $this->assertSame(
            0,
            DB::transactionLevel()
        );

        // Reservation protection acceptance.
        $protectedGrant = DB::table(
            'academy_outgoing_retry_authorizations'
        )
            ->where('organization_id', $organizationId)
            ->where('id', $reservation->authorization_id)
            ->first();

        $this->assertNotNull($protectedGrant);

        $protectedSourceId = (int) $protectedGrant->submission_id;

        $protectedSource = DB::table(
            'academy_outgoing_submissions'
        )
            ->where('organization_id', $organizationId)
            ->where('id', $protectedSourceId)
            ->first();

        $this->assertNotNull($protectedSource);
        $this->assertSame('disputed', $protectedSource->status);

        $reservationGuard = app(
            AcademyRetryReservationGuard::class
        );

        try {
            DB::transaction(
                function () use (
                    $reservationGuard,
                    $organizationId,
                    $protectedSourceId
                ) {
                    $reservationGuard->assertNoUnresolvedLocked(
                        'outgoing',
                        $organizationId,
                        $protectedSourceId
                    );
                }
            );

            $this->fail(
                'An unresolved reservation did not block ordinary processing.'
            );
        } catch (\DomainException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }

        // A reserved transfer cannot be bypassed by issuing
        // another retry authorization.
        try {
            DB::transaction(
                function () use (
                    $organizationId,
                    $protectedSourceId,
                    $protectedGrant
                ) {
                    app(
                        AcademyPaymentRetryLifecycle::class
                    )->issueLocked(
                        'outgoing',
                        $organizationId,
                        $protectedSourceId,
                        (int) $protectedGrant->recipient_user_id,
                        'transfer_failed',
                        'Attempted duplicate retry.',
                        true,
                        (int) $protectedGrant->maximum_minor,
                        (int) $protectedGrant->maximum_minor,
                        24
                    );
                }
            );

            $this->fail(
                'A second authorization was issued while reserved.'
            );
        } catch (\DomainException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }

        // Ordinary revocation must not silently release a reservation.
        try {
            DB::transaction(
                function () use (
                    $organizationId,
                    $protectedSourceId,
                    $protectedGrant
                ) {
                    app(
                        AcademyPaymentRetryLifecycle::class
                    )->revokeLocked(
                        'outgoing',
                        $organizationId,
                        $protectedSourceId,
                        (int) $protectedGrant->id,
                        (int) $protectedGrant->recipient_user_id
                    );
                }
            );

            $this->fail(
                'Ordinary revocation bypassed the reservation.'
            );
        } catch (\DomainException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }

        $this->assertDatabaseHas(
            'academy_outgoing_retry_authorizations',
            [
                'id' => $protectedGrant->id,
                'organization_id' => $organizationId,
                'revoked_at_utc' => null,
                'consumed_at_utc' => null,
                'replacement_submission_id' => null,
            ]
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $protectedSourceId,
                'organization_id' => $organizationId,
                'status' => 'disputed',
                'actual_received_minor' => 0,
            ]
        );

        $this->assertDatabaseMissing(
            'academy_outgoing_payments',
            [
                'organization_id' => $organizationId,
                'submission_id' => $protectedSourceId,
            ]
        );

        $this->assertSame(
            'reserved',
            $reservation->fresh()->status
        );

        $this->assertSame(
            0,
            DB::transactionLevel()
        );

        $rawSnapshot = $reservation->getRawOriginal('bank_snapshot');

        $this->assertIsString($rawSnapshot);
        $this->assertNotSame('', $rawSnapshot);

        $snapshot = json_decode(
            Crypt::decryptString($rawSnapshot),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $expectedBank = ReceivingBankAccount::query()
            ->where('organization_id', $organizationId)
            ->findOrFail($bankId);

        $this->assertSame(
            $organizationId,
            $snapshot['organization_id']
        );

        $this->assertSame(
            $bankId,
            $snapshot['receiving_bank_account_id']
        );

        $this->assertSame(
            $recipientId,
            $snapshot['recipient_user_id']
        );

        foreach ([
            'bank_name',
            'account_holder',
            'account_number',
        ] as $field) {
            $this->assertNotEmpty($snapshot[$field]);

            $this->assertSame(
                $expectedBank->getAttribute($field),
                $snapshot[$field]
            );
        }

        $this->assertArrayNotHasKey(
            'bank_snapshot',
            $reservation->toArray()
        );

        try {
            $reservation->forceFill([
                'bank_snapshot' => 'tampered',
            ])->save();

            $this->fail('Reservation snapshot was mutable.');
        } catch (\DomainException $exception) {
            $this->assertSame(
                $rawSnapshot,
                $reservation->fresh()->getRawOriginal('bank_snapshot')
            );
        }

        $reservation->refresh();

        $retryLifecycle = app(
            AcademyPaymentRetryLifecycle::class
        );

        $blockedOperations = [
            'issue' => fn () => $retryLifecycle->issueLocked(
                'outgoing',
                $organizationId,
                $submissionId,
                $recipientId,
                'transfer_failed',
                'Attempted duplicate retry.',
                true,
                $amount,
                $amount,
                24
            ),
            'revoke' => fn () => $retryLifecycle->revokeLocked(
                'outgoing',
                $organizationId,
                $submissionId,
                $authorizationId,
                $recipientId
            ),
            'ordinary_retry' => fn () => $retryLifecycle->requireActiveLocked(
                'outgoing',
                $organizationId,
                $submissionId,
                $payerId,
                $recipientId,
                $authorization->currency,
                $amount
            ),
            'consume' => fn () => $retryLifecycle->consumeLocked(
                'outgoing',
                $organizationId,
                $submissionId,
                $authorizationId,
                PHP_INT_MAX
            ),
        ];

        foreach ($blockedOperations as $operation => $callback) {
            try {
                DB::transaction($callback);

                $this->fail(
                    'Unresolved reservation permitted '.$operation
                );
            } catch (\DomainException $exception) {
                $this->assertStringContainsString(
                    'existing transfer reservation',
                    $exception->getMessage()
                );
            }

            $this->assertSame(
                'reserved',
                $reservation->fresh()->status
            );

            $this->assertNull(
                DB::table(
                    'academy_outgoing_retry_authorizations'
                )->where('organization_id', $organizationId)
                    ->where('id', $authorizationId)
                    ->value('revoked_at_utc')
            );

            $this->assertNull(
                DB::table(
                    'academy_outgoing_retry_authorizations'
                )->where('organization_id', $organizationId)
                    ->where('id', $authorizationId)
                    ->value('consumed_at_utc')
            );
        }

        DB::transaction(
            fn () => app(
                AcademyRetryReservationGuard::class
            )->assertNoUnresolvedLocked(
                'outgoing',
                $organizationId,
                PHP_INT_MAX
            )
        );

        $this->assertSame('reserved', $reservation->status);
        $this->assertSame($amount, $reservation->amount_minor);
        $this->assertSame($authorizationId, (int) $reservation->authorization_id);

        try {
            $reserve();
            $this->fail('Duplicate reservation was accepted.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString(
                'reservation',
                $exception->getMessage()
            );
        }

        $release = fn () => DB::transaction(
            fn () => $service->releaseLocked(
                'outgoing',
                $organizationId,
                (int) $reservation->id,
                $recipientId,
                true,
                'Recipient checked bank and verified no transfer.'
            )
        );

        try {
            $release();
            $this->fail('Release without payer confirmation was accepted.');
        } catch (\DomainException $exception) {
            $this->assertSame('reserved', $reservation->fresh()->status);
        }

        try {
            DB::transaction(
                fn () => $service->confirmNoTransferLocked(
                    'outgoing',
                    $organizationId,
                    (int) $reservation->id,
                    $recipientId,
                    true
                )
            );

            $this->fail('Recipient impersonated payer confirmation.');
        } catch (\DomainException $exception) {
            $this->assertNull(
                $reservation->fresh()->payer_no_transfer_at_utc
            );
        }

        DB::transaction(
            fn () => $service->confirmNoTransferLocked(
                'outgoing',
                $organizationId,
                (int) $reservation->id,
                $payerId,
                true
            )
        );

        $this->assertNotNull(
            $reservation->fresh()->payer_no_transfer_at_utc
        );

        $release();

        DB::transaction(
            fn () => app(
                AcademyRetryReservationGuard::class
            )->assertNoUnresolvedLocked(
                'outgoing',
                $organizationId,
                $submissionId
            )
        );

        $this->assertSame(
            'verified_no_transfer',
            $reservation->fresh()->status
        );

        $this->assertSame(
            $recipientId,
            (int) $reservation->fresh()->closed_by
        );

        $this->assertNotNull(
            DB::table(
                'academy_outgoing_retry_authorizations'
            )->where('id', $authorizationId)
                ->value('revoked_at_utc')
        );

        $this->assertDatabaseCount(
            'academy_outgoing_retry_reservations',
            1
        );

        $this->assertSame(
            0,
            DB::transactionLevel()
        );
    }

    private function assertPaymentNotificationIntegrity(string $direction): void
    {
        $submissionTable = $direction === 'incoming'
            ? 'academy_payment_submissions'
            : 'academy_outgoing_submissions';

        $eventTable = $direction === 'incoming'
            ? 'academy_payment_receipt_events'
            : 'academy_outgoing_receipt_events';

        $events = DB::table($eventTable)
            ->orderBy('id')
            ->get();

        $notifications = DB::table('academy_notifications')
            ->where('module', 'payments')
            ->get();

        $expectedCount = 0;

        foreach ($events as $event) {
            $type = match ($event->event_type) {
                'proof_submitted' => 'proof_submitted',
                'proof_resubmitted' => 'proof_resubmitted',
                'receipt_confirmed' => 'payment_approved',
                'issue_reported' => 'payment_rejected',
                default => null,
            };

            if ($type === null) {
                continue;
            }

            $expectedCount++;

            $submission = DB::table($submissionTable)
                ->where('organization_id', $event->organization_id)
                ->where('id', $event->submission_id)
                ->sole();

            $payerId = (int) ($direction === 'incoming'
                ? $submission->submitted_by
                : $submission->payer_user_id);

            $recipientId = (int) $submission->recipient_user_id;

            $isProof = in_array(
                $type,
                ['proof_submitted', 'proof_resubmitted'],
                true
            );

            $expectedUser = $isProof ? $recipientId : $payerId;
            $expectedActor = $isProof ? $payerId : $recipientId;

            $key = implode(':', [
                'payment',
                $direction,
                $submission->id,
                $event->id,
                $type,
            ]);

            $matching = $notifications->where('event_key', $key);

            $this->assertCount(1, $matching);

            $notification = $matching->first();

            $this->assertSame(
                (int) $event->organization_id,
                (int) $notification->organization_id
            );

            $this->assertSame(
                $expectedUser,
                (int) $notification->user_id
            );

            $this->assertSame(
                $expectedActor,
                (int) $event->actor_id
            );

            $this->assertNotSame(
                (int) $event->actor_id,
                (int) $notification->user_id
            );

            $this->assertSame($type, $notification->event_type);
            $this->assertNull($notification->read_at);
            $this->assertNotEmpty($notification->title);
            $this->assertNotEmpty($notification->message);

            $this->assertStringNotContainsString(
                'payment-proofs/',
                $notification->message
            );

            $expectedStatus = match ($type) {
                'proof_submitted', 'proof_resubmitted' => 'pending',
                'payment_approved' => 'confirmed',
                'payment_rejected' => 'disputed',
            };

            $this->assertSame($expectedStatus, $event->new_status);

            // Replay the current event inside a transaction.
            // The existing notification must not be duplicated.
            if ($submission->status === $expectedStatus) {
                DB::transaction(
                    function () use ($direction, $event, $type): void {
                        app(AcademyPaymentNotificationService::class)
                            ->record(
                                $direction,
                                (int) $event->organization_id,
                                (int) $event->submission_id,
                                (int) $event->id,
                                $type
                            );
                    }
                );

                $this->assertSame(
                    1,
                    DB::table('academy_notifications')
                        ->where('event_key', $key)
                        ->count()
                );
            }
        }

        $this->assertCount($expectedCount, $notifications);

        $this->assertSame(
            $expectedCount,
            DB::table('academy_notifications')
                ->where('module', 'payments')
                ->count()
        );

        $this->assertSame(
            0,
            DB::transactionLevel()
        );
    }

    public function test_outgoing_notification_approval_delivery(): void
    {
        $this->test_outgoing_recipient_confirms_partial_payment();

        $this->assertPaymentNotificationIntegrity('outgoing');

        $this->assertSame(
            1,
            DB::table('academy_notifications')
                ->where('event_type', 'payment_approved')
                ->count()
        );

    }

    public function test_outgoing_notification_rejection_and_resubmission(): void
    {
        $this->test_outgoing_production_lifecycle_dispute_and_resubmit();

        $this->assertPaymentNotificationIntegrity('outgoing');

        foreach (['proof_submitted', 'payment_rejected', 'proof_resubmitted'] as $type) {
            $this->assertGreaterThanOrEqual(
                1,
                DB::table('academy_notifications')
                    ->where('event_type', $type)
                    ->count()
            );
        }

    }

    public function test_outgoing_notification_review_rollback(): void
    {
        $this->test_outgoing_confirmation_audit_failure_rolls_back();

        $this->assertPaymentNotificationIntegrity('outgoing');

        $this->assertSame(
            0,
            DB::table('academy_notifications')
                ->where('event_type', 'payment_approved')
                ->count()
        );

    }

    public function test_outgoing_notification_submission_rollback(): void
    {
        $this->test_outgoing_submission_audit_failure_cleans_proof();

        $this->assertPaymentNotificationIntegrity('outgoing');

        $this->assertSame(
            0,
            DB::table('academy_notifications')
                ->where('module', 'payments')
                ->count()
        );

    }

    private function configureFinancialLifecycleModules(
        array $modules,
        int $actorId
    ): void {
        $this->assertTrue(app()->environment('testing'));

        $this->assertSame(
            ':memory:',
            DB::connection()->getDatabaseName()
        );

        $this->assertSame(
            0,
            DB::transactionLevel()
        );

        $runtime = app(
            AcademyModuleRuntime::class
        );

        $modules = $runtime->validateDependencies($modules);

        $organizationId = (int) $this->academy->id;

        $this->assertDatabaseHas('organizations', [
            'id' => $organizationId,
            'is_active' => true,
        ]);

        $registry = app(
            AcademyModuleRegistry::class
        );

        $current = $registry->current($organizationId);

        $previous = $current['modules'] ?? [];

        DB::table('academy_module_revisions')->insert([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $organizationId,
            'changed_by' => $actorId,
            'version' => ($current['version'] ?? 0) + 1,
            'enabled_modules' => json_encode(
                array_values($modules),
                JSON_THROW_ON_ERROR
            ),
            'added_modules' => json_encode(
                array_values(array_diff($modules, $previous)),
                JSON_THROW_ON_ERROR
            ),
            'removed_modules' => json_encode(
                array_values(array_diff($previous, $modules)),
                JSON_THROW_ON_ERROR
            ),
            'created_at' => now(),
        ]);

        config([
            'organization.authorization_enabled' => true,
            'academy-modules.enforcement_enabled' => true,
            'academy-modules.legacy_unconfigured_enabled' => false,
        ]);

        $this->assertSame(
            in_array('finance', $modules, true),
            $runtime->enabled($organizationId, 'finance')
        );
    }

    private function assertFinancialLifecycleRemovalBlocked(): void
    {
        $guard = app(
            AcademyModuleFinancialProtection::class
        );

        try {
            $guard->assertRemovalAllowed(
                (int) $this->academy->id,
                ['finance'],
                []
            );

            $this->fail(
                'Existing financial records must prevent removal.'
            );
        } catch (
            ValidationException $exception
        ) {
            $this->assertNotEmpty($exception->errors());
        }
    }

    public function test_financial_lifecycle_enabled_outgoing_payment(): void
    {
        $fixture = $this->paymentFixture();

        $this->configureFinancialLifecycleModules(
            ['students', 'coaching', 'finance', 'member_portal'],
            (int) $fixture['owner']->id
        );

        $id = $this->productionPending($fixture);

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        $this->assertFinancialLifecycleRemovalBlocked();

        $this->productionReview(
            $fixture,
            $id
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas(
            'academy_outgoing_payments',
            [
                'submission_id' => $id,
                'amount_minor' => 10000,
                'confirmed_by' => $fixture['coach']->id,
            ]
        );

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $fixture['obligation_id'],
                'status' => 'partial',
            ]
        );

        $this->assertFinancialLifecycleRemovalBlocked();
    }

    public function test_financial_lifecycle_disabled_outgoing_creation(): void
    {
        $owner = $this->staff('owner');
        $coach = $this->staff('coach');

        $this->loginAs($owner, 'owner');

        $this->configureFinancialLifecycleModules(
            ['students', 'coaching'],
            (int) $owner->id
        );

        $this->postJson(
            '/__tests/outgoing-obligation',
            $this->payload($coach)
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }

    public function test_financial_lifecycle_disabled_outgoing_submission(): void
    {
        $fixture = $this->paymentFixture();

        $this->configureFinancialLifecycleModules(
            ['students', 'coaching'],
            (int) $fixture['owner']->id
        );

        $before = Storage::disk('local')->allFiles();

        $this->transfer($fixture)->assertForbidden();

        $this->assertDatabaseCount(
            'academy_outgoing_submissions',
            0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        $this->assertSame(
            $before,
            Storage::disk('local')->allFiles()
        );

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $fixture['obligation_id'],
                'status' => 'issued',
            ]
        );
    }

    public function test_financial_lifecycle_disabled_outgoing_review(): void
    {
        $fixture = $this->paymentFixture();

        $id = $this->pending($fixture);

        $this->configureFinancialLifecycleModules(
            ['students', 'coaching'],
            (int) $fixture['owner']->id
        );

        $this->review($fixture, $id)->assertForbidden();

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'status' => 'pending',
            ]
        );

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $fixture['obligation_id'],
                'status' => 'issued',
            ]
        );
    }

    public function test_financial_lifecycle_outgoing_payer_cannot_confirm(): void
    {
        $fixture = $this->paymentFixture();

        $this->configureFinancialLifecycleModules(
            ['students', 'coaching', 'finance'],
            (int) $fixture['owner']->id
        );

        $id = $this->pending($fixture);

        $this->loginAs($fixture['owner'], 'owner');

        $this->postJson(
            '/__tests/outgoing-review',
            $this->receipt($fixture, $id)
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'status' => 'pending',
            ]
        );
    }

    public function test_financial_lifecycle_disabled_outgoing_workspace(): void
    {
        $fixture = $this->paymentFixture();

        $this->configureFinancialLifecycleModules(
            ['students', 'coaching'],
            (int) $fixture['owner']->id
        );

        $this->loginAs($fixture['owner'], 'owner');

        $this->get(
            route('academy.operations.outgoing.index')
        )->assertForbidden();

        $this->post(
            route('academy.operations.outgoing.submit'),
            $this->productionTransferPayload($fixture)
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_outgoing_submissions',
            0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }

    private function modernPayrollHistoryFixture(): array
    {
        $fixture = $this->paymentFixture();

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
            DB::connection()->select('PRAGMA database_list') as $database
        ) {
            $this->assertSame('', $database->file);
        }

        $organizationId = (int) $this->academy->id;

        $profile = DB::table('academy_coach_profiles')
            ->where('organization_id', $organizationId)
            ->where('user_id', $fixture['coach']->id)
            ->first();

        $profileId = $profile
            ? (int) $profile->id
            : DB::table('academy_coach_profiles')
                ->insertGetId([
                    'organization_id' => $organizationId,
                    'user_id' => $fixture['coach']->id,
                    'grade' => 'Black Belt',
                    'rate_minor' => 20000,
                    'currency' => 'MYR',
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

        $sessionId = DB::table('academy_class_sessions')
            ->insertGetId([
                'organization_id' => $organizationId,
                'coach_profile_id' => $profileId,
                'title' => 'Modern payroll history fixture',
                'starts_at_utc' => '2027-01-10 02:00:00',
                'ends_at_utc' => '2027-01-10 03:00:00',
                'rate_snapshot_minor' => 20000,
                'currency' => 'MYR',
                'status' => 'scheduled',
                'created_by' => $fixture['owner']->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        $this->assertSame(
            1,
            DB::table('academy_outgoing_obligations')
                ->where('organization_id', $organizationId)
                ->where('id', $fixture['obligation_id'])
                ->update([
                    'category' => 'payroll',
                    'description' => 'Teaching salary 2027-01',
                ])
        );

        DB::table('academy_payroll_obligation_items')
            ->insert([
                'organization_id' => $organizationId,
                'obligation_id' => $fixture['obligation_id'],
                'class_session_id' => $sessionId,
                'amount_minor' => 20000,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        $this->configureFinancialLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            (int) $fixture['owner']->id
        );

        return $fixture;
    }

    private function modernPayrollHistory(
        User $actor,
        string $role,
        string $month = '2027-01'
    ): array {
        $this->loginAs($actor, $role);

        Route::middleware(
            ['web', 'auth']
        )->get(
            '/__tests/modern-payroll-history',
            function (Request $request) {
                $history = app(
                    AcademyPayrollObligationOverview::class
                )->confirmedHistory(
                    $request,
                    $request->query('month', '2027-01')
                );

                return response()->json([
                    'total' => $history->total(),
                    'items' => $history->items(),
                ]);
            }
        );

        return $this->getJson(
            '/__tests/modern-payroll-history?month='.$month
        )->assertOk()->json();
    }

    public function test_modern_payroll_lifecycle_pending_proof_is_not_history(): void
    {
        $fixture = $this->modernPayrollHistoryFixture();

        $submission = $this->productionPending($fixture);

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $submission,
                'status' => 'pending',
            ]
        );

        $this->assertSame(
            0,
            $this->modernPayrollHistory(
                $fixture['owner'],
                'owner'
            )['total']
        );

        $this->assertSame(
            0,
            $this->modernPayrollHistory(
                $fixture['coach'],
                'coach'
            )['total']
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }

    public function test_modern_payroll_lifecycle_partial_and_full_confirmation(): void
    {
        $fixture = $this->modernPayrollHistoryFixture();

        $first = $this->productionPending($fixture);

        $this->productionReview($fixture, $first)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $history = $this->modernPayrollHistory(
            $fixture['coach'],
            'coach'
        );

        $this->assertSame(1, $history['total']);

        $this->assertSame(
            10000,
            (int) $history['items'][0]['amount_minor']
        );

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $fixture['obligation_id'],
                'status' => 'partial',
            ]
        );

        $second = $this->productionPending($fixture);

        $this->assertSame(
            1,
            $this->modernPayrollHistory(
                $fixture['coach'],
                'coach'
            )['total']
        );

        $this->productionReview($fixture, $second)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $history = $this->modernPayrollHistory(
            $fixture['owner'],
            'owner'
        );

        $this->assertSame(2, $history['total']);

        $this->assertSame(
            20000,
            (int) collect($history['items'])
                ->sum('amount_minor')
        );

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $fixture['obligation_id'],
                'status' => 'paid',
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            2
        );
    }

    public function test_modern_payroll_lifecycle_other_coach_cannot_read_salary(): void
    {
        $fixture = $this->modernPayrollHistoryFixture();

        $submission = $this->productionPending($fixture);

        $this->productionReview($fixture, $submission)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $other = $this->staff('coach');

        $this->assertSame(
            1,
            $this->modernPayrollHistory(
                $fixture['coach'],
                'coach'
            )['total']
        );

        $this->assertSame(
            0,
            $this->modernPayrollHistory(
                $other,
                'coach'
            )['total']
        );
    }

    public function test_modern_payroll_lifecycle_confirmed_history_survives_disabled_payroll(): void
    {
        $fixture = $this->modernPayrollHistoryFixture();

        $submission = $this->productionPending($fixture);

        $this->productionReview($fixture, $submission)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->configureFinancialLifecycleModules(
            ['coaching'],
            (int) $fixture['owner']->id
        );

        foreach (['owner', 'coach'] as $role) {
            $history = $this->modernPayrollHistory(
                $fixture[$role],
                $role
            );

            $this->assertSame(1, $history['total']);

            $this->assertSame(
                10000,
                (int) $history['items'][0]['amount_minor']
            );
        }

        $this->loginAs($fixture['owner'], 'owner');

        $this->get(
            route('academy.operations.outgoing.index')
        )->assertForbidden();
    }

    public function test_modern_payroll_lifecycle_history_period_and_private_fields(): void
    {
        $fixture = $this->modernPayrollHistoryFixture();

        $submission = $this->productionPending($fixture);

        $this->productionReview($fixture, $submission)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $history = $this->modernPayrollHistory(
            $fixture['coach'],
            'coach'
        );

        $this->assertSame(1, $history['total']);

        $this->assertSame(
            0,
            $this->modernPayrollHistory(
                $fixture['coach'],
                'coach',
                '2027-02'
            )['total']
        );

        $this->assertSame(
            0,
            $this->modernPayrollHistory(
                $fixture['coach'],
                'coach',
                '2026-12'
            )['total']
        );

        $expected = [
            'id',
            'obligation_id',
            'amount_minor',
            'currency',
            'obligation_number',
            'recipient_name',
        ];

        $actual = array_keys($history['items'][0]);

        sort($expected);
        sort($actual);

        $this->assertSame($expected, $actual);
    }

    public function test_modern_payroll_lifecycle_read_does_not_modify_ledger(): void
    {
        $fixture = $this->modernPayrollHistoryFixture();

        $submission = $this->productionPending($fixture);

        $this->productionReview($fixture, $submission)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $tables = [
            'academy_outgoing_obligations',
            'academy_outgoing_submissions',
            'academy_outgoing_payments',
            'academy_outgoing_receipt_events',
            'academy_payroll_obligation_items',
        ];

        $before = [];

        foreach ($tables as $table) {
            $before[$table] = DB::table($table)
                ->orderBy('id')
                ->get()
                ->toJson();
        }

        foreach (['owner', 'coach'] as $role) {
            $this->assertSame(
                1,
                $this->modernPayrollHistory(
                    $fixture[$role],
                    $role
                )['total']
            );
        }

        foreach ($tables as $table) {
            $this->assertSame(
                $before[$table],
                DB::table($table)
                    ->orderBy('id')
                    ->get()
                    ->toJson()
            );
        }
    }

    private function assertModernHistoryAmount(
        array $fixture,
        int $count,
        int $amount
    ): void {
        foreach (['owner', 'coach'] as $role) {
            $history = $this->modernPayrollHistory(
                $fixture[$role],
                $role
            );

            $this->assertSame(
                $count,
                $history['total']
            );

            $this->assertSame(
                $count,
                count($history['items'])
            );

            $this->assertSame(
                $amount,
                (int) collect($history['items'])
                    ->sum('amount_minor')
            );

            $this->assertSame(
                $count,
                collect($history['items'])
                    ->pluck('id')
                    ->unique()
                    ->count()
            );
        }
    }

    public function test_modern_history_integrity_multiple_classes_do_not_duplicate_payments(): void
    {
        $fixture = $this->modernPayrollHistoryFixture();

        $item = DB::table(
            'academy_payroll_obligation_items'
        )->where(
            'organization_id',
            $this->academy->id
        )->where(
            'obligation_id',
            $fixture['obligation_id']
        )->first();

        $this->assertNotNull($item);

        $session = DB::table(
            'academy_class_sessions'
        )->where(
            'organization_id',
            $this->academy->id
        )->where(
            'id',
            $item->class_session_id
        )->first();

        $this->assertNotNull($session);

        DB::table('academy_payroll_obligation_items')
            ->where('id', $item->id)
            ->update(['amount_minor' => 5000]);

        DB::table('academy_class_sessions')
            ->where('id', $session->id)
            ->update(['rate_snapshot_minor' => 5000]);

        foreach ([11, 12, 13] as $day) {
            $copy = (array) $session;

            unset($copy['id']);

            $copy['title'] = 'Historical class '.$day;
            $copy['starts_at_utc'] =
                '2027-01-'.$day.' 02:00:00';
            $copy['ends_at_utc'] =
                '2027-01-'.$day.' 03:00:00';
            $copy['rate_snapshot_minor'] = 5000;

            $sessionId = DB::table(
                'academy_class_sessions'
            )->insertGetId($copy);

            DB::table(
                'academy_payroll_obligation_items'
            )->insert([
                'organization_id' => $this->academy->id,
                'obligation_id' => $fixture['obligation_id'],
                'class_session_id' => $sessionId,
                'amount_minor' => 5000,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $items = DB::table(
            'academy_payroll_obligation_items'
        )->where(
            'organization_id',
            $this->academy->id
        )->where(
            'obligation_id',
            $fixture['obligation_id']
        );

        $this->assertSame(4, $items->count());

        $this->assertSame(
            20000,
            (int) $items->sum('amount_minor')
        );

        $first = $this->productionPending($fixture);

        $this->productionReview($fixture, $first)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertModernHistoryAmount(
            $fixture,
            1,
            10000
        );

        $second = $this->productionPending($fixture);

        $this->productionReview($fixture, $second)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertModernHistoryAmount(
            $fixture,
            2,
            20000
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            2
        );
    }

    public function test_modern_history_integrity_disputed_source_is_excluded(): void
    {
        $fixture = $this->modernPayrollHistoryFixture();

        $submission = $this->productionPending($fixture);

        $this->productionReview($fixture, $submission)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertModernHistoryAmount(
            $fixture,
            1,
            10000
        );

        // Deliberately simulate inconsistent historical data
        // in isolated SQLite only. This is not a production
        // dispute transition.

        $this->assertSame(
            1,
            DB::table('academy_outgoing_submissions')
                ->where('organization_id', $this->academy->id)
                ->where('id', $submission)
                ->update(['status' => 'disputed'])
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            1
        );

        $this->assertModernHistoryAmount(
            $fixture,
            0,
            0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            1
        );
    }

    public function test_modern_history_integrity_unconfirmed_second_transfer_preserves_first_receipt(): void
    {
        $fixture = $this->modernPayrollHistoryFixture();

        $first = $this->productionPending($fixture);

        $this->productionReview($fixture, $first)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $second = $this->productionPending($fixture);

        $this->assertNotSame($first, $second);

        // Synthetic disputed source for query isolation.

        $this->assertSame(
            1,
            DB::table('academy_outgoing_submissions')
                ->where('organization_id', $this->academy->id)
                ->where('id', $second)
                ->update(['status' => 'disputed'])
        );

        $this->assertModernHistoryAmount(
            $fixture,
            1,
            10000
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            1
        );
    }

    public function test_modern_history_integrity_non_recipient_confirmation_is_excluded(): void
    {
        $fixture = $this->modernPayrollHistoryFixture();

        $submission = $this->productionPending($fixture);

        $this->productionReview($fixture, $submission)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertModernHistoryAmount(
            $fixture,
            1,
            10000
        );

        // Simulate a corrupted ledger confirmer in SQLite.

        $this->assertSame(
            1,
            DB::table('academy_outgoing_payments')
                ->where('organization_id', $this->academy->id)
                ->where('submission_id', $submission)
                ->update([
                    'confirmed_by' => $fixture['owner']->id,
                ])
        );

        $this->assertModernHistoryAmount(
            $fixture,
            0,
            0
        );
    }

    public function test_modern_history_integrity_currency_mismatch_is_excluded(): void
    {
        $fixture = $this->modernPayrollHistoryFixture();

        $submission = $this->productionPending($fixture);

        $this->productionReview($fixture, $submission)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertModernHistoryAmount(
            $fixture,
            1,
            10000
        );

        // Simulate inconsistent currency metadata in SQLite.

        $this->assertSame(
            1,
            DB::table('academy_outgoing_payments')
                ->where('organization_id', $this->academy->id)
                ->where('submission_id', $submission)
                ->update(['currency' => 'USD'])
        );

        $this->assertModernHistoryAmount(
            $fixture,
            0,
            0
        );
    }

    public function test_modern_history_integrity_non_payroll_payment_is_excluded(): void
    {
        $fixture = $this->modernPayrollHistoryFixture();

        $submission = $this->productionPending($fixture);

        $this->productionReview($fixture, $submission)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertModernHistoryAmount(
            $fixture,
            1,
            10000
        );

        $this->assertSame(
            1,
            DB::table('academy_outgoing_obligations')
                ->where('organization_id', $this->academy->id)
                ->where('id', $fixture['obligation_id'])
                ->update(['category' => 'bonus'])
        );

        $this->assertModernHistoryAmount(
            $fixture,
            0,
            0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            1
        );
    }

    public function test_modern_history_dispute_actual_not_received_is_excluded(): void
    {
        $fixture = $this->modernPayrollHistoryFixture();

        $submission = $this->productionPending($fixture);

        $this->reconciliationIssue(
            $fixture,
            $submission,
            '0.00',
            'not_received'
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $submission,
                'status' => 'disputed',
                'actual_received_minor' => 0,
                'issue_code' => 'not_received',
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        $this->assertModernHistoryAmount(
            $fixture,
            0,
            0
        );

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $fixture['obligation_id'],
                'status' => 'issued',
            ]
        );
    }

    public function test_modern_history_dispute_partial_unreconciled_receipt_is_excluded(): void
    {
        $fixture = $this->modernPayrollHistoryFixture();

        $submission = $this->productionPending($fixture);

        $this->reconciliationIssue(
            $fixture,
            $submission,
            '40.00'
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $submission,
                'status' => 'disputed',
                'actual_received_minor' => 4000,
                'issue_code' => 'wrong_amount',
            ]
        );

        $this->assertModernHistoryAmount(
            $fixture,
            0,
            0
        );

        $this->reconciliationIssue(
            $fixture,
            $submission,
            '60.00'
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $submission,
                'status' => 'disputed',
                'actual_received_minor' => 6000,
            ]
        );

        $this->assertModernHistoryAmount(
            $fixture,
            0,
            0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }

    public function test_modern_history_dispute_preserves_previous_confirmed_salary(): void
    {
        $fixture = $this->modernPayrollHistoryFixture();

        $first = $this->productionPending($fixture);

        $this->productionReview($fixture, $first)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertModernHistoryAmount(
            $fixture,
            1,
            10000
        );

        $second = $this->productionPending($fixture);

        $this->reconciliationIssue(
            $fixture,
            $second,
            '0.00',
            'not_received'
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $first,
                'status' => 'confirmed',
            ]
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $second,
                'status' => 'disputed',
            ]
        );

        $this->assertModernHistoryAmount(
            $fixture,
            1,
            10000
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            1
        );

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $fixture['obligation_id'],
                'status' => 'partial',
            ]
        );
    }

    public function test_modern_history_dispute_authorized_retry_is_counted_only_after_confirmation(): void
    {
        $fixture = $this->modernPayrollHistoryFixture();

        $first = $this->productionPending($fixture);

        $this->reconciliationIssue(
            $fixture,
            $first,
            '0.00',
            'not_received'
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertModernHistoryAmount(
            $fixture,
            0,
            0
        );

        $fixture['retry_submission_id'] = $first;

        $this->loginAs(
            $fixture['coach'],
            'coach'
        );

        $this->postJson(
            route('academy.payments.retry.change'),
            $this->outgoingRetryAuthorizationPayload(
                $fixture
            )
        )->assertOk();

        $second = $this->productionPending(
            $fixture,
            [
                'previous_submission_id' => $first,
            ]
        );

        $this->assertNotSame($first, $second);

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $second,
                'previous_submission_id' => $first,
                'status' => 'pending',
            ]
        );

        $this->assertModernHistoryAmount(
            $fixture,
            0,
            0
        );

        $this->productionReview(
            $fixture,
            $second
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertModernHistoryAmount(
            $fixture,
            1,
            10000
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $first,
                'status' => 'disputed',
            ]
        );

        $this->assertDatabaseHas(
            'academy_outgoing_payments',
            [
                'submission_id' => $second,
                'amount_minor' => 10000,
                'confirmed_by' => $fixture['coach']->id,
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            1
        );
    }

    public function test_modern_history_dispute_confirmed_salary_cannot_be_reclassified(): void
    {
        $fixture = $this->modernPayrollHistoryFixture();

        $submission = $this->productionPending($fixture);

        $this->productionReview(
            $fixture,
            $submission
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertModernHistoryAmount(
            $fixture,
            1,
            10000
        );

        $this->reconciliationIssue(
            $fixture,
            $submission,
            '0.00',
            'not_received'
        )->assertUnprocessable();

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $submission,
                'status' => 'confirmed',
            ]
        );

        $this->assertModernHistoryAmount(
            $fixture,
            1,
            10000
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            1
        );
    }

    private function historicalExternalAcademy(): Organization
    {
        $academy = new Organization;

        $academy->forceFill([
            'name' => 'External Historical Academy',
            'slug' => 'history-'.Str::lower(Str::random(8)),
            'student_code_prefix' => Str::upper(Str::random(8)),
            'timezone' => 'Asia/Kuala_Lumpur',
            'currency' => 'MYR',
            'locale' => 'en',
            'is_active' => true,
        ])->saveOrFail();

        return $academy;
    }

    private function historicalAssignCoach(
        User $coach,
        Organization $academy
    ): void {
        $membership = DB::table(
            'organization_memberships'
        )->insertGetId([
            'organization_id' => $academy->id,
            'user_id' => $coach->id,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('organization_user_roles')->insert([
            'membership_id' => $membership,
            'role_id' => Role::findByName('coach', 'web')->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function historicalConfigureAcademy(): User
    {
        $owner = $this->staff('owner');

        $this->configureFinancialLifecycleModules(
            ['coaching', 'teaching', 'payroll', 'finance'],
            (int) $owner->id
        );

        $this->assertTrue(
            app(AcademyModuleRuntime::class)->enabled(
                (int) $this->academy->id,
                'finance'
            )
        );

        $this->assertTrue(
            app(AcademyModuleRuntime::class)->enabled(
                (int) $this->academy->id,
                'payroll'
            )
        );

        return $owner;
    }

    private function confirmedHistoricalSecurityFixture(): array
    {
        $fixture = $this->modernPayrollHistoryFixture();

        $submission = $this->productionPending($fixture);

        $this->productionReview(
            $fixture,
            $submission
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertModernHistoryAmount(
            $fixture,
            1,
            10000
        );

        return $fixture;
    }

    public function test_modern_history_security_external_owner_cannot_read_salary(): void
    {
        $fixture = $this->confirmedHistoricalSecurityFixture();

        $original = $this->academy;

        $this->academy = $this->historicalExternalAcademy();

        $owner = $this->historicalConfigureAcademy();

        $history = $this->modernPayrollHistory(
            $owner,
            'owner'
        );

        $this->assertSame(0, $history['total']);
        $this->assertSame([], $history['items']);

        $this->academy = $original;

        $this->assertModernHistoryAmount(
            $fixture,
            1,
            10000
        );
    }

    public function test_modern_history_security_same_coach_is_scoped_to_current_academy(): void
    {
        $fixture = $this->confirmedHistoricalSecurityFixture();

        $original = $this->academy;

        $external = $this->historicalExternalAcademy();

        $this->historicalAssignCoach(
            $fixture['coach'],
            $external
        );

        $this->academy = $external;

        $this->historicalConfigureAcademy();

        $history = $this->modernPayrollHistory(
            $fixture['coach'],
            'coach'
        );

        $this->assertSame(0, $history['total']);
        $this->assertSame([], $history['items']);

        $this->academy = $original;

        $history = $this->modernPayrollHistory(
            $fixture['coach'],
            'coach'
        );

        $this->assertSame(1, $history['total']);

        $this->assertSame(
            10000,
            (int) $history['items'][0]['amount_minor']
        );
    }

    public function test_modern_history_security_two_populated_academies_remain_independent(): void
    {
        $first = $this->confirmedHistoricalSecurityFixture();

        $original = $this->academy;

        $external = $this->historicalExternalAcademy();

        $this->academy = $external;

        // Configure the second tenant before creating
        // any financial obligation. Enforcement stays on.

        $this->historicalConfigureAcademy();

        $this->assertTrue(
            config('academy-modules.enforcement_enabled')
        );

        $this->flushSession();

        $second = $this->confirmedHistoricalSecurityFixture();

        $this->assertNotSame(
            $first['obligation_id'],
            $second['obligation_id']
        );

        $history = $this->modernPayrollHistory(
            $second['owner'],
            'owner'
        );

        $this->assertSame(1, $history['total']);

        $this->assertSame(
            (int) $second['obligation_id'],
            (int) $history['items'][0]['obligation_id']
        );

        $this->academy = $original;

        $history = $this->modernPayrollHistory(
            $first['owner'],
            'owner'
        );

        $this->assertSame(1, $history['total']);

        $this->assertSame(
            (int) $first['obligation_id'],
            (int) $history['items'][0]['obligation_id']
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            2
        );

        $this->assertSame(
            1,
            DB::table('academy_outgoing_payments')
                ->where('organization_id', $original->id)
                ->count()
        );

        $this->assertSame(
            1,
            DB::table('academy_outgoing_payments')
                ->where('organization_id', $external->id)
                ->count()
        );

        $this->assertTrue(
            config('academy-modules.enforcement_enabled')
        );
    }

    public function test_modern_history_security_developer_with_owner_membership_is_denied(): void
    {
        $fixture = $this->confirmedHistoricalSecurityFixture();

        $developer = $this->staff('owner');

        $developer->assignRole('developer');

        $this->assertTrue(
            $developer->fresh()->hasRole('developer')
        );

        $this->loginAs($developer, 'owner');

        $this->getJson(
            '/__tests/modern-payroll-history?month=2027-01'
        )->assertForbidden();

        $this->assertModernHistoryAmount(
            $fixture,
            1,
            10000
        );
    }

    public function test_modern_history_security_developer_monitoring_does_not_grant_salary_access(): void
    {
        $fixture = $this->confirmedHistoricalSecurityFixture();

        $developer = $this->staff('owner');

        $developer->assignRole('developer');

        config([
            'platform.monitoring_enabled' => true,
        ]);

        $this->loginAs($developer, 'owner');

        $this->getJson(
            '/__tests/modern-payroll-history?month=2027-01'
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            1
        );

        config([
            'platform.monitoring_enabled' => false,
        ]);

        $this->assertModernHistoryAmount(
            $fixture,
            1,
            10000
        );
    }

    public function test_modern_history_security_revoked_coach_membership_is_denied(): void
    {
        $fixture = $this->confirmedHistoricalSecurityFixture();

        $this->assertSame(
            1,
            DB::table('organization_memberships')
                ->where('organization_id', $this->academy->id)
                ->where('user_id', $fixture['coach']->id)
                ->update(['is_active' => false])
        );

        $this->loginAs(
            $fixture['coach'],
            'coach'
        );

        $this->getJson(
            '/__tests/modern-payroll-history?month=2027-01'
        )->assertForbidden();

        $history = $this->modernPayrollHistory(
            $fixture['owner'],
            'owner'
        );

        $this->assertSame(1, $history['total']);

        $this->assertSame(
            10000,
            (int) $history['items'][0]['amount_minor']
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            1
        );
    }

    private function payrollPlatformDeveloper(): User
    {
        $developer = $this->staff('owner');

        $developer->forceFill([
            'is_active' => true,
            'must_change_password' => false,
            'password' => Hash::make(
                'PlatformHistoryTest123!'
            ),
        ])->saveOrFail();

        $developer->assignRole('developer');

        $developer = $developer->fresh();

        $this->assertTrue(
            $developer->hasRole('developer')
        );

        return $developer;
    }

    private function payrollHistoryRequest(
        User $actor,
        string $role
    ): Request {
        $this->assertTrue(
            app()->environment('testing')
        );

        $this->assertTrue(
            config('organization.authorization_enabled')
        );

        $this->assertTrue(
            config('academy-modules.enforcement_enabled')
        );

        $actor = $actor->fresh();

        $this->assertInstanceOf(User::class, $actor);

        // Synchronize Laravel's authenticated actor before
        // replacing the container request.

        $this->actingAs($actor, 'web');

        $request = Request::create(
            '/__tests/platform-payroll-history',
            'GET'
        );

        $session = new Store(
            'payroll-platform-history-test',
            new ArraySessionHandler(120)
        );

        $session->start();

        $this->assertSame(
            OrganizationContext::SESSION_KEY,
            config('organization.session_key')
        );

        $session->put(
            OrganizationContext::SESSION_KEY,
            [
                'user_id' => $actor->getKey(),
                'organization_id' => (int) $this->academy->id,
            ]
        );

        $session->put(
            config('active-role.session_key'),
            [
                'user_id' => $actor->getKey(),
                'role' => $role,
            ]
        );

        $request->setLaravelSession($session);

        $request->attributes->set(
            'organization_id',
            (int) $this->academy->id
        );

        $request->attributes->set(
            'active_role',
            $role
        );

        // Binding the request may replace its user resolver.
        // Set the resolver after container rebinding.

        $this->app->instance('request', $request);

        $request->setUserResolver(
            fn ($guard = null) => $actor
        );

        $this->assertSame(
            $request,
            app('request')
        );

        $this->assertSame(
            $actor->getKey(),
            $request->user()?->getKey()
        );

        $this->assertSame(
            $actor->getKey(),
            auth('web')->id()
        );

        $this->assertSame(
            $actor->getKey(),
            app('request')->user()?->getKey()
        );

        $this->assertSame(
            (int) $this->academy->id,
            $request->attributes->get('organization_id')
        );

        // Positive controls must establish a real academy
        // membership and role before testing history access.

        if (! $actor->isDeveloper()) {
            $membership = app(
                OrganizationContext::class
            )->resolve(
                $actor,
                $session
            );

            $this->assertNotNull($membership);

            $this->assertSame(
                (int) $this->academy->id,
                (int) $membership->organization_id
            );

            $this->assertSame(
                $role,
                app(
                    OrganizationAuthorization::class
                )->role(
                    $actor,
                    $session
                )
            );

            $this->assertSame(
                (int) $this->academy->id,
                app(
                    OrganizationStaffAuthorization::class
                )->organizationId($actor)
            );
        }

        return $request;
    }

    private function assertBothPayrollHistoriesDenied(
        Request $request
    ): void {
        $operations = [
            fn () => app(
                AcademyPayrollSettlementService::class
            )->legacyHistory($request, '2027-01'),

            fn () => app(
                AcademyPayrollObligationOverview::class
            )->confirmedHistory($request, '2027-01'),
        ];

        foreach ($operations as $operation) {
            try {
                $operation();

                $this->fail(
                    'Unauthorized payroll history was accessible.'
                );
            } catch (
                HttpExceptionInterface $e
            ) {
                $this->assertSame(
                    403,
                    $e->getStatusCode()
                );
            }
        }
    }

    private function enterPayrollPlatformContext(
        User $developer
    ): Request {
        config([
            'platform.monitoring_enabled' => true,
        ]);

        $request = $this->payrollHistoryRequest(
            $developer,
            'owner'
        );

        $context = app(
            PlatformContext::class
        );

        $context->enter(
            $developer,
            $request->session(),
            'PlatformHistoryTest123!'
        );

        $request->attributes->set(
            'platform_active',
            true
        );

        $request->attributes->remove('organization_id');
        $request->attributes->remove('active_role');

        $this->assertSame(
            $developer->getKey(),
            $request->user()?->getKey()
        );

        $this->assertSame(
            $developer->getKey(),
            auth('web')->id()
        );

        $this->assertTrue(
            $request->attributes->get('platform_active')
        );

        $this->assertTrue(
            $context->selected($request->session())
        );

        $this->assertTrue(
            $context->resolve(
                $developer,
                $request->session()
            )
        );

        $this->assertFalse(
            $request->session()->exists(
                config('organization.session_key')
            )
        );

        $this->assertFalse(
            $request->session()->exists(
                config('active-role.session_key')
            )
        );

        return $request;
    }

    public function test_platform_payroll_history_owner_direct_positive_control(): void
    {
        $fixture = $this->confirmedHistoricalSecurityFixture();

        $request = $this->payrollHistoryRequest(
            $fixture['owner'],
            'owner'
        );

        $modern = app(
            AcademyPayrollObligationOverview::class
        )->confirmedHistory(
            $request,
            '2027-01'
        );

        $legacy = app(
            AcademyPayrollSettlementService::class
        )->legacyHistory(
            $request,
            '2027-01'
        );

        $this->assertSame(1, $modern->total());

        $this->assertSame(
            10000,
            (int) collect($modern->items())
                ->sum('amount_minor')
        );

        $this->assertSame(0, $legacy->total());
    }

    public function test_platform_payroll_history_developer_with_owner_context_is_denied(): void
    {
        $fixture = $this->confirmedHistoricalSecurityFixture();

        $developer = $this->payrollPlatformDeveloper();

        $request = $this->payrollHistoryRequest(
            $developer,
            'owner'
        );

        $this->assertBothPayrollHistoriesDenied(
            $request
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            1
        );
    }

    public function test_platform_payroll_history_authenticated_technical_context_is_denied(): void
    {
        $fixture = $this->confirmedHistoricalSecurityFixture();

        $developer = $this->payrollPlatformDeveloper();

        $request = $this->enterPayrollPlatformContext(
            $developer
        );

        $authorization = app(
            PlatformDeveloperAuthorization::class
        );

        $permissions = $authorization->permissions(
            $developer
        );

        $this->assertNotEmpty($permissions);

        foreach ($permissions as $permission) {
            $this->assertStringStartsWith(
                'platform.',
                $permission
            );

            $this->assertTrue(
                $authorization->allowsRequest(
                    $request,
                    $permission
                )
            );
        }

        $this->assertBothPayrollHistoriesDenied(
            $request
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            1
        );
    }

    public function test_platform_payroll_history_forged_business_attributes_are_denied(): void
    {
        $fixture = $this->confirmedHistoricalSecurityFixture();

        $developer = $this->payrollPlatformDeveloper();

        $request = $this->enterPayrollPlatformContext(
            $developer
        );

        $request->attributes->set(
            'organization_id',
            (int) $this->academy->id
        );

        $request->attributes->set(
            'active_role',
            'owner'
        );

        $this->assertBothPayrollHistoriesDenied(
            $request
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            1
        );
    }

    public function test_platform_payroll_history_conflicting_session_context_is_denied(): void
    {
        $fixture = $this->confirmedHistoricalSecurityFixture();

        $developer = $this->payrollPlatformDeveloper();

        $request = $this->enterPayrollPlatformContext(
            $developer
        );

        $request->session()->put(
            config('organization.session_key'),
            [
                'user_id' => $developer->id,
                'organization_id' => (int) $this->academy->id,
            ]
        );

        $request->session()->put(
            config('active-role.session_key'),
            [
                'user_id' => $developer->id,
                'role' => 'owner',
            ]
        );

        $context = app(
            PlatformContext::class
        );

        $this->assertTrue(
            $context->selected($request->session())
        );

        $this->assertFalse(
            $context->resolve(
                $developer,
                $request->session()
            )
        );

        $this->assertBothPayrollHistoriesDenied(
            $request
        );
    }

    public function test_platform_payroll_history_leaving_platform_does_not_grant_business_access(): void
    {
        $fixture = $this->confirmedHistoricalSecurityFixture();

        $developer = $this->payrollPlatformDeveloper();

        $request = $this->enterPayrollPlatformContext(
            $developer
        );

        $context = app(
            PlatformContext::class
        );

        $context->leave($request->session());

        $request->attributes->remove('platform_active');

        $this->assertFalse(
            $context->selected($request->session())
        );

        $this->assertFalse(
            $request->session()->exists(
                config('organization.session_key')
            )
        );

        $this->assertFalse(
            $request->session()->exists(
                config('active-role.session_key')
            )
        );

        $this->assertBothPayrollHistoriesDenied(
            $request
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            1
        );
    }

    public function test_platform_payroll_history_denial_preserves_confirmed_ledger(): void
    {
        $fixture = $this->confirmedHistoricalSecurityFixture();

        $tables = [
            'academy_outgoing_obligations',
            'academy_outgoing_submissions',
            'academy_outgoing_payments',
            'academy_outgoing_receipt_events',
            'academy_payroll_obligation_items',
            'academy_payroll_settlements',
            'academy_payroll_settlement_items',
        ];

        $before = [];

        foreach ($tables as $table) {
            $before[$table] = DB::table($table)
                ->orderBy('id')
                ->get()
                ->toJson();
        }

        $developer = $this->payrollPlatformDeveloper();

        $request = $this->enterPayrollPlatformContext(
            $developer
        );

        $this->assertBothPayrollHistoriesDenied(
            $request
        );

        foreach ($tables as $table) {
            $this->assertSame(
                $before[$table],
                DB::table($table)
                    ->orderBy('id')
                    ->get()
                    ->toJson()
            );
        }

        $ownerRequest = $this->payrollHistoryRequest(
            $fixture['owner'],
            'owner'
        );

        $history = app(
            AcademyPayrollObligationOverview::class
        )->confirmedHistory(
            $ownerRequest,
            '2027-01'
        );

        $this->assertSame(1, $history->total());

        $this->assertSame(
            10000,
            (int) collect($history->items())
                ->sum('amount_minor')
        );
    }

    private function enableOutgoingSettlementAcceptance(
        array $fixture,
        bool $integrationEnabled = true
    ): void {
        $this->assertTrue(app()->environment('testing'));

        $this->assertSame(
            'sqlite',
            DB::connection()->getDriverName()
        );

        $this->assertSame(
            ':memory:',
            DB::connection()->getDatabaseName()
        );

        $this->configureFinancialLifecycleModules(
            ['students', 'coaching'],
            (int) $fixture['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => $integrationEnabled,
        ]);

        $this->assertSame(
            AcademySettlementAccessPolicy::SETTLEMENT_ONLY,
            app(
                AcademySettlementAccessPolicy::class
            )->mode(
                (int) $this->academy->id,
                'finance'
            )
        );

        $this->assertFalse(
            app(
                AcademyModuleRuntime::class
            )->enabled(
                (int) $this->academy->id,
                'finance'
            )
        );
    }

    public function test_settlement_acceptance_existing_outgoing_proof(): void
    {
        $fixture = $this->paymentFixture();

        $this->enableOutgoingSettlementAcceptance($fixture);

        $id = $this->pending($fixture);

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'organization_id' => $this->academy->id,
                'obligation_id' => $fixture['obligation_id'],
                'status' => 'pending',
                'amount_minor' => 10000,
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            1
        );

        $submission = DB::table('academy_outgoing_submissions')
            ->find($id);

        Storage::disk('local')->assertExists(
            $submission->proof_path
        );
    }

    public function test_settlement_acceptance_existing_pending_receipt(): void
    {
        $fixture = $this->paymentFixture();

        $id = $this->pending($fixture);

        $this->enableOutgoingSettlementAcceptance($fixture);

        $this->review($fixture, $id)->assertSuccessful();

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'status' => 'confirmed',
            ]
        );

        $this->assertDatabaseHas(
            'academy_outgoing_payments',
            [
                'organization_id' => $this->academy->id,
                'obligation_id' => $fixture['obligation_id'],
                'submission_id' => $id,
                'amount_minor' => 10000,
                'confirmed_by' => $fixture['coach']->id,
            ]
        );

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $fixture['obligation_id'],
                'status' => 'partial',
            ]
        );
    }

    public function test_settlement_acceptance_full_existing_obligation(): void
    {
        $fixture = $this->paymentFixture();

        $this->enableOutgoingSettlementAcceptance($fixture);

        $first = $this->pending($fixture);

        $this->review($fixture, $first)
            ->assertSuccessful();

        $second = $this->pending($fixture);

        $this->review($fixture, $second)
            ->assertSuccessful();

        $this->assertNotSame($first, $second);

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            2
        );

        $this->assertSame(
            20000,
            (int) DB::table('academy_outgoing_payments')
                ->where(
                    'organization_id',
                    $this->academy->id
                )
                ->where(
                    'obligation_id',
                    $fixture['obligation_id']
                )
                ->sum('amount_minor')
        );

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $fixture['obligation_id'],
                'status' => 'paid',
            ]
        );

        $this->transfer($fixture)->assertForbidden();

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            2
        );

        $this->assertDatabaseCount(
            'academy_outgoing_submissions',
            2
        );
    }

    public function test_settlement_acceptance_actual_receipt_required(): void
    {
        $fixture = $this->paymentFixture();

        $this->enableOutgoingSettlementAcceptance($fixture);

        $id = $this->pending($fixture);

        $this->review(
            $fixture,
            $id,
            ['receipt_verified' => false]
        )->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'status' => 'pending',
            ]
        );

        $this->review($fixture, $id)->assertSuccessful();

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            1
        );
    }

    public function test_settlement_acceptance_payer_cannot_confirm(): void
    {
        $fixture = $this->paymentFixture();

        $this->enableOutgoingSettlementAcceptance($fixture);

        $id = $this->pending($fixture);

        $this->loginAs($fixture['owner'], 'owner');

        $this->postJson(
            '/__tests/outgoing-review',
            $this->receipt($fixture, $id)
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'status' => 'pending',
            ]
        );
    }

    public function test_settlement_acceptance_other_coach_cannot_confirm(): void
    {
        $fixture = $this->paymentFixture();

        $other = $this->staff('coach');

        $this->enableOutgoingSettlementAcceptance($fixture);

        $id = $this->pending($fixture);

        $this->loginAs($other, 'coach');

        $this->postJson(
            '/__tests/outgoing-review',
            $this->receipt($fixture, $id)
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        $this->review($fixture, $id)->assertSuccessful();

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            1
        );
    }

    public function test_settlement_acceptance_password_still_required(): void
    {
        $fixture = $this->paymentFixture();

        $this->enableOutgoingSettlementAcceptance($fixture);

        $before = Storage::disk('local')->allFiles();

        $this->transfer(
            $fixture,
            ['password' => 'incorrect']
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_outgoing_submissions',
            0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        $this->assertSame(
            $before,
            Storage::disk('local')->allFiles()
        );
    }

    public function test_settlement_acceptance_duplicate_pending_denied(): void
    {
        $fixture = $this->paymentFixture();

        $this->enableOutgoingSettlementAcceptance($fixture);

        $id = $this->pending($fixture);

        $this->transfer($fixture)->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_outgoing_submissions',
            1
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'status' => 'pending',
            ]
        );
    }

    public function test_settlement_acceptance_confirmed_replay_denied(): void
    {
        $fixture = $this->paymentFixture();

        $this->enableOutgoingSettlementAcceptance($fixture);

        $id = $this->pending($fixture);

        $this->review($fixture, $id)->assertSuccessful();

        $before = DB::table('academy_outgoing_payments')
            ->orderBy('id')
            ->get()
            ->toJson();

        $this->review($fixture, $id)->assertForbidden();

        $this->assertSame(
            $before,
            DB::table('academy_outgoing_payments')
                ->orderBy('id')
                ->get()
                ->toJson()
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            1
        );
    }

    public function test_settlement_acceptance_new_obligation_denied(): void
    {
        $fixture = $this->paymentFixture();

        $this->enableOutgoingSettlementAcceptance($fixture);

        $this->loginAs($fixture['owner'], 'owner');

        $this->postJson(
            '/__tests/outgoing-obligation',
            $this->payload($fixture['coach'])
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            1
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        $id = $this->pending($fixture);

        $this->review($fixture, $id)->assertSuccessful();

        $this->assertDatabaseCount(
            'academy_outgoing_obligations',
            1
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            1
        );
    }

    public function test_settlement_acceptance_default_flag_preserves_denial(): void
    {
        $fixture = $this->paymentFixture();

        $id = $this->pending($fixture);

        $this->enableOutgoingSettlementAcceptance(
            $fixture,
            false
        );

        $this->transfer($fixture)->assertForbidden();

        $this->review($fixture, $id)->assertForbidden();

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'status' => 'pending',
            ]
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $this->review($fixture, $id)->assertSuccessful();

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            1
        );
    }

    public function test_settlement_acceptance_production_workspace_preserves_write_locks(): void
    {
        $fixture = $this->paymentFixture();

        $this->enableOutgoingSettlementAcceptance($fixture);

        $this->loginAs($fixture['owner'], 'owner');

        $this->get(
            route('academy.operations.outgoing.index')
        )->assertOk()
            ->assertViewHas('settlementOnly', true)
            ->assertSee('Historical Outgoing Settlement');

        $this->post(
            route('academy.operations.outgoing.submit'),
            $this->productionTransferPayload($fixture)
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_outgoing_submissions',
            0
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        $this->assertFinancialLifecycleRemovalBlocked();
    }

    private function settlementDisputedOutgoing(): array
    {
        $f = $this->paymentFixture();

        $id = $this->productionPending($f);

        $this->reconciliationIssue($f, $id, '60.00')
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->enableOutgoingSettlementAcceptance($f);

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'status' => 'disputed',
                'actual_received_minor' => 6000,
            ]
        );

        $this->assertDatabaseCount('academy_outgoing_payments', 0);

        return [$f, $id];
    }

    private function settlementOutgoingReconciliation(
        array $f,
        int $id,
        array $overrides = []
    ) {
        return $this->review(
            $f,
            $id,
            array_replace([
                'operation' => 'reconcile',
                'actual_minor' => 6000,
                'receipt_verified' => true,
                'final_settlement_verified' => true,
                'remarks' => 'Final bank settlement verified.',
            ], $overrides)
        );
    }

    public function test_settlement_reconciliation_outgoing_actual_receipt(): void
    {
        [$f, $id] = $this->settlementDisputedOutgoing();

        $this->settlementOutgoingReconciliation($f, $id)
            ->assertSuccessful();

        $this->assertDatabaseHas(
            'academy_outgoing_payments',
            [
                'organization_id' => $this->academy->id,
                'submission_id' => $id,
                'amount_minor' => 6000,
                'confirmed_by' => $f['coach']->id,
            ]
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'status' => 'confirmed',
                'amount_minor' => 10000,
                'actual_received_minor' => 6000,
            ]
        );

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $f['obligation_id'],
                'status' => 'partial',
            ]
        );

        $this->assertDatabaseHas(
            'academy_outgoing_receipt_events',
            [
                'submission_id' => $id,
                'previous_status' => 'disputed',
                'new_status' => 'confirmed',
                'actual_received_minor' => 6000,
            ]
        );
    }

    public function test_settlement_reconciliation_outgoing_final_acknowledgement(): void
    {
        [$f, $id] = $this->settlementDisputedOutgoing();

        $this->settlementOutgoingReconciliation($f, $id, [
            'final_settlement_verified' => false,
        ])->assertUnprocessable();

        $this->assertDatabaseCount('academy_outgoing_payments', 0);

        $this->settlementOutgoingReconciliation($f, $id)
            ->assertSuccessful();

        $this->assertDatabaseCount('academy_outgoing_payments', 1);
    }

    public function test_settlement_reconciliation_outgoing_amount_integrity(): void
    {
        [$f, $id] = $this->settlementDisputedOutgoing();

        foreach ([4000, 8000, 10000] as $amount) {
            $this->settlementOutgoingReconciliation($f, $id, [
                'actual_minor' => $amount,
            ])->assertUnprocessable();

            $this->assertDatabaseCount('academy_outgoing_payments', 0);

            $this->assertDatabaseHas(
                'academy_outgoing_submissions',
                [
                    'id' => $id,
                    'status' => 'disputed',
                    'actual_received_minor' => 6000,
                ]
            );
        }

        $this->settlementOutgoingReconciliation($f, $id)
            ->assertSuccessful();

        $this->assertSame(
            6000,
            (int) DB::table('academy_outgoing_payments')
                ->sum('amount_minor')
        );
    }

    public function test_settlement_reconciliation_outgoing_tampered_proof(): void
    {
        [$f, $id] = $this->settlementDisputedOutgoing();

        $path = DB::table('academy_outgoing_submissions')
            ->where('id', $id)
            ->value('proof_path');

        $this->assertNotEmpty($path);

        $original = Storage::disk('local')->get($path);

        Storage::disk('local')->put(
            $path,
            'Tampered outgoing settlement proof'
        );

        $this->settlementOutgoingReconciliation($f, $id)
            ->assertUnprocessable();

        $this->assertDatabaseCount('academy_outgoing_payments', 0);

        Storage::disk('local')->put($path, $original);

        $this->settlementOutgoingReconciliation($f, $id)
            ->assertSuccessful();

        $this->assertDatabaseCount('academy_outgoing_payments', 1);
    }

    public function test_settlement_reconciliation_outgoing_replay(): void
    {
        [$f, $id] = $this->settlementDisputedOutgoing();

        $this->settlementOutgoingReconciliation($f, $id)
            ->assertSuccessful();

        $before = DB::table('academy_outgoing_payments')
            ->orderBy('id')
            ->get()
            ->toJson();

        $this->settlementOutgoingReconciliation($f, $id)
            ->assertForbidden();

        $this->assertSame(
            $before,
            DB::table('academy_outgoing_payments')
                ->orderBy('id')
                ->get()
                ->toJson()
        );

        $this->assertDatabaseCount('academy_outgoing_payments', 1);
    }

    public function test_settlement_reconciliation_outgoing_remaining_balance(): void
    {
        [$f, $id] = $this->settlementDisputedOutgoing();

        $this->settlementOutgoingReconciliation($f, $id)
            ->assertSuccessful();

        $next = (int) $this->transfer($f, [
            'amount_minor' => 14000,
        ])->assertCreated()->json('id');

        $this->assertGreaterThan(0, $next);

        $this->review($f, $next, [
            'actual_minor' => 14000,
        ])->assertSuccessful();

        $this->assertDatabaseHas(
            'academy_outgoing_obligations',
            [
                'id' => $f['obligation_id'],
                'status' => 'paid',
            ]
        );

        $this->assertDatabaseCount('academy_outgoing_payments', 2);

        $this->assertSame(
            20000,
            (int) DB::table('academy_outgoing_payments')
                ->where('obligation_id', $f['obligation_id'])
                ->sum('amount_minor')
        );
    }

    private function settlementRetryOutgoingFixture(): array
    {
        $f = $this->outgoingRetryAuthorizationFixture();

        $this->configureFinancialLifecycleModules(
            [],
            (int) $f['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $this->assertSame(
            'settlement_only',
            app(AcademySettlementAccessPolicy::class)
                ->mode((int) $this->academy->id, 'finance')
        );

        Route::middleware([
            'web',
            'auth',
        ])->post(
            '/__tests/settlement-retry-outgoing',
            function (Request $request) {
                try {
                    $id = app(
                        AcademyPaymentRetryAuthorizationService::class
                    )->change(
                        request: $request,
                        direction: 'outgoing',
                        organizationId: (int) $request->input('organization_id'),
                        submissionId: (int) $request->input('submission_id'),
                        operation: (string) $request->input('operation'),
                        authorizationId: $request->filled('authorization_id')
                            ? (int) $request->input('authorization_id')
                            : null,
                        resolution: $request->input('resolution'),
                        reason: $request->input('reason'),
                        finalTransferVerified: $request->boolean('final_transfer_verified'),
                        maximumMinor: $request->filled('maximum_amount')
                            ? app(AcademyBillingPeriod::class)
                                ->minor($request->input('maximum_amount'))
                            : null,
                        validHours: (int) $request->input('valid_hours', 24)
                    );
                } catch (\DomainException|\InvalidArgumentException $exception) {
                    throw ValidationException::withMessages([
                        'retry_authorization' => $exception->getMessage(),
                    ]);
                }

                return response()->json([
                    'authorization_id' => $id,
                ]);
            }
        );

        $this->loginAs($f['coach'], 'coach');

        return $f;
    }

    public function test_settlement_retry_outgoing_issue_revoke(): void
    {
        $f = $this->settlementRetryOutgoingFixture();

        $payload = $this->outgoingRetryAuthorizationPayload($f);

        $id = $this->postJson(
            '/__tests/settlement-retry-outgoing',
            $payload
        )->assertOk()->json('authorization_id');

        $this->assertDatabaseHas('academy_outgoing_retry_authorizations', [
            'id' => $id,
            'organization_id' => $this->academy->id,
            'submission_id' => $f['retry_submission_id'],
            'authorized_by' => $f['coach']->id,
            'maximum_minor' => 10000,
            'consumed_at_utc' => null,
            'revoked_at_utc' => null,
        ]);

        $this->postJson(
            '/__tests/settlement-retry-outgoing',
            array_replace($payload, [
                'operation' => 'revoke',
                'authorization_id' => $id,
            ])
        )->assertOk();

        $this->assertNotNull(
            DB::table('academy_outgoing_retry_authorizations')
                ->where('id', $id)
                ->value('revoked_at_utc')
        );

        $this->assertDatabaseCount('academy_outgoing_payments', 0);
    }

    public function test_settlement_retry_outgoing_duplicate_denied(): void
    {
        $f = $this->settlementRetryOutgoingFixture();

        $payload = $this->outgoingRetryAuthorizationPayload($f);

        $this->postJson(
            '/__tests/settlement-retry-outgoing',
            $payload
        )->assertOk();

        $this->postJson(
            '/__tests/settlement-retry-outgoing',
            $payload
        )->assertUnprocessable();

        $this->assertDatabaseCount('academy_outgoing_retry_authorizations', 1);
        $this->assertDatabaseCount('academy_outgoing_payments', 0);
    }

    public function test_settlement_retry_outgoing_payer_denied(): void
    {
        $f = $this->settlementRetryOutgoingFixture();

        $this->loginAs($f['owner'], 'owner');

        $this->postJson(
            '/__tests/settlement-retry-outgoing',
            $this->outgoingRetryAuthorizationPayload($f)
        )->assertForbidden();

        $this->assertDatabaseCount('academy_outgoing_retry_authorizations', 0);
        $this->assertDatabaseCount('academy_outgoing_payments', 0);
    }

    public function test_settlement_retry_outgoing_verification_required(): void
    {
        $f = $this->settlementRetryOutgoingFixture();

        $this->postJson(
            '/__tests/settlement-retry-outgoing',
            $this->outgoingRetryAuthorizationPayload($f, [
                'final_transfer_verified' => false,
            ])
        )->assertUnprocessable();

        $this->assertDatabaseCount('academy_outgoing_retry_authorizations', 0);
        $this->assertDatabaseCount('academy_outgoing_payments', 0);
    }

    public function test_settlement_retry_outgoing_positive_receipt_denied(): void
    {
        $f = $this->settlementRetryOutgoingFixture();

        DB::table('academy_outgoing_submissions')
            ->where('organization_id', $this->academy->id)
            ->where('id', $f['retry_submission_id'])
            ->update([
                'actual_received_minor' => 100,
                'issue_code' => 'wrong_amount',
            ]);

        $this->postJson(
            '/__tests/settlement-retry-outgoing',
            $this->outgoingRetryAuthorizationPayload($f)
        )->assertUnprocessable();

        $this->assertDatabaseCount('academy_outgoing_retry_authorizations', 0);
        $this->assertDatabaseCount('academy_outgoing_payments', 0);
    }

    public function test_settlement_replacement_outgoing_consumes_authorization(): void
    {
        $f = $this->settlementRetryOutgoingFixture();

        $this->loginAs($f['coach'], 'coach');

        $response = $this->postJson(
            '/__tests/settlement-retry-outgoing',
            $this->outgoingRetryAuthorizationPayload($f)
        )->assertOk();

        $grant = AcademyOutgoingRetryAuthorization::findOrFail(
            $response->json('authorization_id')
        );

        $replacement = (int) $this->transfer($f, [
            'previous_submission_id' => $f['retry_submission_id'],
        ])->assertCreated()->json('id');

        $grant->refresh();

        $this->assertNotNull($grant->consumed_at_utc);
        $this->assertSame(
            $replacement,
            (int) $grant->replacement_submission_id
        );

        $this->assertDatabaseHas('academy_outgoing_submissions', [
            'id' => $replacement,
            'previous_submission_id' => $f['retry_submission_id'],
            'status' => 'pending',
        ]);

        $this->transfer($f, [
            'previous_submission_id' => $f['retry_submission_id'],
        ])->assertUnprocessable();

        $this->assertDatabaseCount('academy_outgoing_submissions', 2);
        $this->assertDatabaseCount('academy_outgoing_payments', 0);
    }

    public function test_settlement_replacement_outgoing_rejects_excess_amount(): void
    {
        $f = $this->settlementRetryOutgoingFixture();

        $this->loginAs($f['coach'], 'coach');

        $response = $this->postJson(
            '/__tests/settlement-retry-outgoing',
            $this->outgoingRetryAuthorizationPayload($f, [
                'maximum_amount' => '50.00',
            ])
        )->assertOk();

        $this->transfer($f, [
            'previous_submission_id' => $f['retry_submission_id'],
        ])->assertUnprocessable();

        $grant = AcademyOutgoingRetryAuthorization::findOrFail(
            $response->json('authorization_id')
        );

        $this->assertNull($grant->consumed_at_utc);
        $this->assertDatabaseCount('academy_outgoing_submissions', 1);
    }

    public function test_settlement_replacement_outgoing_rejects_revoked_authorization(): void
    {
        $f = $this->settlementRetryOutgoingFixture();

        $this->loginAs($f['coach'], 'coach');

        $payload = $this->outgoingRetryAuthorizationPayload($f);

        $response = $this->postJson(
            '/__tests/settlement-retry-outgoing',
            $payload
        )->assertOk();

        $id = $response->json('authorization_id');

        $this->postJson(
            '/__tests/settlement-retry-outgoing',
            array_replace($payload, [
                'operation' => 'revoke',
                'authorization_id' => $id,
            ])
        )->assertOk();

        $this->transfer($f, [
            'previous_submission_id' => $f['retry_submission_id'],
        ])->assertUnprocessable();

        $this->assertNull(
            AcademyOutgoingRetryAuthorization::findOrFail($id)
                ->consumed_at_utc
        );

        $this->assertDatabaseCount('academy_outgoing_submissions', 1);
    }

    public function test_settlement_replacement_outgoing_rejects_expired_authorization(): void
    {
        $f = $this->settlementRetryOutgoingFixture();

        $this->loginAs($f['coach'], 'coach');

        $response = $this->postJson(
            '/__tests/settlement-retry-outgoing',
            $this->outgoingRetryAuthorizationPayload($f, [
                'valid_hours' => 1,
            ])
        )->assertOk();

        $grant = AcademyOutgoingRetryAuthorization::findOrFail(
            $response->json('authorization_id')
        );

        $this->assertNull($grant->consumed_at_utc);

        $this->travel(2)->hours();

        try {
            $this->transfer($f, [
                'previous_submission_id' => $f['retry_submission_id'],
            ])->assertUnprocessable();

            $grant->refresh();

            $this->assertNull($grant->consumed_at_utc);
            $this->assertNull($grant->replacement_submission_id);
            $this->assertNull($grant->revoked_at_utc);

            $this->assertDatabaseCount('academy_outgoing_submissions', 1);
            $this->assertDatabaseCount('academy_outgoing_payments', 0);

            $this->assertDatabaseHas('academy_outgoing_submissions', [
                'id' => $f['retry_submission_id'],
                'status' => 'disputed',
                'actual_received_minor' => 0,
                'issue_code' => 'not_received',
            ]);
        } finally {
            $this->travelBack();
        }
    }

    public function test_settlement_replacement_outgoing_final_receipt(): void
    {
        $f = $this->settlementRetryOutgoingFixture();

        $this->loginAs($f['coach'], 'coach');

        $response = $this->postJson(
            '/__tests/settlement-retry-outgoing',
            $this->outgoingRetryAuthorizationPayload($f)
        )->assertOk();

        $grant = AcademyOutgoingRetryAuthorization::findOrFail(
            $response->json('authorization_id')
        );

        $replacement = (int) $this->transfer($f, [
            'previous_submission_id' => $f['retry_submission_id'],
        ])->assertCreated()->json('id');

        $grant->refresh();

        $this->assertNotNull($grant->consumed_at_utc);
        $this->assertSame(
            $replacement,
            (int) $grant->replacement_submission_id
        );

        $this->assertDatabaseHas('academy_outgoing_submissions', [
            'id' => $replacement,
            'previous_submission_id' => $f['retry_submission_id'],
            'status' => 'pending',
        ]);

        $this->transfer($f, [
            'previous_submission_id' => $f['retry_submission_id'],
        ])->assertUnprocessable();

        $this->assertDatabaseCount('academy_outgoing_submissions', 2);
        $this->assertDatabaseCount('academy_outgoing_payments', 0);

        $originalId = (int) $f['retry_submission_id'];

        $replacementRow = DB::table('academy_outgoing_submissions')
            ->where('organization_id', $this->academy->id)
            ->where('previous_submission_id', $originalId)
            ->where('status', 'pending')
            ->sole();

        $replacementId = (int) $replacementRow->id;
        $amount = (int) $replacementRow->amount_minor;

        $this->assertGreaterThan(0, $amount);

        $this->assertDatabaseCount('academy_outgoing_payments', 0);

        $this->review($f, $replacementId, [
            'actual_minor' => $amount,
            'receipt_verified' => true,
        ])->assertSuccessful();

        $this->assertDatabaseHas('academy_outgoing_submissions', [
            'id' => $replacementId,
            'organization_id' => $this->academy->id,
            'status' => 'confirmed',
        ]);

        $this->assertDatabaseHas('academy_outgoing_payments', [
            'organization_id' => $this->academy->id,
            'submission_id' => $replacementId,
            'amount_minor' => $amount,
            'confirmed_by' => $f['coach']->id,
        ]);

        $this->assertDatabaseMissing('academy_outgoing_payments', [
            'submission_id' => $originalId,
        ]);

        $this->assertDatabaseCount('academy_outgoing_payments', 1);

        $this->assertDatabaseHas('academy_outgoing_submissions', [
            'id' => $originalId,
            'status' => 'disputed',
        ]);

        $before = DB::table('academy_outgoing_payments')
            ->orderBy('id')
            ->get()
            ->toJson();

        $this->review($f, $replacementId, [
            'actual_minor' => $amount,
            'receipt_verified' => true,
        ])->assertForbidden();

        $this->assertSame(
            $before,
            DB::table('academy_outgoing_payments')
                ->orderBy('id')
                ->get()
                ->toJson()
        );

        $this->assertDatabaseCount('academy_outgoing_payments', 1);

    }

    public function test_settlement_outgoing_atomic_retry_consumption_failure_rolls_back(): void
    {
        $injected = false;
        $snapshot = null;

        AcademyOutgoingRetryAuthorization::updating(
            function ($authorization) use (
                &$injected,
                &$snapshot
            ): never {
                $this->assertTrue(
                    $authorization->isDirty('consumed_at_utc')
                );

                $this->assertNotNull(
                    $authorization->replacement_submission_id
                );

                $original = DB::table(
                    'academy_outgoing_submissions'
                )->where(
                    'organization_id',
                    $authorization->organization_id
                )->where(
                    'id',
                    $authorization->submission_id
                )->first();

                $this->assertNotNull($original);
                $this->assertSame('disputed', $original->status);

                $replacement = DB::table(
                    'academy_outgoing_submissions'
                )->where(
                    'organization_id',
                    $authorization->organization_id
                )->where(
                    'id',
                    $authorization->replacement_submission_id
                )->first();

                $this->assertNotNull($replacement);
                $this->assertNotSame(
                    $original->proof_path,
                    $replacement->proof_path
                );

                Storage::disk('local')
                    ->assertExists($replacement->proof_path);

                $snapshot = [
                    'replacement_proof_path' => $replacement->proof_path,
                    'authorization_id' => $authorization->id,
                    'organization_id' => $authorization->organization_id,
                    'original_id' => $original->id,
                    'replacement_id' => $authorization->replacement_submission_id,
                    'proof_path' => $original->proof_path,
                    'proof_hash' => hash(
                        'sha256',
                        Storage::disk('local')
                            ->get($original->proof_path)
                    ),
                ];

                $injected = true;

                throw new \DomainException(
                    'Simulated atomic retry consumption failure.'
                );
            }
        );

        $this->withoutExceptionHandling();

        $failure = null;

        try {
            $this->test_settlement_replacement_outgoing_consumes_authorization();
        } catch (\Throwable $exception) {
            $failure = $exception;
        }

        $this->assertTrue(
            $injected,
            'The retry consumption failure was not reached.'
        );

        $this->assertNotNull($failure);
        $this->assertNotNull($snapshot);

        $grant = AcademyOutgoingRetryAuthorization::findOrFail(
            $snapshot['authorization_id']
        );

        $this->assertNull($grant->consumed_at_utc);
        $this->assertNull($grant->replacement_submission_id);
        $this->assertNull($grant->revoked_at_utc);

        $this->assertDatabaseMissing('academy_outgoing_submissions', [
            'id' => $snapshot['replacement_id'],
            'organization_id' => $snapshot['organization_id'],
        ]);

        $this->assertDatabaseHas('academy_outgoing_submissions', [
            'id' => $snapshot['original_id'],
            'organization_id' => $snapshot['organization_id'],
            'status' => 'disputed',
            'actual_received_minor' => 0,
            'issue_code' => 'not_received',
        ]);

        $this->assertDatabaseMissing('academy_outgoing_receipt_events', [
            'submission_id' => $snapshot['replacement_id'],
            'organization_id' => $snapshot['organization_id'],
        ]);

        $this->assertDatabaseCount('academy_outgoing_payments', 0);

        $disk = Storage::disk('local');

        $disk->assertExists($snapshot['proof_path']);

        $disk->assertMissing(
            $snapshot['replacement_proof_path']
        );

        $this->assertSame(
            [$snapshot['proof_path']],
            array_values(
                $disk->allFiles(
                    'payment-proofs/'.$snapshot['organization_id']
                )
            )
        );

        $this->assertSame(
            $snapshot['proof_hash'],
            hash('sha256', $disk->get($snapshot['proof_path']))
        );

        $this->assertSame(
            0,
            DB::transactionLevel()
        );

        $this->assertSame(
            1,
            DB::table('academy_outgoing_submissions')
                ->where(
                    'organization_id',
                    $snapshot['organization_id']
                )->count()
        );
    }

    public function test_reserved_completion_outgoing_acceptance_and_rollback(): void
    {
        $f = $this->outgoingRetryAuthorizationFixture();
        $this->loginAs($f['coach'], 'coach');

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $this->outgoingRetryAuthorizationPayload($f)
        )->assertOk();

        $authorizationId = (int) $response->json('authorization_id');

        $authorization = DB::table(
            'academy_outgoing_retry_authorizations'
        )->where('id', $authorizationId)->first();

        $this->assertNotNull($authorization);

        $organizationId = (int) $authorization->organization_id;
        $submissionId = (int) $authorization->submission_id;
        $payerId = (int) $authorization->payer_user_id;
        $recipientId = (int) $authorization->recipient_user_id;
        $amount = (int) $authorization->maximum_minor;

        $bankId = (int) DB::table(
            'receiving_bank_accounts'
        )->where('organization_id', $organizationId)
            ->where('recipient_user_id', $recipientId)
            ->where('is_active', true)
            ->value('id');

        $this->assertGreaterThan(0, $bankId);

        $service = app(
            AcademyRetryTransferReservationLifecycle::class
        );

        $reserve = fn () => DB::transaction(
            fn () => $service->reserveLocked(
                'outgoing',
                $organizationId,
                $submissionId,
                $payerId,
                $recipientId,
                $bankId,
                $authorization->currency,
                $amount,
                $amount
            )
        );

        $reservation = $reserve();

        $this->assertSame(0, DB::transactionLevel());

        Storage::fake('local');

        $lifecycle = app(
            AcademyRetryTransferReservationLifecycle::class
        );

        $reservationTable = 'academy_outgoing_retry_reservations';
        $authorizationTable = 'academy_outgoing_retry_authorizations';
        $submissionTable = 'academy_outgoing_submissions';
        $paymentTable = 'academy_outgoing_payments';

        $reservationId = (int) $reservation->id;

        $reservationQuery = DB::table($reservationTable)
            ->where('organization_id', $organizationId)
            ->where('id', $reservationId);

        $authorizationQuery = DB::table($authorizationTable)
            ->where('organization_id', $organizationId)
            ->where('id', $reservation->authorization_id);

        $sourceQuery = DB::table($submissionTable)
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId);

        $source = $sourceQuery->sole();

        $this->assertSame('disputed', $source->status);
        $this->assertSame('not_received', $source->issue_code);
        $this->assertSame(0, (int) $source->actual_received_minor);

        $snapshot = json_decode(
            Crypt::decryptString(
                $reservation->bank_snapshot
            ),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $proof = app(
            AcademyPaymentProofStorage::class
        )->store(
            $organizationId,
            UploadedFile::fake()
                ->image('reserved-transfer.png')
        );

        $beforeReservation = (array) $reservationQuery->sole();
        $beforeAuthorization = (array) $authorizationQuery->sole();
        $beforeSource = (array) $sourceQuery->sole();

        $ledgerCount = DB::table($paymentTable)
            ->where('organization_id', $organizationId)
            ->count();

        $replacementQuery = DB::table($submissionTable)
            ->where('organization_id', $organizationId)
            ->where('previous_submission_id', $submissionId);

        $this->assertSame(0, $replacementQuery->count());

        $createReplacement = function (
            array $overrides = []
        ) use (
            $lifecycle,
            $reservationId,
            $organizationId,
            $submissionId,
            $payerId,
            $recipientId,
            $bankId,
            $reservation,
            $source,
            $snapshot,
            $proof
        ): int {
            $lifecycle->requireReservedProofLocked(
                'outgoing',
                $organizationId,
                $reservationId,
                $submissionId,
                $payerId,
                $recipientId,
                $bankId,
                $reservation->currency,
                (int) $reservation->amount_minor
            );

            $replacement = new AcademyOutgoingSubmission;

            $replacement->forceFill(array_merge([
                'organization_id' => $organizationId,
                'obligation_id' => $source->obligation_id,

                'payer_user_id' => $payerId,
                'recipient_user_id' => $recipientId,
                'receiving_bank_account_id' => $bankId,
                'previous_submission_id' => $submissionId,
                'currency' => $reservation->currency,
                'amount_minor' => (int) $reservation->amount_minor,
                'transferred_on' => $source->transferred_on,
                'transfer_reference' => 'RESERVED-'.Str::random(20),
                'proof_path' => $proof['proof_path'],
                'proof_sha256' => $proof['proof_sha256'],
                'bank_account_snapshot' => [
                    'bank_name' => $snapshot['bank_name'],
                    'account_holder' => $snapshot['account_holder'],
                    'account_number' => $snapshot['account_number'],
                ],
                'status' => 'pending',
            ], $overrides))->saveOrFail();

            return (int) $replacement->id;
        };

        $complete = fn (
            int $replacementId,
            int $actorId,
            int $tenantId
        ) => $lifecycle->completeReservedProofLocked(
            'outgoing',
            $tenantId,
            $reservationId,
            $submissionId,
            $replacementId,
            $actorId
        );

        $assertUnchanged = function () use (
            $reservationQuery,
            $authorizationQuery,
            $sourceQuery,
            $replacementQuery,
            $beforeReservation,
            $beforeAuthorization,
            $beforeSource,
            $paymentTable,
            $organizationId,
            $ledgerCount
        ): void {
            $this->assertSame(
                $beforeReservation,
                (array) $reservationQuery->sole()
            );

            $this->assertSame(
                $beforeAuthorization,
                (array) $authorizationQuery->sole()
            );

            $this->assertSame(
                $beforeSource,
                (array) $sourceQuery->sole()
            );

            $this->assertSame(0, $replacementQuery->count());

            $this->assertSame(
                $ledgerCount,
                DB::table($paymentTable)
                    ->where('organization_id', $organizationId)
                    ->count()
            );

            $this->assertSame(0, DB::transactionLevel());
        };

        $assertDenied = function (
            callable $operation
        ) use ($assertUnchanged): void {
            try {
                DB::transaction($operation, 1);

                $this->fail(
                    'Invalid reserved completion was accepted.'
                );
            } catch (\DomainException) {
                $assertUnchanged();
            }
        };

        // Wrong payer.
        $assertDenied(function () use (
            $createReplacement,
            $complete,
            $recipientId,
            $organizationId
        ): void {
            $complete(
                $createReplacement(),
                $recipientId,
                $organizationId
            );
        });

        // Wrong tenant.
        $assertDenied(function () use (
            $createReplacement,
            $complete,
            $payerId
        ): void {
            $complete(
                $createReplacement(),
                $payerId,
                PHP_INT_MAX
            );
        });

        // Amount differs from the reserved amount.
        $assertDenied(function () use (
            $createReplacement,
            $complete,
            $reservation,
            $payerId,
            $organizationId
        ): void {
            $complete(
                $createReplacement([
                    'amount_minor' => (int) $reservation->amount_minor + 1,
                ]),
                $payerId,
                $organizationId
            );
        });

        // Bank snapshot differs from the reserved account.
        $assertDenied(function () use (
            $createReplacement,
            $complete,
            $snapshot,
            $payerId,
            $organizationId
        ): void {
            $complete(
                $createReplacement([
                    'bank_account_snapshot' => [
                        'bank_name' => $snapshot['bank_name'],
                        'account_holder' => $snapshot['account_holder'],
                        'account_number' => 'INVALID-SNAPSHOT',
                    ],
                ]),
                $payerId,
                $organizationId
            );
        });

        // Incorrect proof hash.
        $assertDenied(function () use (
            $createReplacement,
            $complete,
            $payerId,
            $organizationId
        ): void {
            $complete(
                $createReplacement([
                    'proof_sha256' => str_repeat('0', 64),
                ]),
                $payerId,
                $organizationId
            );
        });

        // Simulate a failure after both lifecycle writes.
        try {
            DB::transaction(function () use (
                $createReplacement,
                $complete,
                $payerId,
                $organizationId,
                $reservationQuery,
                $authorizationQuery
            ): void {
                $replacementId = $createReplacement();

                $complete(
                    $replacementId,
                    $payerId,
                    $organizationId
                );

                $this->assertSame(
                    'proof_submitted',
                    $reservationQuery->value('status')
                );

                $this->assertNotNull(
                    $authorizationQuery->value('consumed_at_utc')
                );

                throw new \RuntimeException(
                    'Reserved completion rollback simulation.'
                );
            }, 1);

            $this->fail('Expected transaction failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'Reserved completion rollback simulation.',
                $exception->getMessage()
            );
        }

        $assertUnchanged();

        // Retry the same evidence without another bank transfer.
        $replacementId = DB::transaction(function () use (
            $createReplacement,
            $complete,
            $payerId,
            $organizationId
        ): int {
            $replacementId = $createReplacement();

            $complete(
                $replacementId,
                $payerId,
                $organizationId
            );

            return $replacementId;
        }, 1);

        $closed = $reservationQuery->sole();
        $consumed = $authorizationQuery->sole();

        $this->assertSame('proof_submitted', $closed->status);
        $this->assertSame($payerId, (int) $closed->closed_by);
        $this->assertNotNull($closed->closed_at_utc);

        $this->assertSame(
            $beforeReservation['bank_snapshot'],
            $closed->bank_snapshot
        );

        $this->assertNotNull($consumed->consumed_at_utc);

        $this->assertSame(
            $replacementId,
            (int) $consumed->replacement_submission_id
        );

        $this->assertSame(
            'pending',
            $replacementQuery->sole()->status
        );

        $this->assertSame(
            $beforeSource,
            (array) $sourceQuery->sole()
        );

        $this->assertSame(
            $ledgerCount,
            DB::table($paymentTable)
                ->where('organization_id', $organizationId)
                ->count()
        );

        $closedSnapshot = (array) $reservationQuery->sole();
        $consumedSnapshot = (array) $authorizationQuery->sole();

        // Closed reservations cannot be consumed twice.
        try {
            DB::transaction(
                fn () => $complete(
                    $replacementId,
                    $payerId,
                    $organizationId
                )
            );

            $this->fail('Reservation replay was accepted.');
        } catch (\DomainException) {
            $this->assertSame(
                $closedSnapshot,
                (array) $reservationQuery->sole()
            );

            $this->assertSame(
                $consumedSnapshot,
                (array) $authorizationQuery->sole()
            );
        }

        $this->assertSame(1, $replacementQuery->count());
        $this->assertSame(0, DB::transactionLevel());

        Storage::disk('local')
            ->assertExists($proof['proof_path']);

    }

    public function test_reserved_submission_outgoing_acceptance_and_cleanup(): void
    {
        $f = $this->outgoingRetryAuthorizationFixture();
        $this->loginAs($f['coach'], 'coach');

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $this->outgoingRetryAuthorizationPayload($f)
        )->assertOk();

        $authorizationId = (int) $response->json('authorization_id');

        $authorization = DB::table(
            'academy_outgoing_retry_authorizations'
        )->where('id', $authorizationId)->first();

        $this->assertNotNull($authorization);

        $organizationId = (int) $authorization->organization_id;
        $submissionId = (int) $authorization->submission_id;
        $payerId = (int) $authorization->payer_user_id;
        $recipientId = (int) $authorization->recipient_user_id;
        $amount = (int) $authorization->maximum_minor;

        $bankId = (int) DB::table(
            'receiving_bank_accounts'
        )->where('organization_id', $organizationId)
            ->where('recipient_user_id', $recipientId)
            ->where('is_active', true)
            ->value('id');

        $this->assertGreaterThan(0, $bankId);

        $service = app(
            AcademyRetryTransferReservationLifecycle::class
        );

        $reserve = fn () => DB::transaction(
            fn () => $service->reserveLocked(
                'outgoing',
                $organizationId,
                $submissionId,
                $payerId,
                $recipientId,
                $bankId,
                $authorization->currency,
                $amount,
                $amount
            )
        );

        $reservation = $reserve();

        $this->assertSame(0, DB::transactionLevel());

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $submissionTable = 'academy_outgoing_submissions';
        $reservationTable = 'academy_outgoing_retry_reservations';
        $authorizationTable = 'academy_outgoing_retry_authorizations';
        $paymentTable = 'academy_outgoing_payments';
        $eventTable = 'academy_outgoing_receipt_events';

        $reservationId = (int) $reservation->id;

        $sourceQuery = DB::table($submissionTable)
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId);

        $source = $sourceQuery->sole();

        $this->assertSame('disputed', $source->status);
        $this->assertSame('not_received', $source->issue_code);
        $this->assertSame(0, (int) $source->actual_received_minor);

        $reservationQuery = DB::table($reservationTable)
            ->where('organization_id', $organizationId)
            ->where('id', $reservationId);

        $authorizationQuery = DB::table($authorizationTable)
            ->where('organization_id', $organizationId)
            ->where('id', $reservation->authorization_id);

        $replacementQuery = DB::table($submissionTable)
            ->where('organization_id', $organizationId)
            ->where('previous_submission_id', $submissionId);

        $disk = Storage::disk('local');

        $this->assertTrue($disk->exists($source->proof_path));

        $originalHash = hash(
            'sha256',
            $disk->get($source->proof_path)
        );

        $beforeFiles = $disk->allFiles();
        sort($beforeFiles);

        $beforeSource = (array) $sourceQuery->sole();
        $beforeReservation = (array) $reservationQuery->sole();
        $beforeAuthorization = (array) $authorizationQuery->sole();

        $ledgerCount = DB::table($paymentTable)
            ->where('organization_id', $organizationId)
            ->count();

        $eventCount = DB::table($eventTable)
            ->where('organization_id', $organizationId)
            ->count();

        $this->assertSame(0, $replacementQuery->count());

        $snapshot = json_decode(
            Crypt::decryptString(
                $reservation->bank_snapshot
            ),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        // Test-only endpoint: production routes remain unchanged.
        Route::middleware(['web', 'auth'])
            ->post(
                '/__tests/reserved-outgoing-submit',
                function (Request $request) {
                    $id = app(
                        AcademyOutgoingPaymentService::class
                    )->submit(
                        $request,
                        (int) $request->input('organization_id'),
                        (int) $request->input('obligation_id'),
                        (int) $request->input('bank_id'),
                        (int) $request->input('amount_minor'),
                        $request->input('transferred_on'),
                        $request->input('reference'),
                        $request->file('proof'),
                        $request->input('password'),
                        (int) $request->input('previous_submission_id'),
                        (int) $request->input('reservation_id')
                    );

                    return response()->json(['id' => $id], 201);
                }
            );

        $payer = User::query()
            ->findOrFail($payerId);

        $this->loginAs($payer, 'owner');

        $send = function (
            array $overrides = []
        ) use (
            $organizationId,
            $source,
            $reservation,
            $reservationId,
            $submissionId,
            $bankId
        ) {
            return $this->post(
                '/__tests/reserved-outgoing-submit',
                array_merge([
                    'organization_id' => $organizationId,
                    'obligation_id' => $source->obligation_id,
                    'bank_id' => $bankId,
                    'password' => 'OutgoingTestPassword123!',
                    'previous_submission_id' => $submissionId,
                    'reservation_id' => $reservationId,
                    'amount_minor' => (int) $reservation->amount_minor,
                    'transferred_on' => Carbon::parse($source->transferred_on)->format('Y-m-d'),
                    'reference' => 'RESERVED-'.Str::random(20),
                    'proof' => UploadedFile::fake()
                        ->image('reserved-transfer.png'),
                ], $overrides),
                ['Accept' => 'application/json']
            );
        };

        $assertUnchanged = function () use (
            $reservationQuery,
            $authorizationQuery,
            $sourceQuery,
            $replacementQuery,
            $beforeReservation,
            $beforeAuthorization,
            $beforeSource,
            $beforeFiles,
            $disk,
            $source,
            $originalHash,
            $paymentTable,
            $eventTable,
            $organizationId,
            $ledgerCount,
            $eventCount
        ): void {
            $this->assertSame(
                $beforeReservation,
                (array) $reservationQuery->sole()
            );

            $this->assertSame(
                $beforeAuthorization,
                (array) $authorizationQuery->sole()
            );

            $this->assertSame(
                $beforeSource,
                (array) $sourceQuery->sole()
            );

            $this->assertSame(0, $replacementQuery->count());

            $this->assertSame(
                $ledgerCount,
                DB::table($paymentTable)
                    ->where('organization_id', $organizationId)
                    ->count()
            );

            $this->assertSame(
                $eventCount,
                DB::table($eventTable)
                    ->where('organization_id', $organizationId)
                    ->count()
            );

            $files = $disk->allFiles();
            sort($files);

            $this->assertSame($beforeFiles, $files);

            $this->assertSame(
                $originalHash,
                hash('sha256', $disk->get($source->proof_path))
            );

            $this->assertSame(0, DB::transactionLevel());
        };

        // Wrong amount must not consume the reservation.
        $send([
            'amount_minor' => (int) $reservation->amount_minor + 1,
        ])->assertStatus(422);

        $assertUnchanged();

        // Unknown reservation must not bypass ordinary protection.
        $send([
            'reservation_id' => PHP_INT_MAX,
        ])->assertStatus(422);

        $assertUnchanged();

        // Reserved submission is unavailable when integration is off.
        config([
            'academy-modules.settlement_integration_enabled' => false,
        ]);

        $send()->assertForbidden();

        $assertUnchanged();

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        // Inject a failure at reservation closure, after the
        // replacement proof and authorization consumption.
        $armed = true;
        $injected = false;
        $failedPath = null;

        AcademyOutgoingRetryTransferReservation::updating(
            function ($record) use (
                &$armed,
                &$injected,
                &$failedPath,
                $reservationId,
                $authorizationQuery,
                $replacementQuery,
                $disk
            ): void {
                if (
                    ! $armed
                    || (int) $record->id !== $reservationId
                    || $record->status !== 'proof_submitted'
                ) {
                    return;
                }

                $this->assertNotNull(
                    $authorizationQuery->value('consumed_at_utc')
                );

                $replacement = $replacementQuery->sole();

                $failedPath = $replacement->proof_path;

                $this->assertTrue($disk->exists($failedPath));

                $injected = true;

                throw new \RuntimeException(
                    'Reserved submission atomic failure.'
                );
            }
        );

        $this->withoutExceptionHandling();

        try {
            $send();

            $this->fail('Expected reserved submission failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'Reserved submission atomic failure.',
                $exception->getMessage()
            );
        } finally {
            $armed = false;
            $this->withExceptionHandling();
        }

        $this->assertTrue($injected);
        $this->assertNotNull($failedPath);

        $disk->assertMissing($failedPath);

        $assertUnchanged();

        // Retry uploading evidence without another transfer.
        $response = $send()->assertCreated();

        $replacementId = (int) $response->json('id');

        $this->assertGreaterThan(0, $replacementId);

        $replacement = $replacementQuery->sole();

        $this->assertSame(
            $replacementId,
            (int) $replacement->id
        );

        $this->assertSame('pending', $replacement->status);

        $this->assertSame(
            (int) $reservation->amount_minor,
            (int) $replacement->amount_minor
        );

        $this->assertSame(
            $payerId,
            (int) $replacement->payer_user_id
        );

        $this->assertSame(
            $recipientId,
            (int) $replacement->recipient_user_id
        );

        $this->assertSame(
            $bankId,
            (int) $replacement->receiving_bank_account_id
        );

        $closed = $reservationQuery->sole();
        $consumed = $authorizationQuery->sole();

        $this->assertSame('proof_submitted', $closed->status);

        $this->assertSame(
            $payerId,
            (int) $closed->closed_by
        );

        $this->assertNotNull($closed->closed_at_utc);

        $this->assertSame(
            $beforeReservation['bank_snapshot'],
            $closed->bank_snapshot
        );

        $this->assertNotNull($consumed->consumed_at_utc);

        $this->assertSame(
            $replacementId,
            (int) $consumed->replacement_submission_id
        );

        $model = AcademyOutgoingSubmission::query()
            ->where('organization_id', $organizationId)
            ->findOrFail($replacementId);

        foreach (['bank_name', 'account_holder', 'account_number'] as $key) {
            $this->assertSame(
                $snapshot[$key],
                $model->bank_account_snapshot[$key]
            );
        }

        $disk->assertExists($replacement->proof_path);

        $this->assertSame(
            $replacement->proof_sha256,
            hash('sha256', $disk->get($replacement->proof_path))
        );

        $this->assertSame(
            $beforeSource,
            (array) $sourceQuery->sole()
        );

        $this->assertSame(
            $originalHash,
            hash('sha256', $disk->get($source->proof_path))
        );

        $this->assertSame(
            $ledgerCount,
            DB::table($paymentTable)
                ->where('organization_id', $organizationId)
                ->count()
        );

        $this->assertGreaterThan(
            $eventCount,
            DB::table($eventTable)
                ->where('organization_id', $organizationId)
                ->count()
        );

        $this->assertSame(1, $replacementQuery->count());
        $this->assertSame(0, DB::transactionLevel());

        // Replay must not create another proof or ledger entry.
        $filesAfterSuccess = $disk->allFiles();
        sort($filesAfterSuccess);

        $replay = $send();

        $this->assertContains(
            $replay->getStatusCode(),
            [403, 409, 422]
        );

        $this->assertSame(1, $replacementQuery->count());

        $this->assertSame(
            (array) $closed,
            (array) $reservationQuery->sole()
        );

        $this->assertSame(
            (array) $consumed,
            (array) $authorizationQuery->sole()
        );

        $filesAfterReplay = $disk->allFiles();
        sort($filesAfterReplay);

        $this->assertSame(
            $filesAfterSuccess,
            $filesAfterReplay
        );

        $this->assertSame(
            $ledgerCount,
            DB::table($paymentTable)
                ->where('organization_id', $organizationId)
                ->count()
        );

        $this->assertSame(0, DB::transactionLevel());

    }

    public function test_reserved_historical_outgoing_expired(): void
    {
        $f = $this->outgoingRetryAuthorizationFixture();
        $this->loginAs($f['coach'], 'coach');

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $this->outgoingRetryAuthorizationPayload($f)
        )->assertOk();

        $authorizationId = (int) $response->json('authorization_id');

        $authorization = DB::table(
            'academy_outgoing_retry_authorizations'
        )->where('id', $authorizationId)->first();

        $this->assertNotNull($authorization);

        $organizationId = (int) $authorization->organization_id;
        $submissionId = (int) $authorization->submission_id;
        $payerId = (int) $authorization->payer_user_id;
        $recipientId = (int) $authorization->recipient_user_id;
        $amount = (int) $authorization->maximum_minor;

        $bankId = (int) DB::table(
            'receiving_bank_accounts'
        )->where('organization_id', $organizationId)
            ->where('recipient_user_id', $recipientId)
            ->where('is_active', true)
            ->value('id');

        $this->assertGreaterThan(0, $bankId);

        $service = app(
            AcademyRetryTransferReservationLifecycle::class
        );

        $reserve = fn () => DB::transaction(
            fn () => $service->reserveLocked(
                'outgoing',
                $organizationId,
                $submissionId,
                $payerId,
                $recipientId,
                $bankId,
                $authorization->currency,
                $amount,
                $amount
            )
        );

        $reservation = $reserve();

        $this->assertSame(0, DB::transactionLevel());

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $submissionTable = 'academy_outgoing_submissions';
        $reservationTable = 'academy_outgoing_retry_reservations';
        $authorizationTable = 'academy_outgoing_retry_authorizations';
        $paymentTable = 'academy_outgoing_payments';
        $eventTable = 'academy_outgoing_receipt_events';

        $reservationId = (int) $reservation->id;

        $sourceQuery = DB::table($submissionTable)
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId);

        $source = $sourceQuery->sole();

        $this->assertSame('disputed', $source->status);
        $this->assertSame('not_received', $source->issue_code);
        $this->assertSame(0, (int) $source->actual_received_minor);

        $reservationQuery = DB::table($reservationTable)
            ->where('organization_id', $organizationId)
            ->where('id', $reservationId);

        $authorizationQuery = DB::table($authorizationTable)
            ->where('organization_id', $organizationId)
            ->where('id', $reservation->authorization_id);

        $replacementQuery = DB::table($submissionTable)
            ->where('organization_id', $organizationId)
            ->where('previous_submission_id', $submissionId);

        $disk = Storage::disk('local');

        $this->assertTrue($disk->exists($source->proof_path));

        $originalHash = hash(
            'sha256',
            $disk->get($source->proof_path)
        );

        $beforeFiles = $disk->allFiles();
        sort($beforeFiles);

        $beforeSource = (array) $sourceQuery->sole();
        $beforeReservation = (array) $reservationQuery->sole();
        $beforeAuthorization = (array) $authorizationQuery->sole();

        $ledgerCount = DB::table($paymentTable)
            ->where('organization_id', $organizationId)
            ->count();

        $eventCount = DB::table($eventTable)
            ->where('organization_id', $organizationId)
            ->count();

        $this->assertSame(0, $replacementQuery->count());

        $snapshot = json_decode(
            Crypt::decryptString(
                $reservation->bank_snapshot
            ),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        // Test-only endpoint: production routes remain unchanged.
        Route::middleware(['web', 'auth'])
            ->post(
                '/__tests/reserved-outgoing-submit',
                function (Request $request) {
                    $id = app(
                        AcademyOutgoingPaymentService::class
                    )->submit(
                        $request,
                        (int) $request->input('organization_id'),
                        (int) $request->input('obligation_id'),
                        (int) $request->input('bank_id'),
                        (int) $request->input('amount_minor'),
                        $request->input('transferred_on'),
                        $request->input('reference'),
                        $request->file('proof'),
                        $request->input('password'),
                        (int) $request->input('previous_submission_id'),
                        (int) $request->input('reservation_id')
                    );

                    return response()->json(['id' => $id], 201);
                }
            );

        $payer = User::query()
            ->findOrFail($payerId);

        $this->loginAs($payer, 'owner');

        $send = function (
            array $overrides = []
        ) use (
            $organizationId,
            $source,
            $reservation,
            $reservationId,
            $submissionId,
            $bankId
        ) {
            return $this->post(
                '/__tests/reserved-outgoing-submit',
                array_merge([
                    'organization_id' => $organizationId,
                    'obligation_id' => $source->obligation_id,
                    'bank_id' => $bankId,
                    'password' => 'OutgoingTestPassword123!',
                    'previous_submission_id' => $submissionId,
                    'reservation_id' => $reservationId,
                    'amount_minor' => (int) $reservation->amount_minor,
                    'transferred_on' => Carbon::parse($source->transferred_on)->format('Y-m-d'),
                    'reference' => 'RESERVED-'.Str::random(20),
                    'proof' => UploadedFile::fake()
                        ->image('reserved-transfer.png'),
                ], $overrides),
                ['Accept' => 'application/json']
            );
        };

        $reservedAt = CarbonImmutable::parse(
            $reservation->reserved_at_utc,
            'UTC'
        );

        $deadline = CarbonImmutable::parse(
            $reservation->transfer_deadline_at_utc,
            'UTC'
        );

        $this->assertTrue($deadline->greaterThan($reservedAt));

        $transferDate = $reservedAt
            ->setTimezone(config('app.timezone', 'UTC'))
            ->format('Y-m-d');

        $this->assertSame(
            'reserved',
            $reservationQuery->value('status')
        );

        $this->assertNull(
            $authorizationQuery->value('consumed_at_utc')
        );

        $this->assertSame(0, $replacementQuery->count());

        // The transfer was made during the reservation
        // period. Only the proof upload is late.
        $this->travelTo($deadline->addHours(24));

        $this->assertTrue(
            CarbonImmutable::now('UTC')
                ->greaterThan($deadline)
        );

        $this->assertTrue(
            CarbonImmutable::now('UTC')->greaterThan(
                CarbonImmutable::parse(
                    $authorizationQuery->value('expires_at_utc'),
                    'UTC'
                )
            )
        );

        $this->withoutExceptionHandling();

        try {
            $response = $send([
                'transferred_on' => $transferDate,
            ]);
        } catch (\Throwable $exception) {
            fwrite(
                STDERR,
                "\nHISTORICAL ACCEPTANCE BLOCKER\n"
                .get_class($exception)."\n"
                .$exception->getMessage()."\n"
                .$exception->getFile()
                .':'.$exception->getLine()."\n"
            );

            if ($exception instanceof HttpExceptionInterface
            ) {
                fwrite(
                    STDERR,
                    'HTTP status: '
                    .$exception->getStatusCode()."\n"
                );
            }

            throw $exception;
        } finally {
            $this->withExceptionHandling();
        }

        $response->assertCreated();

        $replacementId = (int) $response->json('id');

        $this->assertGreaterThan(0, $replacementId);
        $this->assertSame(1, $replacementQuery->count());

        $replacement = $replacementQuery->sole();

        $this->assertSame(
            $replacementId,
            (int) $replacement->id
        );

        $this->assertSame('pending', $replacement->status);

        $this->assertSame(
            (int) $reservation->amount_minor,
            (int) $replacement->amount_minor
        );

        $this->assertSame(
            $bankId,
            (int) $replacement->receiving_bank_account_id
        );

        $this->assertSame(
            $transferDate,
            Carbon::parse(
                $replacement->transferred_on
            )->format('Y-m-d')
        );

        $closed = $reservationQuery->sole();

        $this->assertSame('proof_submitted', $closed->status);

        $this->assertSame(
            $payerId,
            (int) $closed->closed_by
        );

        $this->assertNotNull($closed->closed_at_utc);

        $this->assertSame(
            $beforeReservation['bank_snapshot'],
            $closed->bank_snapshot
        );

        $consumed = $authorizationQuery->sole();

        $this->assertNotNull($consumed->consumed_at_utc);

        $this->assertSame(
            $replacementId,
            (int) $consumed->replacement_submission_id
        );

        $model = AcademyOutgoingSubmission::query()
            ->where('organization_id', $organizationId)
            ->findOrFail($replacementId);

        foreach (['bank_name', 'account_holder', 'account_number'] as $key) {
            $this->assertSame(
                $snapshot[$key],
                $model->bank_account_snapshot[$key]
            );
        }

        $disk->assertExists($replacement->proof_path);

        $this->assertSame(
            $replacement->proof_sha256,
            hash('sha256', $disk->get($replacement->proof_path))
        );

        $this->assertSame(
            $beforeSource,
            (array) $sourceQuery->sole()
        );

        $this->assertSame(
            $originalHash,
            hash('sha256', $disk->get($source->proof_path))
        );

        $this->assertSame(
            $ledgerCount,
            DB::table($paymentTable)
                ->where('organization_id', $organizationId)
                ->count()
        );

        $this->assertGreaterThan(
            $eventCount,
            DB::table($eventTable)
                ->where('organization_id', $organizationId)
                ->count()
        );

        $this->assertSame(0, DB::transactionLevel());

        $this->assertTrue(
            CarbonImmutable::parse(
                $closed->closed_at_utc,
                'UTC'
            )->greaterThan($deadline)
        );

        $this->travelBack();

    }

    public function test_reserved_historical_outgoing_inactive_bank(): void
    {
        $f = $this->outgoingRetryAuthorizationFixture();
        $this->loginAs($f['coach'], 'coach');

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $this->outgoingRetryAuthorizationPayload($f)
        )->assertOk();

        $authorizationId = (int) $response->json('authorization_id');

        $authorization = DB::table(
            'academy_outgoing_retry_authorizations'
        )->where('id', $authorizationId)->first();

        $this->assertNotNull($authorization);

        $organizationId = (int) $authorization->organization_id;
        $submissionId = (int) $authorization->submission_id;
        $payerId = (int) $authorization->payer_user_id;
        $recipientId = (int) $authorization->recipient_user_id;
        $amount = (int) $authorization->maximum_minor;

        $bankId = (int) DB::table(
            'receiving_bank_accounts'
        )->where('organization_id', $organizationId)
            ->where('recipient_user_id', $recipientId)
            ->where('is_active', true)
            ->value('id');

        $this->assertGreaterThan(0, $bankId);

        $service = app(
            AcademyRetryTransferReservationLifecycle::class
        );

        $reserve = fn () => DB::transaction(
            fn () => $service->reserveLocked(
                'outgoing',
                $organizationId,
                $submissionId,
                $payerId,
                $recipientId,
                $bankId,
                $authorization->currency,
                $amount,
                $amount
            )
        );

        $reservation = $reserve();

        $this->assertSame(0, DB::transactionLevel());

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $submissionTable = 'academy_outgoing_submissions';
        $reservationTable = 'academy_outgoing_retry_reservations';
        $authorizationTable = 'academy_outgoing_retry_authorizations';
        $paymentTable = 'academy_outgoing_payments';
        $eventTable = 'academy_outgoing_receipt_events';

        $reservationId = (int) $reservation->id;

        $sourceQuery = DB::table($submissionTable)
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId);

        $source = $sourceQuery->sole();

        $this->assertSame('disputed', $source->status);
        $this->assertSame('not_received', $source->issue_code);
        $this->assertSame(0, (int) $source->actual_received_minor);

        $reservationQuery = DB::table($reservationTable)
            ->where('organization_id', $organizationId)
            ->where('id', $reservationId);

        $authorizationQuery = DB::table($authorizationTable)
            ->where('organization_id', $organizationId)
            ->where('id', $reservation->authorization_id);

        $replacementQuery = DB::table($submissionTable)
            ->where('organization_id', $organizationId)
            ->where('previous_submission_id', $submissionId);

        $disk = Storage::disk('local');

        $this->assertTrue($disk->exists($source->proof_path));

        $originalHash = hash(
            'sha256',
            $disk->get($source->proof_path)
        );

        $beforeFiles = $disk->allFiles();
        sort($beforeFiles);

        $beforeSource = (array) $sourceQuery->sole();
        $beforeReservation = (array) $reservationQuery->sole();
        $beforeAuthorization = (array) $authorizationQuery->sole();

        $ledgerCount = DB::table($paymentTable)
            ->where('organization_id', $organizationId)
            ->count();

        $eventCount = DB::table($eventTable)
            ->where('organization_id', $organizationId)
            ->count();

        $this->assertSame(0, $replacementQuery->count());

        $snapshot = json_decode(
            Crypt::decryptString(
                $reservation->bank_snapshot
            ),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        // Test-only endpoint: production routes remain unchanged.
        Route::middleware(['web', 'auth'])
            ->post(
                '/__tests/reserved-outgoing-submit',
                function (Request $request) {
                    $id = app(
                        AcademyOutgoingPaymentService::class
                    )->submit(
                        $request,
                        (int) $request->input('organization_id'),
                        (int) $request->input('obligation_id'),
                        (int) $request->input('bank_id'),
                        (int) $request->input('amount_minor'),
                        $request->input('transferred_on'),
                        $request->input('reference'),
                        $request->file('proof'),
                        $request->input('password'),
                        (int) $request->input('previous_submission_id'),
                        (int) $request->input('reservation_id')
                    );

                    return response()->json(['id' => $id], 201);
                }
            );

        $payer = User::query()
            ->findOrFail($payerId);

        $this->loginAs($payer, 'owner');

        $send = function (
            array $overrides = []
        ) use (
            $organizationId,
            $source,
            $reservation,
            $reservationId,
            $submissionId,
            $bankId
        ) {
            return $this->post(
                '/__tests/reserved-outgoing-submit',
                array_merge([
                    'organization_id' => $organizationId,
                    'obligation_id' => $source->obligation_id,
                    'bank_id' => $bankId,
                    'password' => 'OutgoingTestPassword123!',
                    'previous_submission_id' => $submissionId,
                    'reservation_id' => $reservationId,
                    'amount_minor' => (int) $reservation->amount_minor,
                    'transferred_on' => Carbon::parse($source->transferred_on)->format('Y-m-d'),
                    'reference' => 'RESERVED-'.Str::random(20),
                    'proof' => UploadedFile::fake()
                        ->image('reserved-transfer.png'),
                ], $overrides),
                ['Accept' => 'application/json']
            );
        };

        $reservedAt = CarbonImmutable::parse(
            $reservation->reserved_at_utc,
            'UTC'
        );

        $deadline = CarbonImmutable::parse(
            $reservation->transfer_deadline_at_utc,
            'UTC'
        );

        $this->assertTrue($deadline->greaterThan($reservedAt));

        $transferDate = $reservedAt
            ->setTimezone(config('app.timezone', 'UTC'))
            ->format('Y-m-d');

        $this->assertSame(
            'reserved',
            $reservationQuery->value('status')
        );

        $this->assertNull(
            $authorizationQuery->value('consumed_at_utc')
        );

        $this->assertSame(0, $replacementQuery->count());

        // The account was active when the transfer
        // was reserved, but is now inactive.
        $bank = ReceivingBankAccount::query()
            ->where('organization_id', $organizationId)
            ->findOrFail($bankId);

        $this->assertTrue((bool) $bank->is_active);

        $bank->forceFill([
            'is_active' => false,
        ])->saveOrFail();

        $this->assertFalse(
            (bool) $bank->fresh()->is_active
        );

        $this->withoutExceptionHandling();

        try {
            $response = $send([
                'transferred_on' => $transferDate,
            ]);
        } catch (\Throwable $exception) {
            fwrite(
                STDERR,
                "\nHISTORICAL ACCEPTANCE BLOCKER\n"
                .get_class($exception)."\n"
                .$exception->getMessage()."\n"
                .$exception->getFile()
                .':'.$exception->getLine()."\n"
            );

            if ($exception instanceof HttpExceptionInterface
            ) {
                fwrite(
                    STDERR,
                    'HTTP status: '
                    .$exception->getStatusCode()."\n"
                );
            }

            throw $exception;
        } finally {
            $this->withExceptionHandling();
        }

        $response->assertCreated();

        $replacementId = (int) $response->json('id');

        $this->assertGreaterThan(0, $replacementId);
        $this->assertSame(1, $replacementQuery->count());

        $replacement = $replacementQuery->sole();

        $this->assertSame(
            $replacementId,
            (int) $replacement->id
        );

        $this->assertSame('pending', $replacement->status);

        $this->assertSame(
            (int) $reservation->amount_minor,
            (int) $replacement->amount_minor
        );

        $this->assertSame(
            $bankId,
            (int) $replacement->receiving_bank_account_id
        );

        $this->assertSame(
            $transferDate,
            Carbon::parse(
                $replacement->transferred_on
            )->format('Y-m-d')
        );

        $closed = $reservationQuery->sole();

        $this->assertSame('proof_submitted', $closed->status);

        $this->assertSame(
            $payerId,
            (int) $closed->closed_by
        );

        $this->assertNotNull($closed->closed_at_utc);

        $this->assertSame(
            $beforeReservation['bank_snapshot'],
            $closed->bank_snapshot
        );

        $consumed = $authorizationQuery->sole();

        $this->assertNotNull($consumed->consumed_at_utc);

        $this->assertSame(
            $replacementId,
            (int) $consumed->replacement_submission_id
        );

        $model = AcademyOutgoingSubmission::query()
            ->where('organization_id', $organizationId)
            ->findOrFail($replacementId);

        foreach (['bank_name', 'account_holder', 'account_number'] as $key) {
            $this->assertSame(
                $snapshot[$key],
                $model->bank_account_snapshot[$key]
            );
        }

        $disk->assertExists($replacement->proof_path);

        $this->assertSame(
            $replacement->proof_sha256,
            hash('sha256', $disk->get($replacement->proof_path))
        );

        $this->assertSame(
            $beforeSource,
            (array) $sourceQuery->sole()
        );

        $this->assertSame(
            $originalHash,
            hash('sha256', $disk->get($source->proof_path))
        );

        $this->assertSame(
            $ledgerCount,
            DB::table($paymentTable)
                ->where('organization_id', $organizationId)
                ->count()
        );

        $this->assertGreaterThan(
            $eventCount,
            DB::table($eventTable)
                ->where('organization_id', $organizationId)
                ->count()
        );

        $this->assertSame(0, DB::transactionLevel());

        // Uploading historical evidence must not
        // reactivate a disabled receiving account.
        $this->assertFalse(
            (bool) $bank->fresh()->is_active
        );

    }

    public function test_reserved_historical_outgoing_before_window(): void
    {
        $f = $this->outgoingRetryAuthorizationFixture();
        $this->loginAs($f['coach'], 'coach');

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $this->outgoingRetryAuthorizationPayload($f)
        )->assertOk();

        $authorizationId = (int) $response->json('authorization_id');

        $authorization = DB::table(
            'academy_outgoing_retry_authorizations'
        )->where('id', $authorizationId)->first();

        $this->assertNotNull($authorization);

        $organizationId = (int) $authorization->organization_id;
        $submissionId = (int) $authorization->submission_id;
        $payerId = (int) $authorization->payer_user_id;
        $recipientId = (int) $authorization->recipient_user_id;
        $amount = (int) $authorization->maximum_minor;

        $bankId = (int) DB::table(
            'receiving_bank_accounts'
        )->where('organization_id', $organizationId)
            ->where('recipient_user_id', $recipientId)
            ->where('is_active', true)
            ->value('id');

        $this->assertGreaterThan(0, $bankId);

        $service = app(
            AcademyRetryTransferReservationLifecycle::class
        );

        $reserve = fn () => DB::transaction(
            fn () => $service->reserveLocked(
                'outgoing',
                $organizationId,
                $submissionId,
                $payerId,
                $recipientId,
                $bankId,
                $authorization->currency,
                $amount,
                $amount
            )
        );

        $reservation = $reserve();

        $this->assertSame(0, DB::transactionLevel());

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $submissionTable = 'academy_outgoing_submissions';
        $reservationTable = 'academy_outgoing_retry_reservations';
        $authorizationTable = 'academy_outgoing_retry_authorizations';
        $paymentTable = 'academy_outgoing_payments';
        $eventTable = 'academy_outgoing_receipt_events';

        $reservationId = (int) $reservation->id;

        $sourceQuery = DB::table($submissionTable)
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId);

        $source = $sourceQuery->sole();

        $this->assertSame('disputed', $source->status);
        $this->assertSame('not_received', $source->issue_code);
        $this->assertSame(0, (int) $source->actual_received_minor);

        $reservationQuery = DB::table($reservationTable)
            ->where('organization_id', $organizationId)
            ->where('id', $reservationId);

        $authorizationQuery = DB::table($authorizationTable)
            ->where('organization_id', $organizationId)
            ->where('id', $reservation->authorization_id);

        $replacementQuery = DB::table($submissionTable)
            ->where('organization_id', $organizationId)
            ->where('previous_submission_id', $submissionId);

        $disk = Storage::disk('local');

        $this->assertTrue($disk->exists($source->proof_path));

        $originalHash = hash(
            'sha256',
            $disk->get($source->proof_path)
        );

        $beforeFiles = $disk->allFiles();
        sort($beforeFiles);

        $beforeSource = (array) $sourceQuery->sole();
        $beforeReservation = (array) $reservationQuery->sole();
        $beforeAuthorization = (array) $authorizationQuery->sole();

        $ledgerCount = DB::table($paymentTable)
            ->where('organization_id', $organizationId)
            ->count();

        $eventCount = DB::table($eventTable)
            ->where('organization_id', $organizationId)
            ->count();

        $this->assertSame(0, $replacementQuery->count());

        $snapshot = json_decode(
            Crypt::decryptString(
                $reservation->bank_snapshot
            ),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        // Test-only endpoint: production routes remain unchanged.
        Route::middleware(['web', 'auth'])
            ->post(
                '/__tests/reserved-outgoing-submit',
                function (Request $request) {
                    $id = app(
                        AcademyOutgoingPaymentService::class
                    )->submit(
                        $request,
                        (int) $request->input('organization_id'),
                        (int) $request->input('obligation_id'),
                        (int) $request->input('bank_id'),
                        (int) $request->input('amount_minor'),
                        $request->input('transferred_on'),
                        $request->input('reference'),
                        $request->file('proof'),
                        $request->input('password'),
                        (int) $request->input('previous_submission_id'),
                        (int) $request->input('reservation_id')
                    );

                    return response()->json(['id' => $id], 201);
                }
            );

        $payer = User::query()
            ->findOrFail($payerId);

        $this->loginAs($payer, 'owner');

        $send = function (
            array $overrides = []
        ) use (
            $organizationId,
            $source,
            $reservation,
            $reservationId,
            $submissionId,
            $bankId
        ) {
            return $this->post(
                '/__tests/reserved-outgoing-submit',
                array_merge([
                    'organization_id' => $organizationId,
                    'obligation_id' => $source->obligation_id,
                    'bank_id' => $bankId,
                    'password' => 'OutgoingTestPassword123!',
                    'previous_submission_id' => $submissionId,
                    'reservation_id' => $reservationId,
                    'amount_minor' => (int) $reservation->amount_minor,
                    'transferred_on' => Carbon::parse($source->transferred_on)->format('Y-m-d'),
                    'reference' => 'RESERVED-'.Str::random(20),
                    'proof' => UploadedFile::fake()
                        ->image('reserved-transfer.png'),
                ], $overrides),
                ['Accept' => 'application/json']
            );
        };

        $reservedAt = CarbonImmutable::parse(
            $reservation->reserved_at_utc,
            'UTC'
        );

        $deadline = CarbonImmutable::parse(
            $reservation->transfer_deadline_at_utc,
            'UTC'
        );

        $this->assertTrue($deadline->greaterThan($reservedAt));

        $transferDate = $reservedAt
            ->setTimezone(config('app.timezone', 'UTC'))
            ->format('Y-m-d');

        $this->assertSame(
            'reserved',
            $reservationQuery->value('status')
        );

        $this->assertNull(
            $authorizationQuery->value('consumed_at_utc')
        );

        $this->assertSame(0, $replacementQuery->count());

        // The transfer was made during the reservation
        // period. Only the proof upload is late.
        $this->travelTo($deadline->addHours(24));

        $this->assertTrue(
            CarbonImmutable::now('UTC')
                ->greaterThan($deadline)
        );

        $this->assertTrue(
            CarbonImmutable::now('UTC')->greaterThan(
                CarbonImmutable::parse(
                    $authorizationQuery->value('expires_at_utc'),
                    'UTC'
                )
            )
        );

        $academyTimezone = Organization::query()
            ->findOrFail($organizationId)
            ->timezone;

        $invalidDate = $reservedAt->setTimezone($academyTimezone)->subDay()->toDateString();

        // Ensure a late transfer is not rejected merely
        // because its date is still in the future.
        $this->travelTo($deadline->addDays(3));

        // Isolate reservation-window validation from the
        // existing obligation-issued-date protection.
        $obligationQuery = DB::table('academy_outgoing_obligations')
            ->where('organization_id', $organizationId)
            ->where('id', $source->obligation_id);

        $this->assertSame(1, $obligationQuery->count());

        $originalIssuedOn = CarbonImmutable::parse(
            $obligationQuery->value('issued_on')
        )->toDateString();

        $fixtureIssuedOn = min($originalIssuedOn, $invalidDate);

        // Test fixture only: no production date rule is changed.
        $obligationQuery->update([
            'issued_on' => $fixtureIssuedOn,
        ]);

        $effectiveIssuedOn = CarbonImmutable::parse(
            $obligationQuery->value('issued_on')
        )->toDateString();

        $this->assertTrue(
            $invalidDate >= $effectiveIssuedOn
        );

        $this->assertTrue(
            $invalidDate < $reservedAt
                ->setTimezone($academyTimezone)
                ->toDateString()
        );

        $reservationBefore = (array) $reservationQuery->sole();
        $authorizationBefore = (array) $authorizationQuery->sole();

        $filesBefore = $disk->allFiles();
        sort($filesBefore);

        $response = $send([
            'transferred_on' => $invalidDate,
        ]);

        $response->assertStatus(422);

        $this->assertStringContainsString(
            'Transfer date is outside the reserved transfer window.',
            $response->getContent()
        );

        $this->assertSame(
            $reservationBefore,
            (array) $reservationQuery->sole()
        );

        $this->assertSame(
            $authorizationBefore,
            (array) $authorizationQuery->sole()
        );

        $this->assertSame(0, $replacementQuery->count());

        $filesAfter = $disk->allFiles();
        sort($filesAfter);

        $this->assertSame($filesBefore, $filesAfter);

        $this->assertSame(
            $originalHash,
            hash('sha256', $disk->get($source->proof_path))
        );

        $this->assertSame(
            $ledgerCount,
            DB::table($paymentTable)
                ->where('organization_id', $organizationId)
                ->count()
        );

        $this->assertSame(
            $eventCount,
            DB::table($eventTable)
                ->where('organization_id', $organizationId)
                ->count()
        );

        $this->assertSame(0, DB::transactionLevel());

        $this->travelBack();
    }

    public function test_reserved_historical_outgoing_after_window(): void
    {
        $f = $this->outgoingRetryAuthorizationFixture();
        $this->loginAs($f['coach'], 'coach');

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $this->outgoingRetryAuthorizationPayload($f)
        )->assertOk();

        $authorizationId = (int) $response->json('authorization_id');

        $authorization = DB::table(
            'academy_outgoing_retry_authorizations'
        )->where('id', $authorizationId)->first();

        $this->assertNotNull($authorization);

        $organizationId = (int) $authorization->organization_id;
        $submissionId = (int) $authorization->submission_id;
        $payerId = (int) $authorization->payer_user_id;
        $recipientId = (int) $authorization->recipient_user_id;
        $amount = (int) $authorization->maximum_minor;

        $bankId = (int) DB::table(
            'receiving_bank_accounts'
        )->where('organization_id', $organizationId)
            ->where('recipient_user_id', $recipientId)
            ->where('is_active', true)
            ->value('id');

        $this->assertGreaterThan(0, $bankId);

        $service = app(
            AcademyRetryTransferReservationLifecycle::class
        );

        $reserve = fn () => DB::transaction(
            fn () => $service->reserveLocked(
                'outgoing',
                $organizationId,
                $submissionId,
                $payerId,
                $recipientId,
                $bankId,
                $authorization->currency,
                $amount,
                $amount
            )
        );

        $reservation = $reserve();

        $this->assertSame(0, DB::transactionLevel());

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $submissionTable = 'academy_outgoing_submissions';
        $reservationTable = 'academy_outgoing_retry_reservations';
        $authorizationTable = 'academy_outgoing_retry_authorizations';
        $paymentTable = 'academy_outgoing_payments';
        $eventTable = 'academy_outgoing_receipt_events';

        $reservationId = (int) $reservation->id;

        $sourceQuery = DB::table($submissionTable)
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId);

        $source = $sourceQuery->sole();

        $this->assertSame('disputed', $source->status);
        $this->assertSame('not_received', $source->issue_code);
        $this->assertSame(0, (int) $source->actual_received_minor);

        $reservationQuery = DB::table($reservationTable)
            ->where('organization_id', $organizationId)
            ->where('id', $reservationId);

        $authorizationQuery = DB::table($authorizationTable)
            ->where('organization_id', $organizationId)
            ->where('id', $reservation->authorization_id);

        $replacementQuery = DB::table($submissionTable)
            ->where('organization_id', $organizationId)
            ->where('previous_submission_id', $submissionId);

        $disk = Storage::disk('local');

        $this->assertTrue($disk->exists($source->proof_path));

        $originalHash = hash(
            'sha256',
            $disk->get($source->proof_path)
        );

        $beforeFiles = $disk->allFiles();
        sort($beforeFiles);

        $beforeSource = (array) $sourceQuery->sole();
        $beforeReservation = (array) $reservationQuery->sole();
        $beforeAuthorization = (array) $authorizationQuery->sole();

        $ledgerCount = DB::table($paymentTable)
            ->where('organization_id', $organizationId)
            ->count();

        $eventCount = DB::table($eventTable)
            ->where('organization_id', $organizationId)
            ->count();

        $this->assertSame(0, $replacementQuery->count());

        $snapshot = json_decode(
            Crypt::decryptString(
                $reservation->bank_snapshot
            ),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        // Test-only endpoint: production routes remain unchanged.
        Route::middleware(['web', 'auth'])
            ->post(
                '/__tests/reserved-outgoing-submit',
                function (Request $request) {
                    $id = app(
                        AcademyOutgoingPaymentService::class
                    )->submit(
                        $request,
                        (int) $request->input('organization_id'),
                        (int) $request->input('obligation_id'),
                        (int) $request->input('bank_id'),
                        (int) $request->input('amount_minor'),
                        $request->input('transferred_on'),
                        $request->input('reference'),
                        $request->file('proof'),
                        $request->input('password'),
                        (int) $request->input('previous_submission_id'),
                        (int) $request->input('reservation_id')
                    );

                    return response()->json(['id' => $id], 201);
                }
            );

        $payer = User::query()
            ->findOrFail($payerId);

        $this->loginAs($payer, 'owner');

        $send = function (
            array $overrides = []
        ) use (
            $organizationId,
            $source,
            $reservation,
            $reservationId,
            $submissionId,
            $bankId
        ) {
            return $this->post(
                '/__tests/reserved-outgoing-submit',
                array_merge([
                    'organization_id' => $organizationId,
                    'obligation_id' => $source->obligation_id,
                    'bank_id' => $bankId,
                    'password' => 'OutgoingTestPassword123!',
                    'previous_submission_id' => $submissionId,
                    'reservation_id' => $reservationId,
                    'amount_minor' => (int) $reservation->amount_minor,
                    'transferred_on' => Carbon::parse($source->transferred_on)->format('Y-m-d'),
                    'reference' => 'RESERVED-'.Str::random(20),
                    'proof' => UploadedFile::fake()
                        ->image('reserved-transfer.png'),
                ], $overrides),
                ['Accept' => 'application/json']
            );
        };

        $reservedAt = CarbonImmutable::parse(
            $reservation->reserved_at_utc,
            'UTC'
        );

        $deadline = CarbonImmutable::parse(
            $reservation->transfer_deadline_at_utc,
            'UTC'
        );

        $this->assertTrue($deadline->greaterThan($reservedAt));

        $transferDate = $reservedAt
            ->setTimezone(config('app.timezone', 'UTC'))
            ->format('Y-m-d');

        $this->assertSame(
            'reserved',
            $reservationQuery->value('status')
        );

        $this->assertNull(
            $authorizationQuery->value('consumed_at_utc')
        );

        $this->assertSame(0, $replacementQuery->count());

        // The transfer was made during the reservation
        // period. Only the proof upload is late.
        $this->travelTo($deadline->addHours(24));

        $this->assertTrue(
            CarbonImmutable::now('UTC')
                ->greaterThan($deadline)
        );

        $this->assertTrue(
            CarbonImmutable::now('UTC')->greaterThan(
                CarbonImmutable::parse(
                    $authorizationQuery->value('expires_at_utc'),
                    'UTC'
                )
            )
        );

        $academyTimezone = Organization::query()
            ->findOrFail($organizationId)
            ->timezone;

        $invalidDate = $deadline->setTimezone($academyTimezone)->addDay()->toDateString();

        // Ensure a late transfer is not rejected merely
        // because its date is still in the future.
        $this->travelTo($deadline->addDays(3));

        $reservationBefore = (array) $reservationQuery->sole();
        $authorizationBefore = (array) $authorizationQuery->sole();

        $filesBefore = $disk->allFiles();
        sort($filesBefore);

        $response = $send([
            'transferred_on' => $invalidDate,
        ]);

        $response->assertStatus(422);

        $this->assertStringContainsString(
            'Transfer date is outside the reserved transfer window.',
            $response->getContent()
        );

        $this->assertSame(
            $reservationBefore,
            (array) $reservationQuery->sole()
        );

        $this->assertSame(
            $authorizationBefore,
            (array) $authorizationQuery->sole()
        );

        $this->assertSame(0, $replacementQuery->count());

        $filesAfter = $disk->allFiles();
        sort($filesAfter);

        $this->assertSame($filesBefore, $filesAfter);

        $this->assertSame(
            $originalHash,
            hash('sha256', $disk->get($source->proof_path))
        );

        $this->assertSame(
            $ledgerCount,
            DB::table($paymentTable)
                ->where('organization_id', $organizationId)
                ->count()
        );

        $this->assertSame(
            $eventCount,
            DB::table($eventTable)
                ->where('organization_id', $organizationId)
                ->count()
        );

        $this->assertSame(0, DB::transactionLevel());

        $this->travelBack();
    }

    public function test_reserved_historical_outgoing_changed_bank(): void
    {
        $f = $this->outgoingRetryAuthorizationFixture();
        $this->loginAs($f['coach'], 'coach');

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $this->outgoingRetryAuthorizationPayload($f)
        )->assertOk();

        $authorizationId = (int) $response->json('authorization_id');

        $authorization = DB::table(
            'academy_outgoing_retry_authorizations'
        )->where('id', $authorizationId)->first();

        $this->assertNotNull($authorization);

        $organizationId = (int) $authorization->organization_id;
        $submissionId = (int) $authorization->submission_id;
        $payerId = (int) $authorization->payer_user_id;
        $recipientId = (int) $authorization->recipient_user_id;
        $amount = (int) $authorization->maximum_minor;

        $bankId = (int) DB::table(
            'receiving_bank_accounts'
        )->where('organization_id', $organizationId)
            ->where('recipient_user_id', $recipientId)
            ->where('is_active', true)
            ->value('id');

        $this->assertGreaterThan(0, $bankId);

        $service = app(
            AcademyRetryTransferReservationLifecycle::class
        );

        $reserve = fn () => DB::transaction(
            fn () => $service->reserveLocked(
                'outgoing',
                $organizationId,
                $submissionId,
                $payerId,
                $recipientId,
                $bankId,
                $authorization->currency,
                $amount,
                $amount
            )
        );

        $reservation = $reserve();

        $this->assertSame(0, DB::transactionLevel());

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $submissionTable = 'academy_outgoing_submissions';
        $reservationTable = 'academy_outgoing_retry_reservations';
        $authorizationTable = 'academy_outgoing_retry_authorizations';
        $paymentTable = 'academy_outgoing_payments';
        $eventTable = 'academy_outgoing_receipt_events';

        $reservationId = (int) $reservation->id;

        $sourceQuery = DB::table($submissionTable)
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId);

        $source = $sourceQuery->sole();

        $this->assertSame('disputed', $source->status);
        $this->assertSame('not_received', $source->issue_code);
        $this->assertSame(0, (int) $source->actual_received_minor);

        $reservationQuery = DB::table($reservationTable)
            ->where('organization_id', $organizationId)
            ->where('id', $reservationId);

        $authorizationQuery = DB::table($authorizationTable)
            ->where('organization_id', $organizationId)
            ->where('id', $reservation->authorization_id);

        $replacementQuery = DB::table($submissionTable)
            ->where('organization_id', $organizationId)
            ->where('previous_submission_id', $submissionId);

        $disk = Storage::disk('local');

        $this->assertTrue($disk->exists($source->proof_path));

        $originalHash = hash(
            'sha256',
            $disk->get($source->proof_path)
        );

        $beforeFiles = $disk->allFiles();
        sort($beforeFiles);

        $beforeSource = (array) $sourceQuery->sole();
        $beforeReservation = (array) $reservationQuery->sole();
        $beforeAuthorization = (array) $authorizationQuery->sole();

        $ledgerCount = DB::table($paymentTable)
            ->where('organization_id', $organizationId)
            ->count();

        $eventCount = DB::table($eventTable)
            ->where('organization_id', $organizationId)
            ->count();

        $this->assertSame(0, $replacementQuery->count());

        $snapshot = json_decode(
            Crypt::decryptString(
                $reservation->bank_snapshot
            ),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        // Test-only endpoint: production routes remain unchanged.
        Route::middleware(['web', 'auth'])
            ->post(
                '/__tests/reserved-outgoing-submit',
                function (Request $request) {
                    $id = app(
                        AcademyOutgoingPaymentService::class
                    )->submit(
                        $request,
                        (int) $request->input('organization_id'),
                        (int) $request->input('obligation_id'),
                        (int) $request->input('bank_id'),
                        (int) $request->input('amount_minor'),
                        $request->input('transferred_on'),
                        $request->input('reference'),
                        $request->file('proof'),
                        $request->input('password'),
                        (int) $request->input('previous_submission_id'),
                        (int) $request->input('reservation_id')
                    );

                    return response()->json(['id' => $id], 201);
                }
            );

        $payer = User::query()
            ->findOrFail($payerId);

        $this->loginAs($payer, 'owner');

        $send = function (
            array $overrides = []
        ) use (
            $organizationId,
            $source,
            $reservation,
            $reservationId,
            $submissionId,
            $bankId
        ) {
            return $this->post(
                '/__tests/reserved-outgoing-submit',
                array_merge([
                    'organization_id' => $organizationId,
                    'obligation_id' => $source->obligation_id,
                    'bank_id' => $bankId,
                    'password' => 'OutgoingTestPassword123!',
                    'previous_submission_id' => $submissionId,
                    'reservation_id' => $reservationId,
                    'amount_minor' => (int) $reservation->amount_minor,
                    'transferred_on' => Carbon::parse($source->transferred_on)->format('Y-m-d'),
                    'reference' => 'RESERVED-'.Str::random(20),
                    'proof' => UploadedFile::fake()
                        ->image('reserved-transfer.png'),
                ], $overrides),
                ['Accept' => 'application/json']
            );
        };

        $reservedAt = CarbonImmutable::parse(
            $reservation->reserved_at_utc,
            'UTC'
        );

        $deadline = CarbonImmutable::parse(
            $reservation->transfer_deadline_at_utc,
            'UTC'
        );

        $this->assertTrue($deadline->greaterThan($reservedAt));

        $transferDate = $reservedAt
            ->setTimezone(config('app.timezone', 'UTC'))
            ->format('Y-m-d');

        $this->assertSame(
            'reserved',
            $reservationQuery->value('status')
        );

        $this->assertNull(
            $authorizationQuery->value('consumed_at_utc')
        );

        $this->assertSame(0, $replacementQuery->count());

        // The account was active when the transfer
        // was reserved, but is now inactive.
        $bank = ReceivingBankAccount::query()
            ->where('organization_id', $organizationId)
            ->findOrFail($bankId);

        $this->assertTrue((bool) $bank->is_active);

        $bank->forceFill([
            'is_active' => false,
        ])->saveOrFail();

        $this->assertFalse(
            (bool) $bank->fresh()->is_active
        );

        $bank->forceFill([
            'bank_name' => 'Changed Test Bank',
            'account_holder' => 'Changed Test Holder',
            'account_number' => '987654321098',
            'account_last_four' => '1098',
        ])->saveOrFail();

        $changedBank = $bank->fresh();

        $this->assertSame(
            'Changed Test Bank',
            $changedBank->bank_name
        );

        $this->assertSame(
            'Changed Test Holder',
            $changedBank->account_holder
        );

        $this->assertSame(
            '987654321098',
            $changedBank->account_number
        );

        $this->assertSame(
            '1098',
            $changedBank->account_last_four
        );

        $this->assertFalse(
            (bool) $changedBank->is_active
        );

        foreach (
            ['bank_name', 'account_holder', 'account_number'] as $key
        ) {
            $this->assertNotSame(
                $snapshot[$key],
                $changedBank->{$key}
            );
        }

        $rawBank = DB::table('receiving_bank_accounts')
            ->where('organization_id', $organizationId)
            ->where('id', $bankId)
            ->sole();

        $this->assertNotSame(
            $changedBank->account_number,
            $rawBank->account_number
        );

        $this->assertNotSame(
            $changedBank->account_holder,
            $rawBank->account_holder
        );

        $this->withoutExceptionHandling();

        try {
            $response = $send([
                'transferred_on' => $transferDate,
            ]);
        } catch (\Throwable $exception) {
            fwrite(
                STDERR,
                "\nHISTORICAL ACCEPTANCE BLOCKER\n"
                .get_class($exception)."\n"
                .$exception->getMessage()."\n"
                .$exception->getFile()
                .':'.$exception->getLine()."\n"
            );

            if ($exception instanceof HttpExceptionInterface
            ) {
                fwrite(
                    STDERR,
                    'HTTP status: '
                    .$exception->getStatusCode()."\n"
                );
            }

            throw $exception;
        } finally {
            $this->withExceptionHandling();
        }

        $response->assertCreated();

        $replacementId = (int) $response->json('id');

        $this->assertGreaterThan(0, $replacementId);
        $this->assertSame(1, $replacementQuery->count());

        $replacement = $replacementQuery->sole();

        $this->assertSame(
            $replacementId,
            (int) $replacement->id
        );

        $this->assertSame('pending', $replacement->status);

        $this->assertSame(
            (int) $reservation->amount_minor,
            (int) $replacement->amount_minor
        );

        $this->assertSame(
            $bankId,
            (int) $replacement->receiving_bank_account_id
        );

        $this->assertSame(
            $transferDate,
            Carbon::parse(
                $replacement->transferred_on
            )->format('Y-m-d')
        );

        $closed = $reservationQuery->sole();

        $this->assertSame('proof_submitted', $closed->status);

        $this->assertSame(
            $payerId,
            (int) $closed->closed_by
        );

        $this->assertNotNull($closed->closed_at_utc);

        $this->assertSame(
            $beforeReservation['bank_snapshot'],
            $closed->bank_snapshot
        );

        $consumed = $authorizationQuery->sole();

        $this->assertNotNull($consumed->consumed_at_utc);

        $this->assertSame(
            $replacementId,
            (int) $consumed->replacement_submission_id
        );

        $model = AcademyOutgoingSubmission::query()
            ->where('organization_id', $organizationId)
            ->findOrFail($replacementId);

        foreach (['bank_name', 'account_holder', 'account_number'] as $key) {
            $this->assertSame(
                $snapshot[$key],
                $model->bank_account_snapshot[$key]
            );
        }

        $disk->assertExists($replacement->proof_path);

        $this->assertSame(
            $replacement->proof_sha256,
            hash('sha256', $disk->get($replacement->proof_path))
        );

        $this->assertSame(
            $beforeSource,
            (array) $sourceQuery->sole()
        );

        $this->assertSame(
            $originalHash,
            hash('sha256', $disk->get($source->proof_path))
        );

        $this->assertSame(
            $ledgerCount,
            DB::table($paymentTable)
                ->where('organization_id', $organizationId)
                ->count()
        );

        $this->assertGreaterThan(
            $eventCount,
            DB::table($eventTable)
                ->where('organization_id', $organizationId)
                ->count()
        );

        $this->assertSame(0, DB::transactionLevel());

        // Uploading historical evidence must not
        // reactivate a disabled receiving account.
        $this->assertFalse(
            (bool) $bank->fresh()->is_active
        );

    }

    public function test_reserved_historical_outgoing_lifecycle_date(): void
    {
        $f = $this->outgoingRetryAuthorizationFixture();
        $this->loginAs($f['coach'], 'coach');

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $this->outgoingRetryAuthorizationPayload($f)
        )->assertOk();

        $authorizationId = (int) $response->json('authorization_id');

        $authorization = DB::table(
            'academy_outgoing_retry_authorizations'
        )->where('id', $authorizationId)->first();

        $this->assertNotNull($authorization);

        $organizationId = (int) $authorization->organization_id;
        $submissionId = (int) $authorization->submission_id;
        $payerId = (int) $authorization->payer_user_id;
        $recipientId = (int) $authorization->recipient_user_id;
        $amount = (int) $authorization->maximum_minor;

        $bankId = (int) DB::table(
            'receiving_bank_accounts'
        )->where('organization_id', $organizationId)
            ->where('recipient_user_id', $recipientId)
            ->where('is_active', true)
            ->value('id');

        $this->assertGreaterThan(0, $bankId);

        $service = app(
            AcademyRetryTransferReservationLifecycle::class
        );

        $reserve = fn () => DB::transaction(
            fn () => $service->reserveLocked(
                'outgoing',
                $organizationId,
                $submissionId,
                $payerId,
                $recipientId,
                $bankId,
                $authorization->currency,
                $amount,
                $amount
            )
        );

        $reservation = $reserve();

        $this->assertSame(0, DB::transactionLevel());

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $submissionTable = 'academy_outgoing_submissions';
        $reservationTable = 'academy_outgoing_retry_reservations';
        $authorizationTable = 'academy_outgoing_retry_authorizations';
        $paymentTable = 'academy_outgoing_payments';
        $eventTable = 'academy_outgoing_receipt_events';

        $reservationId = (int) $reservation->id;

        $sourceQuery = DB::table($submissionTable)
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId);

        $source = $sourceQuery->sole();

        $this->assertSame('disputed', $source->status);
        $this->assertSame('not_received', $source->issue_code);
        $this->assertSame(0, (int) $source->actual_received_minor);

        $reservationQuery = DB::table($reservationTable)
            ->where('organization_id', $organizationId)
            ->where('id', $reservationId);

        $authorizationQuery = DB::table($authorizationTable)
            ->where('organization_id', $organizationId)
            ->where('id', $reservation->authorization_id);

        $replacementQuery = DB::table($submissionTable)
            ->where('organization_id', $organizationId)
            ->where('previous_submission_id', $submissionId);

        $disk = Storage::disk('local');

        $this->assertTrue($disk->exists($source->proof_path));

        $originalHash = hash(
            'sha256',
            $disk->get($source->proof_path)
        );

        $beforeFiles = $disk->allFiles();
        sort($beforeFiles);

        $beforeSource = (array) $sourceQuery->sole();
        $beforeReservation = (array) $reservationQuery->sole();
        $beforeAuthorization = (array) $authorizationQuery->sole();

        $ledgerCount = DB::table($paymentTable)
            ->where('organization_id', $organizationId)
            ->count();

        $eventCount = DB::table($eventTable)
            ->where('organization_id', $organizationId)
            ->count();

        $this->assertSame(0, $replacementQuery->count());

        $snapshot = json_decode(
            Crypt::decryptString(
                $reservation->bank_snapshot
            ),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        // Test-only endpoint: production routes remain unchanged.
        Route::middleware(['web', 'auth'])
            ->post(
                '/__tests/reserved-outgoing-submit',
                function (Request $request) {
                    $id = app(
                        AcademyOutgoingPaymentService::class
                    )->submit(
                        $request,
                        (int) $request->input('organization_id'),
                        (int) $request->input('obligation_id'),
                        (int) $request->input('bank_id'),
                        (int) $request->input('amount_minor'),
                        $request->input('transferred_on'),
                        $request->input('reference'),
                        $request->file('proof'),
                        $request->input('password'),
                        (int) $request->input('previous_submission_id'),
                        (int) $request->input('reservation_id')
                    );

                    return response()->json(['id' => $id], 201);
                }
            );

        $payer = User::query()
            ->findOrFail($payerId);

        $this->loginAs($payer, 'owner');

        $send = function (
            array $overrides = []
        ) use (
            $organizationId,
            $source,
            $reservation,
            $reservationId,
            $submissionId,
            $bankId
        ) {
            return $this->post(
                '/__tests/reserved-outgoing-submit',
                array_merge([
                    'organization_id' => $organizationId,
                    'obligation_id' => $source->obligation_id,
                    'bank_id' => $bankId,
                    'password' => 'OutgoingTestPassword123!',
                    'previous_submission_id' => $submissionId,
                    'reservation_id' => $reservationId,
                    'amount_minor' => (int) $reservation->amount_minor,
                    'transferred_on' => Carbon::parse($source->transferred_on)->format('Y-m-d'),
                    'reference' => 'RESERVED-'.Str::random(20),
                    'proof' => UploadedFile::fake()
                        ->image('reserved-transfer.png'),
                ], $overrides),
                ['Accept' => 'application/json']
            );
        };

        $reservedAt = CarbonImmutable::parse(
            $reservation->reserved_at_utc,
            'UTC'
        );

        $deadline = CarbonImmutable::parse(
            $reservation->transfer_deadline_at_utc,
            'UTC'
        );

        $this->assertTrue($deadline->greaterThan($reservedAt));

        $transferDate = $reservedAt
            ->setTimezone(config('app.timezone', 'UTC'))
            ->format('Y-m-d');

        $this->assertSame(
            'reserved',
            $reservationQuery->value('status')
        );

        $this->assertNull(
            $authorizationQuery->value('consumed_at_utc')
        );

        $this->assertSame(0, $replacementQuery->count());

        // The account was active when the transfer
        // was reserved, but is now inactive.
        $bank = ReceivingBankAccount::query()
            ->where('organization_id', $organizationId)
            ->findOrFail($bankId);

        $this->assertTrue((bool) $bank->is_active);

        $bank->forceFill([
            'is_active' => false,
        ])->saveOrFail();

        $this->assertFalse(
            (bool) $bank->fresh()->is_active
        );

        $academyTimezone = Organization::query()
            ->findOrFail($organizationId)
            ->timezone;

        $invalidDate = $deadline
            ->setTimezone($academyTimezone)
            ->addDay()
            ->toDateString();

        $transferDate = $reservedAt
            ->setTimezone($academyTimezone)
            ->toDateString();

        $this->travelTo($deadline->addDays(3));

        $this->assertTrue(
            $invalidDate > $deadline
                ->setTimezone($academyTimezone)
                ->toDateString()
        );

        $injected = false;
        $armed = true;
        $failedPath = null;

        AcademyOutgoingSubmission::created(
            function ($submission) use (
                &$armed,
                &$injected,
                &$failedPath,
                $organizationId,
                $submissionId,
                $invalidDate,
                $disk
            ): void {
                if (
                    ! $armed
                    || (int) $submission->organization_id !== $organizationId
                    || (int) $submission->previous_submission_id !== $submissionId
                ) {
                    return;
                }

                $failedPath = $submission->proof_path;

                $this->assertTrue(
                    $disk->exists($failedPath)
                );

                $updated = DB::table($submission->getTable())
                    ->where('organization_id', $organizationId)
                    ->where('id', $submission->id)
                    ->update([
                        'transferred_on' => $invalidDate,
                    ]);

                $this->assertSame(1, $updated);

                $injected = true;
            }
        );

        try {
            $response = $send([
                'transferred_on' => $transferDate,
            ]);

            $response->assertStatus(422);

            $this->assertStringContainsString(
                'Lifecycle transfer date is outside the reserved transfer window.',
                $response->getContent()
            );
        } finally {
            $armed = false;
        }

        $this->assertTrue($injected);

        $this->assertNotNull($failedPath);

        $disk->assertMissing($failedPath);

        $this->assertSame(
            $beforeReservation,
            (array) $reservationQuery->sole()
        );

        $this->assertSame(
            $beforeAuthorization,
            (array) $authorizationQuery->sole()
        );

        $this->assertSame(
            $beforeSource,
            (array) $sourceQuery->sole()
        );

        $this->assertSame(0, $replacementQuery->count());

        $filesAfter = $disk->allFiles();
        sort($filesAfter);

        $this->assertSame($beforeFiles, $filesAfter);

        $this->assertSame(
            $originalHash,
            hash('sha256', $disk->get($source->proof_path))
        );

        $this->assertSame(
            $ledgerCount,
            DB::table($paymentTable)
                ->where('organization_id', $organizationId)
                ->count()
        );

        $this->assertSame(
            $eventCount,
            DB::table($eventTable)
                ->where('organization_id', $organizationId)
                ->count()
        );

        $this->assertSame(0, DB::transactionLevel());

        $response = $send([
            'transferred_on' => $transferDate,
        ])->assertCreated();

        $replacementId = (int) $response->json('id');

        $this->assertGreaterThan(0, $replacementId);

        $this->assertSame(
            'proof_submitted',
            $reservationQuery->value('status')
        );

        $this->assertSame(
            $beforeReservation['bank_snapshot'],
            $reservationQuery->value('bank_snapshot')
        );

        $this->assertNotNull(
            $authorizationQuery->value('consumed_at_utc')
        );

        $this->assertSame(
            $replacementId,
            (int) $authorizationQuery
                ->value('replacement_submission_id')
        );

        $this->assertSame(1, $replacementQuery->count());

        $replacement = $replacementQuery->sole();

        $this->assertSame('pending', $replacement->status);

        $this->assertSame(
            $transferDate,
            CarbonImmutable::parse(
                $replacement->transferred_on
            )->toDateString()
        );

        $disk->assertExists($replacement->proof_path);

        $this->assertSame(
            $replacement->proof_sha256,
            hash(
                'sha256',
                $disk->get($replacement->proof_path)
            )
        );

        $this->assertSame(
            $ledgerCount,
            DB::table($paymentTable)
                ->where('organization_id', $organizationId)
                ->count()
        );

        $this->assertFalse(
            (bool) $bank->fresh()->is_active
        );

        $this->assertSame(0, DB::transactionLevel());

        $this->travelBack();
    }

    private function outgoingSettlementSidebarLinks(
        string $html
    ): array {
        $previous = libxml_use_internal_errors(true);

        try {
            $document = new \DOMDocument;

            $this->assertTrue(
                $document->loadHTML(
                    $html,
                    LIBXML_NONET
                )
            );

            $xpath = new \DOMXPath($document);

            $nodes = $xpath->query(
                '//nav[@data-ui="grouped-sidebar"]'
                .'//a[span[@data-en="Outgoing Settlement"]]'
            );

            $this->assertNotFalse($nodes);

            $links = [];

            foreach ($nodes as $node) {
                $links[] = [
                    'href' => $node->getAttribute('href'),
                    'current' => $node->getAttribute('aria-current'),
                ];
            }

            return $links;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    public function test_outgoing_settlement_sidebar_actual_participants(): void
    {
        $fixture = $this->paymentFixture();

        $submissionId = $this->productionPending($fixture);

        $this->configureFinancialLifecycleModules(
            ['coaching'],
            (int) $fixture['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $organizationId = (int) $this->academy->id;

        $this->assertSame(
            AcademySettlementAccessPolicy::SETTLEMENT_ONLY,
            app(AcademySettlementAccessPolicy::class)->mode(
                $organizationId,
                'finance'
            )
        );

        $workspace = route('academy.operations.outgoing.index');

        foreach (['owner', 'coach'] as $role) {
            $this->loginAs($fixture[$role], $role);

            $page = $this->get($workspace)->assertOk();

            $links = $this->outgoingSettlementSidebarLinks(
                $page->getContent()
            );

            $this->assertSame([
                [
                    'href' => $workspace,
                    'current' => 'page',
                ],
            ], $links);
        }

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $submissionId,
                'organization_id' => $organizationId,
                'status' => 'pending',
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );

        $this->assertFalse(
            app(AcademyModuleRuntime::class)
                ->enabled($organizationId, 'finance')
        );

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_outgoing_settlement_sidebar_no_history(): void
    {
        $fixture = $this->paymentFixture();

        $this->configureFinancialLifecycleModules(
            ['coaching'],
            (int) $fixture['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $organizationId = (int) $this->academy->id;

        $this->assertSame(
            AcademySettlementAccessPolicy::SETTLEMENT_ONLY,
            app(AcademySettlementAccessPolicy::class)->mode(
                $organizationId,
                'finance'
            )
        );

        $this->assertDatabaseCount(
            'academy_outgoing_submissions',
            0
        );

        foreach (['owner', 'coach'] as $role) {
            $this->loginAs($fixture[$role], $role);

            $page = $this->get(
                route('academy.operations.outgoing.index')
            )->assertOk();

            $this->assertSame(
                [],
                $this->outgoingSettlementSidebarLinks(
                    $page->getContent()
                )
            );
        }

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }

    public function test_outgoing_settlement_sidebar_default_flag_denied(): void
    {
        $fixture = $this->paymentFixture();

        $this->productionPending($fixture);

        $this->configureFinancialLifecycleModules(
            ['coaching'],
            (int) $fixture['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => false,
        ]);

        foreach (['owner', 'coach'] as $role) {
            $this->loginAs($fixture[$role], $role);

            $page = $this->get(
                route('academy.coaching.index')
            )->assertOk();

            $this->assertSame(
                [],
                $this->outgoingSettlementSidebarLinks(
                    $page->getContent()
                )
            );

            $this->get(
                route('academy.operations.outgoing.index')
            )->assertForbidden();
        }

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }

    public function test_outgoing_settlement_privacy_unrelated_staff(): void
    {
        $fixture = $this->paymentFixture();
        $id = $this->productionPending($fixture);

        $otherOwner = $this->staff('owner');
        $otherAdmin = $this->staff('admin');
        $otherCoach = $this->staff('coach');

        $this->configureFinancialLifecycleModules(
            ['coaching'],
            (int) $fixture['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $org = (int) $this->academy->id;

        $this->assertSame(
            AcademySettlementAccessPolicy::SETTLEMENT_ONLY,
            app(AcademySettlementAccessPolicy::class)->mode(
                $org,
                'finance'
            )
        );

        $workspace = route('academy.operations.outgoing.index');

        $proof = route('academy.operations.outgoing.proof.download', [
            'organizationId' => $org,
            'submissionId' => $id,
        ]);

        $submission = AcademyOutgoingSubmission::findOrFail($id);

        $before = $submission->getRawOriginal();

        foreach ([
            'owner' => $otherOwner,
            'admin' => $otherAdmin,
            'coach' => $otherCoach,
        ] as $role => $actor) {
            $this->loginAs($actor, $role);

            $page = $this->get($workspace)
                ->assertOk()
                ->assertViewHas('settlementOnly', true)
                ->assertViewHas('items', function ($items) {
                    return $items->total() === 0;
                })
                ->assertDontSee($proof)
                ->assertDontSee('Management allowance');

            $this->assertSame(
                [],
                $this->outgoingSettlementSidebarLinks(
                    $page->getContent()
                )
            );

            $this->get($proof)->assertNotFound();
        }

        foreach (['owner', 'coach'] as $role) {
            $this->loginAs($fixture[$role], $role);

            $this->get($workspace)
                ->assertOk()
                ->assertViewHas('items', function ($items) {
                    return $items->total() === 1;
                })
                ->assertSee($proof);

            $this->get($proof)->assertOk();
        }

        $this->assertEquals(
            $before,
            $submission->fresh()->getRawOriginal()
        );

        $this->assertDatabaseCount('academy_outgoing_payments', 0);

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_outgoing_settlement_privacy_admin_recipient(): void
    {
        $fixture = $this->paymentFixture();

        $admin = $this->staff('admin');

        $this->loginAs($fixture['owner'], 'owner');

        $obligationId = $this->postJson(
            '/__tests/outgoing-obligation',
            $this->payload($admin)
        )->assertCreated()->json('id');

        $bank = new ReceivingBankAccount;

        $bank->forceFill([
            'organization_id' => $this->academy->id,
            'recipient_user_id' => $admin->id,
            'bank_name' => 'Admin Test Bank',
            'account_holder' => 'Test Admin',
            'account_number' => '987654321098',
            'account_last_four' => '1098',
            'created_by' => $admin->id,
            'is_active' => true,
            'is_default' => true,
        ])->save();

        $fixture['coach'] = $admin;
        $fixture['obligation_id'] = $obligationId;
        $fixture['bank_id'] = $bank->id;

        $id = $this->productionPending($fixture);

        $this->configureFinancialLifecycleModules(
            ['coaching'],
            (int) $fixture['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $org = (int) $this->academy->id;

        $this->assertSame(
            AcademySettlementAccessPolicy::SETTLEMENT_ONLY,
            app(AcademySettlementAccessPolicy::class)->mode(
                $org,
                'finance'
            )
        );

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $id,
                'recipient_user_id' => $admin->id,
                'status' => 'pending',
            ]
        );

        $workspace = route('academy.operations.outgoing.index');

        $proof = route('academy.operations.outgoing.proof.download', [
            'organizationId' => $org,
            'submissionId' => $id,
        ]);

        $this->loginAs($admin, 'admin');

        $page = $this->get($workspace)
            ->assertOk()
            ->assertViewHas('settlementOnly', true)
            ->assertViewHas('items', function ($items) {
                return $items->total() === 1;
            })
            ->assertSee($proof)
            ->assertDontSee('987654321098');

        $this->assertSame([
            [
                'href' => $workspace,
                'current' => 'page',
            ],
        ], $this->outgoingSettlementSidebarLinks(
            $page->getContent()
        ));

        $response = $this->get($proof)->assertOk();

        $this->assertSame(
            AcademyOutgoingSubmission::findOrFail($id)->proof_sha256,
            hash('sha256', $response->getContent())
        );

        $this->assertDatabaseCount('academy_outgoing_payments', 0);

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_outgoing_settlement_privacy_proof_integrity(): void
    {
        $fixture = $this->paymentFixture();

        $id = $this->productionPending($fixture);

        $this->configureFinancialLifecycleModules(
            ['coaching'],
            (int) $fixture['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $org = (int) $this->academy->id;

        $this->assertSame(
            AcademySettlementAccessPolicy::SETTLEMENT_ONLY,
            app(AcademySettlementAccessPolicy::class)->mode(
                $org,
                'finance'
            )
        );

        $submission = AcademyOutgoingSubmission::findOrFail($id);

        $disk = Storage::disk('local');
        $path = $submission->proof_path;

        $original = $disk->get($path);

        $this->assertSame(
            $submission->proof_sha256,
            hash('sha256', $original)
        );

        $tables = [
            'academy_outgoing_obligations',
            'academy_outgoing_submissions',
            'academy_outgoing_payments',
            'academy_outgoing_receipt_events',
        ];

        $snapshot = function () use ($tables, $org) {
            $result = [];

            foreach ($tables as $table) {
                $result[$table] = DB::table($table)
                    ->where('organization_id', $org)
                    ->orderBy('id')
                    ->get()
                    ->toArray();
            }

            return $result;
        };

        $before = $snapshot();

        $proof = route('academy.operations.outgoing.proof.download', [
            'organizationId' => $org,
            'submissionId' => $id,
        ]);

        try {
            foreach (['tampered', 'missing'] as $condition) {
                if ($condition === 'tampered') {
                    $disk->put($path, 'Modified private payment proof');
                } else {
                    $disk->delete($path);
                }

                foreach (['owner', 'coach'] as $role) {
                    $this->loginAs($fixture[$role], $role);

                    $this->get($proof)->assertNotFound();

                    $this->assertEquals($before, $snapshot());

                    $this->assertSame(0, DB::transactionLevel());
                }
            }
        } finally {
            $disk->put($path, $original);
        }

        foreach (['owner', 'coach'] as $role) {
            $this->loginAs($fixture[$role], $role);

            $response = $this->get($proof)
                ->assertOk()
                ->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('X-Frame-Options', 'DENY')
                ->assertHeader('Referrer-Policy', 'no-referrer');

            $this->assertSame(
                $submission->proof_sha256,
                hash('sha256', $response->getContent())
            );
        }

        $this->assertEquals($before, $snapshot());

        $this->assertDatabaseCount('academy_outgoing_payments', 0);
    }

    public function test_outgoing_settlement_privacy_operational_owner_preserved(): void
    {
        $fixture = $this->paymentFixture();

        $id = $this->productionPending($fixture);

        $otherOwner = $this->staff('owner');

        $this->configureFinancialLifecycleModules(
            ['coaching', 'finance'],
            (int) $fixture['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $org = (int) $this->academy->id;

        $this->assertSame(
            AcademySettlementAccessPolicy::OPERATIONAL,
            app(AcademySettlementAccessPolicy::class)->mode(
                $org,
                'finance'
            )
        );

        $this->loginAs($otherOwner, 'owner');

        $this->get(route('academy.operations.outgoing.index'))
            ->assertOk()
            ->assertViewHas('settlementOnly', false)
            ->assertViewHas('items', function ($items) {
                return $items->total() === 1;
            });

        $this->get(route(
            'academy.operations.outgoing.proof.download',
            [
                'organizationId' => $org,
                'submissionId' => $id,
            ]
        ))->assertNotFound();

        $this->assertDatabaseCount('academy_outgoing_payments', 0);
    }

    public function test_outgoing_settlement_workspace_and_proof(): void
    {
        $fixture = $this->paymentFixture();

        $submissionId = $this->productionPending($fixture);

        $this->configureFinancialLifecycleModules(
            ['coaching'],
            (int) $fixture['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $organizationId = (int) $this->academy->id;

        $this->assertSame(
            AcademySettlementAccessPolicy::SETTLEMENT_ONLY,
            app(AcademySettlementAccessPolicy::class)->mode(
                $organizationId,
                'finance'
            )
        );

        $submission = DB::table('academy_outgoing_submissions')
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId)
            ->first();

        $this->assertNotNull($submission);
        $this->assertSame('pending', $submission->status);

        $workspace = route('academy.operations.outgoing.index');

        $proof = route('academy.operations.outgoing.proof.download', [
            'organizationId' => $organizationId,
            'submissionId' => $submissionId,
        ]);

        $tables = [
            'academy_outgoing_obligations',
            'academy_outgoing_submissions',
            'academy_outgoing_payments',
            'academy_outgoing_receipt_events',
        ];

        $snapshot = function () use ($tables, $organizationId) {
            $result = [];

            foreach ($tables as $table) {
                $result[$table] = DB::table($table)
                    ->where('organization_id', $organizationId)
                    ->orderBy('id')
                    ->get()
                    ->toArray();
            }

            return $result;
        };

        $before = $snapshot();

        foreach (['owner', 'coach'] as $role) {
            $this->loginAs($fixture[$role], $role);

            $page = $this->get($workspace)
                ->assertOk()
                ->assertViewHas('settlementOnly', true)
                ->assertSee('Historical Outgoing Settlement')
                ->assertSee('Private Payment Proof History')
                ->assertSee($proof)
                ->assertDontSee('Create payment obligation')
                ->assertDontSee('Receiving Bank Details');

            foreach (['create', 'submit', 'bank.reveal'] as $action) {
                $page->assertDontSee(
                    'action="'.route('academy.operations.outgoing.'.$action).'"',
                    false
                );
            }

            $response = $this->get($proof)
                ->assertOk()
                ->assertHeader(
                    'Content-Type',
                    'application/octet-stream'
                )
                ->assertHeader(
                    'X-Content-Type-Options',
                    'nosniff'
                )
                ->assertHeader(
                    'X-Frame-Options',
                    'DENY'
                );

            $this->assertSame(
                $submission->proof_sha256,
                hash('sha256', $response->getContent())
            );

            $this->assertStringContainsString(
                'attachment;',
                $response->headers->get('Content-Disposition')
            );

            $this->assertStringContainsString(
                'no-store',
                $response->headers->get('Cache-Control')
            );

            $this->get(route(
                'academy.operations.outgoing.proof.download',
                [
                    'organizationId' => PHP_INT_MAX,
                    'submissionId' => $submissionId,
                ]
            ))->assertNotFound();
        }

        $this->loginAs($fixture['owner'], 'owner');

        foreach (['create', 'submit', 'bank.reveal'] as $action) {
            $this->postJson(
                route('academy.operations.outgoing.'.$action),
                []
            )->assertForbidden();
        }

        $this->assertEquals($before, $snapshot());

        $this->assertDatabaseCount('academy_outgoing_payments', 0);

        $this->assertFalse(
            app(AcademyModuleRuntime::class)
                ->enabled($organizationId, 'finance')
        );

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_outgoing_settlement_workspace_default_denied(): void
    {
        $fixture = $this->paymentFixture();

        $submissionId = $this->productionPending($fixture);

        $this->configureFinancialLifecycleModules(
            ['coaching'],
            (int) $fixture['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => false,
        ]);

        foreach (['owner', 'coach'] as $role) {
            $this->loginAs($fixture[$role], $role);

            $this->get(route('academy.operations.outgoing.index'))
                ->assertForbidden();

            $this->get(route(
                'academy.operations.outgoing.proof.download',
                [
                    'organizationId' => (int) $this->academy->id,
                    'submissionId' => $submissionId,
                ]
            ))->assertForbidden();
        }

        $this->assertDatabaseCount('academy_outgoing_payments', 0);
    }

    public function test_outgoing_settlement_http_verified_receipt(): void
    {
        $fixture = $this->paymentFixture();

        $submissionId = $this->productionPending($fixture);

        $this->configureFinancialLifecycleModules(
            ['coaching'],
            (int) $fixture['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $organizationId = (int) $this->academy->id;

        $this->assertSame(
            AcademySettlementAccessPolicy::SETTLEMENT_ONLY,
            app(AcademySettlementAccessPolicy::class)->mode(
                $organizationId,
                'finance'
            )
        );

        $tables = [
            'academy_outgoing_obligations',
            'academy_outgoing_submissions',
            'academy_outgoing_payments',
            'academy_outgoing_receipt_events',
        ];

        $snapshot = function () use ($tables, $organizationId) {
            $result = [];

            foreach ($tables as $table) {
                $result[$table] = DB::table($table)
                    ->where('organization_id', $organizationId)
                    ->orderBy('id')
                    ->get()
                    ->toArray();
            }

            return $result;
        };

        $before = $snapshot();

        $payload = $this->productionReviewPayload(
            $fixture,
            $submissionId
        );

        $url = route('academy.operations.outgoing.review');

        $this->loginAs($fixture['coach'], 'coach');

        $missing = $payload;

        unset($missing['receipt_verified']);

        $this->postJson($url, $missing)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('receipt_verified');

        $this->assertEquals($before, $snapshot());

        $this->postJson($url, array_replace($payload, [
            'receipt_verified' => false,
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors('receipt_verified');

        $this->assertEquals($before, $snapshot());

        $this->postJson($url, array_replace($payload, [
            'organization_id' => PHP_INT_MAX,
        ]))->assertForbidden();

        $this->assertEquals($before, $snapshot());

        $this->loginAs($fixture['owner'], 'owner');

        $this->postJson($url, $payload)
            ->assertForbidden();

        $this->assertEquals($before, $snapshot());

        $this->loginAs($fixture['coach'], 'coach');

        $this->from(route('academy.operations.outgoing.index'))
            ->post($url, $payload)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $submissionId,
                'organization_id' => $organizationId,
                'status' => 'confirmed',
            ]
        );

        $this->assertDatabaseHas(
            'academy_outgoing_payments',
            [
                'organization_id' => $organizationId,
                'submission_id' => $submissionId,
                'amount_minor' => 10000,
                'confirmed_by' => $fixture['coach']->id,
            ]
        );

        $this->assertSame(
            1,
            DB::table('academy_outgoing_payments')
                ->where('organization_id', $organizationId)
                ->where('submission_id', $submissionId)
                ->count()
        );

        $confirmed = $snapshot();

        $this->postJson($url, $payload)
            ->assertForbidden();

        $this->assertEquals($confirmed, $snapshot());

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_outgoing_settlement_http_default_flag_denied(): void
    {
        $fixture = $this->paymentFixture();

        $submissionId = $this->productionPending($fixture);

        $this->configureFinancialLifecycleModules(
            ['coaching'],
            (int) $fixture['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => false,
        ]);

        $this->loginAs($fixture['coach'], 'coach');

        $this->postJson(
            route('academy.operations.outgoing.review'),
            $this->productionReviewPayload(
                $fixture,
                $submissionId
            )
        )->assertForbidden();

        $this->assertDatabaseHas(
            'academy_outgoing_submissions',
            [
                'id' => $submissionId,
                'status' => 'pending',
            ]
        );

        $this->assertDatabaseCount(
            'academy_outgoing_payments',
            0
        );
    }
}
