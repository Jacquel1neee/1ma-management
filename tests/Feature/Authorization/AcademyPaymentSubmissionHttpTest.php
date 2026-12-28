<?php

namespace Tests\Feature\Authorization;

use App\Http\Middleware\EnsureAcademySettingsEnabled;
use App\Models\AcademyPaymentReceiptEvent;
use App\Models\AcademyPaymentSubmission;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\ReceivingBankAccount;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademyMembershipLifecycleService;
use App\Services\AcademyPaymentPayerAuthorization;
use App\Services\AcademyPaymentProofStorage;
use App\Services\AcademyPaymentReceiptService;
use App\Services\AcademyPaymentSubmissionService;
use App\Services\OrganizationContext;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AcademyPaymentSubmissionHttpTest extends TestCase
{
    private Organization $academy;

    protected function setUp(): void
    {
        parent::setUp();

        // Payment acceptance requires real commits and rollbacks.
        // Never use a persistent database or reverse security migrations.
        if (
            ! app()->environment('testing')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
        ) {
            throw new \LogicException(
                'Payment acceptance requires an isolated SQLite memory database.'
            );
        }

        DB::purge('sqlite');

        if (
            DB::connection('sqlite')->getDriverName() !== 'sqlite'
            || DB::connection('sqlite')->getDatabaseName() !== ':memory:'
        ) {
            throw new \LogicException(
                'Unexpected payment acceptance database connection.'
            );
        }

        $this->artisan('migrate', [
            '--database' => 'sqlite',
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertSame(0, DB::transactionLevel());

        $this->beforeApplicationDestroyed(function (): void {
            DB::purge('sqlite');
        });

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

        $this->withoutVite();

        Storage::fake('local');
    }

    private function loginAs(
        string $role = 'owner'
    ): User {
        $user = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $this->assign($user, $this->academy, $role);

        $this->actingAs($user)->withSession([
            OrganizationContext::SESSION_KEY => [
                'user_id' => $user->id,
                'organization_id' => $this->academy->id,
            ],
            config('active-role.session_key') => [
                'user_id' => $user->id,
                'role' => $role,
            ],
        ]);

        return $user;
    }

    private function membershipFinanceStudent(
        ?Organization $academy = null
    ): int {
        $academy ??= $this->academy;

        $student = new Student;

        $student->forceFill([
            'organization_id' => $academy->id,
            'student_code' => 'FIN-'.Str::upper(Str::random(12)),
            'name' => 'Membership HTTP Student',
            'belt_rank' => 'white',
            'status' => 'active',
            'joined_at' => '2026-12-28',
        ])->saveOrFail();

        return (int) $student->id;
    }

    private function receiptFixture(
        int $amount = 2000,
        bool $selfPayment = false
    ): array {
        $owner = $this->loginAs('owner');

        $payer = $selfPayment
            ? $owner
            : User::factory()->create();

        $studentId = $this->membershipFinanceStudent();

        $lifecycle = app(
            AcademyMembershipLifecycleService::class
        );

        $planId = $lifecycle->createPlan(
            $this->academy->id,
            $owner->id,
            'Receipt Acceptance Plan',
            'rolling',
            '130.00',
            '50.00'
        );

        $today = CarbonImmutable::now(
            $this->academy->timezone
        )->toDateString();

        $membershipId = $lifecycle->enroll(
            $this->academy->id,
            $studentId,
            $planId,
            $owner->id,
            $today,
            7
        );

        $invoiceId = DB::table('academy_invoices')
            ->where('organization_id', $this->academy->id)
            ->where('membership_id', $membershipId)
            ->value('id');

        $bank = new ReceivingBankAccount;

        $bank->forceFill([
            'organization_id' => $this->academy->id,
            'recipient_user_id' => null,
            'bank_name' => 'Testing Bank',
            'account_holder' => 'Testing Academy',
            'account_number' => '123456789012',
            'account_last_four' => '9012',
            'created_by' => $owner->id,
            'is_active' => true,
            'is_default' => true,
        ])->saveOrFail();

        $submission = new AcademyPaymentSubmission;

        $submission->forceFill([
            'organization_id' => $this->academy->id,
            'invoice_id' => $invoiceId,
            'amount_minor' => $amount,
            'currency' => $this->academy->currency,
            'transferred_on' => $today,
            'transfer_reference' => 'TEST-'.Str::random(16),
            'proof_path' => 'testing/receipt.jpg',
            'proof_sha256' => hash('sha256', 'receipt-test'),
            'status' => 'pending',
            'submitted_by' => $payer->id,
            'recipient_user_id' => $owner->id,
            'receiving_bank_account_id' => $bank->id,
            'bank_account_snapshot' => [
                'bank_name' => 'Testing Bank',
                'account_holder' => 'Testing Academy',
                'account_number' => '123456789012',
            ],
        ])->saveOrFail();

        return [
            $owner,
            $payer,
            $studentId,
            (int) $invoiceId,
            (int) $submission->id,
            $today,
        ];
    }

    private function registerReceiptAcceptanceRoutes(): void
    {
        Route::middleware([
            'web',
            'auth',
            EnsureAcademySettingsEnabled::class,
        ])->post(
            '/__tests/payment-receipt/confirm',
            function (Request $request) {
                try {
                    $paymentId = app(
                        AcademyPaymentReceiptService::class
                    )->confirm(
                        $request,
                        (int) $request->input('organization_id'),
                        (int) $request->input('submission_id'),
                        (int) $request->input('actual_amount'),
                        $request->input('received_on'),
                        $request->input('bank_reference')
                    );

                    return response()->json([
                        'payment_id' => $paymentId,
                    ]);
                } catch (\DomainException|\InvalidArgumentException $e) {
                    return response()->json([
                        'message' => $e->getMessage(),
                    ], 422);
                }
            }
        );

        Route::middleware([
            'web',
            'auth',
            EnsureAcademySettingsEnabled::class,
        ])->post(
            '/__tests/payment-receipt/issue',
            function (Request $request) {
                try {
                    app(
                        AcademyPaymentReceiptService::class
                    )->reportIssue(
                        $request,
                        (int) $request->input('organization_id'),
                        (int) $request->input('submission_id'),
                        $request->input('issue_code'),
                        $request->input('remarks'),
                        $request->input('actual_amount')
                    );

                    return response()->json(['saved' => true]);
                } catch (\DomainException|\InvalidArgumentException $e) {
                    return response()->json([
                        'message' => $e->getMessage(),
                    ], 422);
                }
            }
        );
    }

    private function receiptPayload(
        array $fixture,
        int $amount = 2000,
        array $overrides = []
    ): array {
        return array_merge([
            'organization_id' => $this->academy->id,
            'submission_id' => $fixture[4],
            'actual_amount' => $amount,
            'received_on' => $fixture[5],
            'bank_reference' => 'BANK-'.Str::random(16),
        ], $overrides);
    }

    private function assign(
        User $user,
        Organization $academy,
        string $role
    ): void {
        $membership = OrganizationMembership::query()
            ->where('organization_id', $academy->id)
            ->where('user_id', $user->id)
            ->first();

        if (! $membership) {
            $membership = new OrganizationMembership;

            $membership->forceFill([
                'organization_id' => $academy->id,
                'user_id' => $user->id,
                'is_active' => true,
            ])->saveOrFail();
        }

        $assignment = new OrganizationUserRole;

        $assignment->forceFill([
            'membership_id' => $membership->id,
            'role_id' => Role::findByName($role, 'web')->id,
        ])->saveOrFail();
    }

    private function registerSubmissionRoutes(): void
    {
        $middleware = [
            'web',
            'auth',
            EnsureAcademySettingsEnabled::class,
        ];

        Route::middleware($middleware)->post(
            '/__tests/payment-grant',
            function (Request $request) {
                try {
                    $id = app(
                        AcademyPaymentPayerAuthorization::class
                    )->grant(
                        $request,
                        (int) $request->input('organization_id'),
                        (int) $request->input('invoice_id'),
                        (int) $request->input('payer_id'),
                        (int) $request->input('bank_id'),
                        (int) $request->input('valid_days', 30)
                    );

                    return response()->json([
                        'authorization_id' => $id,
                    ]);
                } catch (\DomainException|\InvalidArgumentException $e) {
                    return response()->json([
                        'message' => $e->getMessage(),
                    ], 422);
                }
            }
        );

        Route::middleware($middleware)->post(
            '/__tests/payment-revoke',
            function (Request $request) {
                app(
                    AcademyPaymentPayerAuthorization::class
                )->revoke(
                    $request,
                    (int) $request->input('organization_id'),
                    (int) $request->input('authorization_id')
                );

                return response()->json(['saved' => true]);
            }
        );

        Route::middleware($middleware)->post(
            '/__tests/payment-submit',
            function (Request $request) {
                try {
                    $id = app(
                        AcademyPaymentSubmissionService::class
                    )->submit(
                        $request,
                        (int) $request->input('organization_id'),
                        (int) $request->input('authorization_id'),
                        (int) $request->input('amount'),
                        $request->input('transferred_on'),
                        $request->input('reference'),
                        $request->file('proof'),
                        $request->filled('previous_submission_id')
                            ? (int) $request->input('previous_submission_id')
                            : null
                    );

                    return response()->json([
                        'submission_id' => $id,
                    ]);
                } catch (\DomainException|\InvalidArgumentException $e) {
                    return response()->json([
                        'message' => $e->getMessage(),
                    ], 422);
                }
            }
        );
    }

    private function submissionProof(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            'transfer.png',
            base64_decode(
                'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aSioAAAAASUVORK5CYII=',
                true
            )
        );
    }

    private function submissionFixture(): array
    {
        $fixture = $this->receiptFixture();

        // Remove only the synthetic pending submission
        // created by the existing test fixture.
        DB::table('academy_payment_submissions')
            ->where('id', $fixture[4])
            ->delete();

        $bankId = DB::table('receiving_bank_accounts')
            ->where('organization_id', $this->academy->id)
            ->whereNull('recipient_user_id')
            ->value('id');

        $this->registerSubmissionRoutes();

        $this->registerReceiptAcceptanceRoutes();

        $payload = [
            'organization_id' => $this->academy->id,
            'invoice_id' => $fixture[3],
            'payer_id' => $fixture[1]->id,
            'bank_id' => $bankId,
            'valid_days' => 30,
        ];

        $response = $this->postJson(
            '/__tests/payment-grant',
            $payload
        )->assertOk();

        $authorizationId = $response->json(
            'authorization_id'
        );

        $this->assertDatabaseHas(
            'academy_payment_authorizations',
            [
                'id' => $authorizationId,
                'organization_id' => $this->academy->id,
                'invoice_id' => $fixture[3],
                'payer_user_id' => $fixture[1]->id,
                'recipient_user_id' => $fixture[0]->id,
                'is_active' => true,
            ]
        );

        return [
            'owner' => $fixture[0],
            'payer' => $fixture[1],
            'student_id' => $fixture[2],
            'invoice_id' => $fixture[3],
            'today' => $fixture[5],
            'bank_id' => $bankId,
            'authorization_id' => $authorizationId,
            'grant_payload' => $payload,
        ];
    }

    private function asReceiptOwner(array $fixture): void
    {
        $this->actingAs($fixture['owner'])
            ->withSession([
                OrganizationContext::SESSION_KEY => [
                    'user_id' => $fixture['owner']->id,
                    'organization_id' => $this->academy->id,
                ],
                config('active-role.session_key') => [
                    'user_id' => $fixture['owner']->id,
                    'role' => 'owner',
                ],
            ]);
    }

    private function submitPayload(
        array $fixture,
        array $overrides = []
    ): array {
        return array_merge([
            'organization_id' => $this->academy->id,
            'authorization_id' => $fixture['authorization_id'],
            'amount' => 2000,
            'transferred_on' => $fixture['today'],
            'reference' => 'TRANSFER-'.Str::random(16),
            'proof' => $this->submissionProof(),
        ], $overrides);
    }

    private function submitProof(
        array $fixture,
        array $overrides = []
    ) {
        $this->actingAs($fixture['payer']);

        return $this->post(
            '/__tests/payment-submit',
            $this->submitPayload($fixture, $overrides),
            ['Accept' => 'application/json']
        );
    }

    private function reviewPayload(
        array $fixture,
        int $submissionId,
        array $overrides = []
    ): array {
        return array_merge([
            'organization_id' => $this->academy->id,
            'submission_id' => $submissionId,
            'actual_amount' => 2000,
            'received_on' => $fixture['today'],
            'bank_reference' => 'BANK-'.Str::random(16),
        ], $overrides);
    }

    public function test_authorized_payer_can_submit_private_proof(): void
    {
        $fixture = $this->submissionFixture();

        $this->assertSame(0, DB::transactionLevel());

        $response = $this->submitProof(
            $fixture
        )->assertOk();

        $id = $response->json('submission_id');

        $submission = AcademyPaymentSubmission::query()
            ->findOrFail($id);

        $this->assertSame('pending', $submission->status);

        $this->assertSame(
            (int) $fixture['payer']->id,
            (int) $submission->submitted_by
        );

        $this->assertSame(
            (int) $fixture['owner']->id,
            (int) $submission->recipient_user_id
        );

        $this->assertSame(
            '123456789012',
            $submission->bank_account_snapshot['account_number']
        );

        $this->assertArrayNotHasKey(
            'bank_account_snapshot',
            $submission->toArray()
        );

        Storage::disk('local')->assertExists(
            $submission->proof_path
        );

        app(
            AcademyPaymentProofStorage::class
        )->verify(
            $this->academy->id,
            $submission->proof_path,
            $submission->proof_sha256
        );

        $this->assertDatabaseHas(
            'academy_payment_receipt_events',
            [
                'submission_id' => $id,
                'event_type' => 'proof_submitted',
                'new_status' => 'pending',
                'actor_id' => $fixture['payer']->id,
            ]
        );

        $this->assertDatabaseCount('academy_payments', 0);
        $this->assertDatabaseCount('academy_payment_allocations', 0);
    }

    public function test_submission_cannot_be_made_by_another_user(): void
    {
        $fixture = $this->submissionFixture();

        $other = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $this->actingAs($other)->post(
            '/__tests/payment-submit',
            $this->submitPayload($fixture),
            ['Accept' => 'application/json']
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_payment_submissions',
            0
        );

        $this->assertSame(
            [],
            Storage::disk('local')->allFiles('payment-proofs')
        );
    }

    public function test_expired_payment_authorization_is_rejected(): void
    {
        $fixture = $this->submissionFixture();

        DB::table('academy_payment_authorizations')
            ->where('id', $fixture['authorization_id'])
            ->update([
                'expires_at_utc' => now('UTC')->subDay(),
            ]);

        $this->submitProof($fixture)->assertForbidden();

        $this->assertDatabaseCount(
            'academy_payment_submissions',
            0
        );
    }

    public function test_revoked_payment_authorization_is_rejected(): void
    {
        $fixture = $this->submissionFixture();

        $this->postJson(
            '/__tests/payment-revoke',
            [
                'organization_id' => $this->academy->id,
                'authorization_id' => $fixture['authorization_id'],
            ]
        )->assertOk();

        $this->submitProof($fixture)->assertForbidden();

        $this->assertDatabaseHas(
            'academy_payment_authorizations',
            [
                'id' => $fixture['authorization_id'],
                'is_active' => false,
            ]
        );

        $this->assertDatabaseCount(
            'academy_payment_submissions',
            0
        );
    }

    public function test_duplicate_active_payment_grant_is_rejected(): void
    {
        $fixture = $this->submissionFixture();

        $this->postJson(
            '/__tests/payment-grant',
            $fixture['grant_payload']
        )->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_payment_authorizations',
            1
        );
    }

    public function test_owner_cannot_grant_payment_to_self(): void
    {
        $fixture = $this->submissionFixture();

        $this->postJson(
            '/__tests/payment-grant',
            array_merge(
                $fixture['grant_payload'],
                ['payer_id' => $fixture['owner']->id]
            )
        )->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_payment_authorizations',
            1
        );
    }

    public function test_second_pending_submission_is_rejected(): void
    {
        $fixture = $this->submissionFixture();

        $this->submitProof($fixture)->assertOk();

        $this->submitProof($fixture)->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_payment_submissions',
            1
        );

        $this->assertCount(
            1,
            Storage::disk('local')->allFiles('payment-proofs')
        );
    }

    public function test_future_transfer_date_is_rejected(): void
    {
        $fixture = $this->submissionFixture();

        $this->submitProof(
            $fixture,
            [
                'transferred_on' => now(
                    $this->academy->timezone
                )->addDay()->toDateString(),
            ]
        )->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_payment_submissions',
            0
        );
    }

    public function test_disabled_receiving_bank_is_rejected(): void
    {
        $fixture = $this->submissionFixture();

        DB::table('receiving_bank_accounts')
            ->where('id', $fixture['bank_id'])
            ->update(['is_active' => false]);

        $this->submitProof($fixture)->assertForbidden();

        $this->assertDatabaseCount(
            'academy_payment_submissions',
            0
        );
    }

    public function test_submitted_proof_can_be_confirmed_by_recipient(): void
    {
        $fixture = $this->submissionFixture();

        $id = $this->submitProof(
            $fixture
        )->assertOk()->json('submission_id');

        $this->asReceiptOwner($fixture);

        $this->postJson(
            '/__tests/payment-receipt/confirm',
            $this->reviewPayload($fixture, $id)
        )->assertOk();

        $this->assertDatabaseHas('academy_invoices', [
            'id' => $fixture['invoice_id'],
            'status' => 'partial',
        ]);

        $this->assertDatabaseHas('academy_payments', [
            'submission_id' => $id,
            'amount_minor' => 2000,
            'confirmed_by' => $fixture['owner']->id,
        ]);

        $this->assertDatabaseCount(
            'academy_payment_receipt_events',
            2
        );

        $this->submitProof(
            $fixture,
            ['amount' => 17000]
        )->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_payment_submissions',
            1
        );
    }

    public function test_disputed_proof_can_be_resubmitted_with_history(): void
    {
        $fixture = $this->submissionFixture();

        $oldId = $this->submitProof(
            $fixture
        )->assertOk()->json('submission_id');

        $this->asReceiptOwner($fixture);

        $this->postJson(
            '/__tests/payment-receipt/issue',
            $this->reviewPayload(
                $fixture,
                $oldId,
                [
                    'actual_amount' => 0,
                    'issue_code' => 'wrong_proof',
                    'remarks' => 'Please provide the correct transfer proof.',
                ]
            )
        )->assertOk();

        $newId = $this->submitProof(
            $fixture,
            [
                'previous_submission_id' => $oldId,
            ]
        )->assertOk()->json('submission_id');

        $this->assertNotSame($oldId, $newId);

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $oldId,
                'status' => 'disputed',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $newId,
                'previous_submission_id' => $oldId,
                'status' => 'pending',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payment_receipt_events',
            [
                'submission_id' => $newId,
                'event_type' => 'proof_resubmitted',
            ]
        );

        $this->assertCount(
            2,
            Storage::disk('local')->allFiles('payment-proofs')
        );

        $this->asReceiptOwner($fixture);

        $this->postJson(
            '/__tests/payment-receipt/confirm',
            $this->reviewPayload($fixture, $newId)
        )->assertOk();

        $this->assertDatabaseCount('academy_payments', 1);

        $this->assertDatabaseCount(
            'academy_payment_receipt_events',
            4
        );
    }

    public function test_submission_event_failure_cleans_up_uploaded_proof(): void
    {
        $fixture = $this->submissionFixture();

        AcademyPaymentReceiptEvent::creating(
            function (): never {
                throw new \DomainException(
                    'Simulated receipt event failure.'
                );
            }
        );

        $this->submitProof($fixture)->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_payment_submissions',
            0
        );

        $this->assertDatabaseCount(
            'academy_payment_receipt_events',
            0
        );

        $this->assertSame(
            [],
            Storage::disk('local')->allFiles('payment-proofs')
        );
    }
}
