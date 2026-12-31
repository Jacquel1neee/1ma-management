<?php

namespace Tests\Feature\Authorization;

use App\Http\Middleware\EnsureAcademySettingsEnabled;
use App\Models\AcademyIncomingRetryAuthorization;
use App\Models\AcademyIncomingRetryTransferReservation;
use App\Models\AcademyPaymentReceiptEvent;
use App\Models\AcademyPaymentSubmission;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\ReceivingBankAccount;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademyBillingPeriod;
use App\Services\AcademyMembershipLifecycleService;
use App\Services\AcademyModuleFinancialProtection;
use App\Services\AcademyModuleRegistry;
use App\Services\AcademyModuleRuntime;
use App\Services\AcademyPaymentNotificationService;
use App\Services\AcademyPaymentPayerAuthorization;
use App\Services\AcademyPaymentProofStorage;
use App\Services\AcademyPaymentReceiptService;
use App\Services\AcademyPaymentRetryAuthorizationService;
use App\Services\AcademyPaymentRetryLifecycle;
use App\Services\AcademyPaymentSubmissionService;
use App\Services\AcademyRetryReservationGuard;
use App\Services\AcademyRetryTransferReservationLifecycle;
use App\Services\AcademySettlementAccessPolicy;
use App\Services\OrganizationContext;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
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
                        $request->input('bank_reference'),
                        receiptVerified: $request->boolean('receipt_verified')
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
            'receipt_verified' => true,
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

    private function proofDownloadFixture(): array
    {
        $fixture = $this->receiptFixture();

        $stored = app(AcademyPaymentProofStorage::class)->store(
            $this->academy->id,
            UploadedFile::fake()->image('payment-proof.png', 20, 20)
        );

        DB::table('academy_payment_submissions')
            ->where('organization_id', $this->academy->id)
            ->where('id', $fixture[4])
            ->update([
                'proof_path' => $stored['proof_path'],
                'proof_sha256' => $stored['proof_sha256'],
            ]);

        $url = route('academy.payments.proof.download', [
            'organizationId' => $this->academy->id,
            'submissionId' => $fixture[4],
        ]);

        return [$fixture, $stored, $url];
    }

    public function test_proof_download_original_payer(): void
    {
        [$fixture, $stored, $url] = $this->proofDownloadFixture();

        $this->actingAs($fixture[1]);

        $response = $this->get($url)
            ->assertOk()
            ->assertHeader(
                'Content-Type',
                'application/octet-stream'
            )
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->assertStringContainsString(
            'attachment;',
            $response->headers->get('Content-Disposition')
        );

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );

        $this->assertSame(
            $stored['proof_sha256'],
            hash('sha256', $response->getContent())
        );

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->academy->id,
            'module' => 'payment_receipts',
            'action' => 'proof_downloaded',
        ]);
    }

    public function test_proof_download_designated_owner(): void
    {
        [$fixture, $stored, $url] = $this->proofDownloadFixture();

        $this->get($url)->assertOk();
    }

    public function test_proof_download_unrelated_user_denied(): void
    {
        [$fixture, $stored, $url] = $this->proofDownloadFixture();

        $this->actingAs(User::factory()->create());

        $this->get($url)->assertNotFound();
    }

    public function test_proof_download_other_owner_denied(): void
    {
        [$fixture, $stored, $url] = $this->proofDownloadFixture();

        $this->loginAs('owner');

        $this->get($url)->assertNotFound();
    }

    public function test_proof_download_other_coach_denied(): void
    {
        [$fixture, $stored, $url] = $this->proofDownloadFixture();

        $this->loginAs('coach');

        $this->get($url)->assertNotFound();
    }

    public function test_proof_download_tampered_file_denied(): void
    {
        [$fixture, $stored, $url] = $this->proofDownloadFixture();

        Storage::disk('local')->put(
            $stored['proof_path'],
            'modified payment proof'
        );

        $this->get($url)->assertNotFound();

        $this->assertDatabaseMissing('audit_logs', [
            'module' => 'payment_receipts',
            'action' => 'proof_downloaded',
        ]);
    }

    public function test_proof_download_missing_file_denied(): void
    {
        [$fixture, $stored, $url] = $this->proofDownloadFixture();

        Storage::disk('local')->delete($stored['proof_path']);

        $this->get($url)->assertNotFound();
    }

    public function test_proof_download_wrong_organization_denied(): void
    {
        [$fixture, $stored, $url] = $this->proofDownloadFixture();

        $this->get(route('academy.payments.proof.download', [
            'organizationId' => $this->academy->id + 999999,
            'submissionId' => $fixture[4],
        ]))->assertNotFound();
    }

    public function test_proof_download_disabled_feature_denied(): void
    {
        [$fixture, $stored, $url] = $this->proofDownloadFixture();

        config(['organization.authorization_enabled' => false]);

        $this->get($url)->assertForbidden();
    }

    public function test_proof_download_platform_context_denied(): void
    {
        [$fixture, $stored, $url] = $this->proofDownloadFixture();

        $this->withSession([
            '1ma.platform_context' => [
                'user_id' => $fixture[0]->id,
            ],
        ])->get($url)->assertForbidden();
    }

    public function test_proof_download_audit_failure_blocks_response(): void
    {
        [$fixture, $stored, $url] = $this->proofDownloadFixture();

        config(['audit.modules.payment_receipts.actions' => []]);

        $this->get($url)->assertStatus(500);
    }

    private function productionReviewPayload(
        array $fixture,
        array $overrides = []
    ): array {
        return array_merge([
            'organization_id' => $this->academy->id,
            'submission_id' => $fixture[4],
            'operation' => 'confirm',
            'actual_amount' => '20.00',
            'received_on' => $fixture[5],
            'bank_reference' => 'BANK-'.Str::random(16),
            'receipt_verified' => '1',
        ], $overrides);
    }

    public function test_payment_workspace_designated_owner(): void
    {
        [$fixture] = $this->proofDownloadFixture();

        $this->get(route('academy.payments.index'))
            ->assertOk()
            ->assertSee('Membership HTTP Student')
            ->assertSee('Download payment proof')
            ->assertSee('Approve')
            ->assertSee('Reject')
            ->assertDontSee('123456789012');
    }

    public function test_payment_workspace_other_owner_has_no_receipt(): void
    {
        [$fixture] = $this->proofDownloadFixture();

        $this->loginAs('owner');

        $this->get(route('academy.payments.index'))
            ->assertOk()
            ->assertDontSee('Membership HTTP Student')
            ->assertSee('No payment submissions found.');
    }

    public function test_payment_workspace_admin_denied(): void
    {
        $this->loginAs('admin');

        $this->get(
            route('academy.payments.index')
        )->assertForbidden();
    }

    public function test_payment_workspace_coach_denied(): void
    {
        $this->loginAs('coach');

        $this->get(
            route('academy.payments.index')
        )->assertForbidden();
    }

    public function test_payment_workspace_feature_locked(): void
    {
        $this->loginAs('owner');

        config([
            'organization.authorization_enabled' => false,
        ]);

        $this->get(
            route('academy.payments.index')
        )->assertNotFound();
    }

    public function test_payment_workspace_confirms_actual_receipt(): void
    {
        [$fixture] = $this->proofDownloadFixture();

        $this->post(
            route('academy.payments.review'),
            $this->productionReviewPayload($fixture)
        )->assertRedirect(
            route('academy.payments.index')
        );

        $this->assertDatabaseHas('academy_payments', [
            'submission_id' => $fixture[4],
            'amount_minor' => 2000,
            'confirmed_by' => $fixture[0]->id,
        ]);

        $this->assertDatabaseHas('academy_invoices', [
            'id' => $fixture[3],
            'status' => 'partial',
        ]);

        $this->get(route('academy.payments.index', [
            'status' => 'confirmed',
        ]))->assertOk()
            ->assertSee('Membership HTTP Student');
    }

    public function test_payment_workspace_requires_receipt_acknowledgement(): void
    {
        [$fixture] = $this->proofDownloadFixture();

        $payload = $this->productionReviewPayload($fixture);

        unset($payload['receipt_verified']);

        $this->postJson(
            route('academy.payments.review'),
            $payload
        )->assertUnprocessable()
            ->assertJsonValidationErrors('receipt_verified');

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_payment_workspace_rejects_fractional_minor_units(): void
    {
        [$fixture] = $this->proofDownloadFixture();

        $this->postJson(
            route('academy.payments.review'),
            $this->productionReviewPayload($fixture, [
                'actual_amount' => '20.001',
            ])
        )->assertUnprocessable()
            ->assertJsonValidationErrors('actual_amount');

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_payment_workspace_rejects_wrong_recipient(): void
    {
        [$fixture] = $this->proofDownloadFixture();

        $this->loginAs('owner');

        $this->postJson(
            route('academy.payments.review'),
            $this->productionReviewPayload($fixture)
        )->assertForbidden();

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_payment_workspace_rejects_wrong_organization(): void
    {
        [$fixture] = $this->proofDownloadFixture();

        $this->postJson(
            route('academy.payments.review'),
            $this->productionReviewPayload($fixture, [
                'organization_id' => $this->academy->id + 999999,
            ])
        )->assertForbidden();

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_payment_workspace_reports_issue_without_credit(): void
    {
        [$fixture] = $this->proofDownloadFixture();

        $this->post(
            route('academy.payments.review'),
            $this->productionReviewPayload($fixture, [
                'operation' => 'issue',
                'actual_amount' => '0.00',
                'issue_code' => 'not_received',
                'remarks' => 'Transfer not found in receiving account.',
            ])
        )->assertRedirect(
            route('academy.payments.index')
        );

        $this->assertDatabaseHas('academy_payment_submissions', [
            'id' => $fixture[4],
            'status' => 'disputed',
            'issue_code' => 'not_received',
        ]);

        $this->assertDatabaseCount('academy_payments', 0);

        $this->get(route('academy.payments.index', [
            'status' => 'disputed',
        ]))->assertOk()
            ->assertSee('Transfer not found in receiving account.');
    }

    public function test_payment_workspace_cannot_confirm_twice(): void
    {
        [$fixture] = $this->proofDownloadFixture();

        $payload = $this->productionReviewPayload($fixture);

        $this->post(
            route('academy.payments.review'),
            $payload
        )->assertRedirect(
            route('academy.payments.index')
        );

        $this->postJson(
            route('academy.payments.review'),
            $payload
        )->assertUnprocessable();

        $this->assertDatabaseCount('academy_payments', 1);
    }

    private function authorizationWorkspaceFixture(): array
    {
        $fixture = $this->submissionFixture();

        $fixture['owner']->forceFill([
            'password' => Hash::make(
                'PaymentTestPassword123!'
            ),
        ])->save();

        $this->asReceiptOwner($fixture);

        return $fixture;
    }

    private function authorizationWorkspacePayload(
        array $fixture,
        array $overrides = []
    ): array {
        return array_merge(
            $fixture['grant_payload'],
            [
                'operation' => 'grant',
                'password' => 'PaymentTestPassword123!',
            ],
            $overrides
        );
    }

    public function test_authorization_workspace_owner_can_open(): void
    {
        $fixture = $this->authorizationWorkspaceFixture();

        $this->get(
            route('academy.payments.authorizations.index')
        )->assertOk()
            ->assertSee('Payment authorizations')
            ->assertSee('Authorization history')
            ->assertDontSee('123456789012');
    }

    public function test_authorization_workspace_admin_denied(): void
    {
        $this->loginAs('admin');

        $this->get(
            route('academy.payments.authorizations.index')
        )->assertForbidden();
    }

    public function test_authorization_workspace_coach_denied(): void
    {
        $this->loginAs('coach');

        $this->get(
            route('academy.payments.authorizations.index')
        )->assertForbidden();
    }

    public function test_authorization_workspace_requires_password(): void
    {
        $fixture = $this->authorizationWorkspaceFixture();

        $payload = $this->authorizationWorkspacePayload(
            $fixture,
            ['password' => 'incorrect-password']
        );

        $this->postJson(
            route('academy.payments.authorizations.change'),
            $payload
        )->assertUnprocessable()
            ->assertJsonValidationErrors('password');

        $this->assertDatabaseCount(
            'academy_payment_authorizations',
            1
        );
    }

    public function test_authorization_workspace_can_revoke(): void
    {
        $fixture = $this->authorizationWorkspaceFixture();

        $this->post(
            route('academy.payments.authorizations.change'),
            [
                'organization_id' => $this->academy->id,
                'operation' => 'revoke',
                'authorization_id' => $fixture['authorization_id'],
                'password' => 'PaymentTestPassword123!',
            ]
        )->assertRedirect(
            route('academy.payments.authorizations.index')
        );

        $this->assertDatabaseHas(
            'academy_payment_authorizations',
            [
                'id' => $fixture['authorization_id'],
                'is_active' => false,
            ]
        );

        $this->submitProof($fixture)->assertForbidden();
    }

    public function test_authorization_workspace_can_create_new_grant(): void
    {
        $fixture = $this->authorizationWorkspaceFixture();

        $this->post(
            route('academy.payments.authorizations.change'),
            [
                'organization_id' => $this->academy->id,
                'operation' => 'revoke',
                'authorization_id' => $fixture['authorization_id'],
                'password' => 'PaymentTestPassword123!',
            ]
        )->assertRedirect(
            route('academy.payments.authorizations.index')
        );

        $this->post(
            route('academy.payments.authorizations.change'),
            $this->authorizationWorkspacePayload($fixture)
        )->assertRedirect(
            route('academy.payments.authorizations.index')
        );

        $this->assertDatabaseCount(
            'academy_payment_authorizations',
            2
        );

        $this->assertDatabaseHas(
            'academy_payment_authorizations',
            [
                'invoice_id' => $fixture['invoice_id'],
                'payer_user_id' => $fixture['payer']->id,
                'is_active' => true,
            ]
        );
    }

    public function test_authorization_workspace_rejects_external_context(): void
    {
        $fixture = $this->authorizationWorkspaceFixture();

        $this->postJson(
            route('academy.payments.authorizations.change'),
            $this->authorizationWorkspacePayload(
                $fixture,
                [
                    'organization_id' => $this->academy->id + 999999,
                ]
            )
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_payment_authorizations',
            1
        );
    }

    public function test_authorization_workspace_rejects_invalid_validity(): void
    {
        $fixture = $this->authorizationWorkspaceFixture();

        $this->postJson(
            route('academy.payments.authorizations.change'),
            $this->authorizationWorkspacePayload(
                $fixture,
                ['valid_days' => 91]
            )
        )->assertUnprocessable()
            ->assertJsonValidationErrors('valid_days');
    }

    public function test_authorization_workspace_rejects_self_grant(): void
    {
        $fixture = $this->authorizationWorkspaceFixture();

        $this->postJson(
            route('academy.payments.authorizations.change'),
            $this->authorizationWorkspacePayload(
                $fixture,
                ['payer_id' => $fixture['owner']->id]
            )
        )->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_payment_authorizations',
            1
        );
    }

    public function test_authorization_workspace_rejects_duplicate_grant(): void
    {
        $fixture = $this->authorizationWorkspaceFixture();

        $this->postJson(
            route('academy.payments.authorizations.change'),
            $this->authorizationWorkspacePayload($fixture)
        )->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_payment_authorizations',
            1
        );
    }

    public function test_authorization_workspace_feature_locked(): void
    {
        $this->loginAs('owner');

        config([
            'organization.authorization_enabled' => false,
        ]);

        $this->get(
            route('academy.payments.authorizations.index')
        )->assertNotFound();
    }

    private function payerWorkspacePayload(
        array $fixture,
        array $overrides = []
    ): array {
        return array_merge([
            'organization_id' => $this->academy->id,
            'authorization_id' => $fixture['authorization_id'],
            'amount' => '20.00',
            'transferred_on' => $fixture['today'],
            'transfer_reference' => 'PAYER-'.Str::random(16),
            'proof' => UploadedFile::fake()->createWithContent(
                'receipt.png',
                base64_decode(
                    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aSioAAAAASUVORK5CYII='
                )
            ),
            'transfer_completed' => '1',
        ], $overrides);
    }

    public function test_payer_workspace_authorized_invoice(): void
    {
        $fixture = $this->submissionFixture();

        $this->actingAs($fixture['payer']);

        $this->get(route('academy.payer.index'))
            ->assertOk()
            ->assertSee('Authorized invoices')
            ->assertSee('180.00')
            ->assertSee('Submit payment proof')
            ->assertDontSee('123456789012');
    }

    public function test_payer_workspace_unrelated_account_has_no_invoice(): void
    {
        $fixture = $this->submissionFixture();

        $this->actingAs(
            User::factory()->create()
        );

        $this->get(route('academy.payer.index'))
            ->assertOk()
            ->assertSee('No active payment authorizations.')
            ->assertSee('No payment history.');
    }

    public function test_payer_workspace_can_submit_proof(): void
    {
        $fixture = $this->submissionFixture();

        $this->actingAs($fixture['payer']);

        $payload = $this->payerWorkspacePayload($fixture);

        $this->post(
            route('academy.payer.submit'),
            $payload
        )->assertRedirect(route('academy.payer.index'));

        $this->assertDatabaseHas('academy_payment_submissions', [
            'organization_id' => $this->academy->id,
            'invoice_id' => $fixture['invoice_id'],
            'submitted_by' => $fixture['payer']->id,
            'amount_minor' => 2000,
            'status' => 'pending',
        ]);

        $this->assertDatabaseCount('academy_payments', 0);

        $this->get(route('academy.payer.index'))
            ->assertOk()
            ->assertSee('A payment is awaiting recipient verification.')
            ->assertSee($payload['transfer_reference']);
    }

    public function test_payer_workspace_requires_acknowledgement(): void
    {
        $fixture = $this->submissionFixture();

        $this->actingAs($fixture['payer']);

        $payload = $this->payerWorkspacePayload($fixture);

        unset($payload['transfer_completed']);

        $this->postJson(
            route('academy.payer.submit'),
            $payload
        )->assertUnprocessable()
            ->assertJsonValidationErrors('transfer_completed');

        $this->assertDatabaseCount('academy_payment_submissions', 0);
    }

    public function test_payer_workspace_rejects_invalid_money(): void
    {
        $fixture = $this->submissionFixture();

        $this->actingAs($fixture['payer']);

        $this->postJson(
            route('academy.payer.submit'),
            $this->payerWorkspacePayload($fixture, [
                'amount' => '20.001',
            ])
        )->assertUnprocessable()
            ->assertJsonValidationErrors('amount');
    }

    public function test_payer_workspace_rejects_unrelated_account(): void
    {
        $fixture = $this->submissionFixture();

        $this->actingAs(
            User::factory()->create()
        );

        $this->postJson(
            route('academy.payer.submit'),
            $this->payerWorkspacePayload($fixture)
        )->assertForbidden();

        $this->assertDatabaseCount('academy_payment_submissions', 0);
    }

    public function test_payer_workspace_rejects_external_organization(): void
    {
        $fixture = $this->submissionFixture();

        $this->actingAs($fixture['payer']);

        $this->postJson(
            route('academy.payer.submit'),
            $this->payerWorkspacePayload($fixture, [
                'organization_id' => $this->academy->id + 999999,
            ])
        )->assertForbidden();
    }

    public function test_payer_workspace_hides_revoked_grant(): void
    {
        $fixture = $this->submissionFixture();

        DB::table('academy_payment_authorizations')
            ->where('id', $fixture['authorization_id'])
            ->update([
                'is_active' => false,
                'revoked_at_utc' => now('UTC'),
            ]);

        $this->actingAs($fixture['payer']);

        $this->get(route('academy.payer.index'))
            ->assertOk()
            ->assertSee('No active payment authorizations.');

        $this->postJson(
            route('academy.payer.submit'),
            $this->payerWorkspacePayload($fixture)
        )->assertForbidden();
    }

    public function test_payer_workspace_hides_expired_grant(): void
    {
        $fixture = $this->submissionFixture();

        DB::table('academy_payment_authorizations')
            ->where('id', $fixture['authorization_id'])
            ->update([
                'expires_at_utc' => now('UTC')->subMinute(),
            ]);

        $this->actingAs($fixture['payer']);

        $this->get(route('academy.payer.index'))
            ->assertOk()
            ->assertSee('No active payment authorizations.');
    }

    public function test_payer_workspace_history_survives_revocation(): void
    {
        $fixture = $this->submissionFixture();

        $this->actingAs($fixture['payer']);

        $payload = $this->payerWorkspacePayload($fixture);

        $this->post(
            route('academy.payer.submit'),
            $payload
        )->assertRedirect(route('academy.payer.index'));

        DB::table('academy_payment_authorizations')
            ->where('id', $fixture['authorization_id'])
            ->update([
                'is_active' => false,
                'revoked_at_utc' => now('UTC'),
            ]);

        $this->get(route('academy.payer.index'))
            ->assertOk()
            ->assertSee('No active payment authorizations.')
            ->assertSee($payload['transfer_reference'])
            ->assertSee('Download payment proof');
    }

    public function test_payer_workspace_history_is_private(): void
    {
        $fixture = $this->submissionFixture();

        $this->actingAs($fixture['payer']);

        $payload = $this->payerWorkspacePayload($fixture);

        $this->post(
            route('academy.payer.submit'),
            $payload
        )->assertRedirect(route('academy.payer.index'));

        $this->actingAs(
            User::factory()->create()
        );

        $this->get(route('academy.payer.index'))
            ->assertOk()
            ->assertDontSee($payload['transfer_reference'])
            ->assertSee('No payment history.');
    }

    public function test_payer_workspace_requires_authentication(): void
    {
        $this->get(route('academy.payer.index'))
            ->assertRedirect();
    }

    public function test_payer_workspace_feature_locked(): void
    {
        $fixture = $this->submissionFixture();

        $this->actingAs($fixture['payer']);

        config([
            'organization.authorization_enabled' => false,
        ]);

        $this->get(route('academy.payer.index'))
            ->assertNotFound();
    }

    public function test_payer_workspace_platform_context_denied(): void
    {
        $fixture = $this->submissionFixture();

        $this->actingAs($fixture['payer'])
            ->withSession([
                '1ma.platform_context' => [
                    'user_id' => $fixture['payer']->id,
                ],
            ]);

        $this->get(route('academy.payer.index'))
            ->assertForbidden();
    }

    private function bankAccessFixture(): array
    {
        $fixture = $this->submissionFixture();

        $fixture['payer']->forceFill([
            'password' => Hash::make(
                'BankAccessTest123!'
            ),
        ])->save();

        $this->actingAs($fixture['payer']);

        return $fixture;
    }

    private function bankAccessPayload(
        array $fixture,
        array $overrides = []
    ): array {
        return array_merge([
            'organization_id' => $this->academy->id,
            'authorization_id' => $fixture['authorization_id'],
            'password' => 'BankAccessTest123!',
        ], $overrides);
    }

    public function test_bank_access_authorized_payer(): void
    {
        $fixture = $this->bankAccessFixture();

        $bank = ReceivingBankAccount::query()
            ->findOrFail($fixture['bank_id']);

        $response = $this->post(
            route('academy.payer.bank-details'),
            $this->bankAccessPayload($fixture)
        );

        $response->assertOk()
            ->assertSee($bank->account_number)
            ->assertSee($bank->account_holder)
            ->assertHeader('X-Frame-Options', 'DENY');

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );

        $this->assertDatabaseHas(
            'academy_payment_bank_access_logs',
            [
                'organization_id' => $this->academy->id,
                'authorization_id' => $fixture['authorization_id'],
                'actor_id' => $fixture['payer']->id,
                'receiving_bank_account_id' => $bank->id,
            ]
        );

        $this->assertDatabaseCount(
            'academy_payment_bank_access_logs',
            1
        );
    }

    public function test_bank_access_requires_correct_password(): void
    {
        $fixture = $this->bankAccessFixture();

        $this->postJson(
            route('academy.payer.bank-details'),
            $this->bankAccessPayload($fixture, [
                'password' => 'wrong-password',
            ])
        )->assertUnprocessable()
            ->assertJsonValidationErrors('password');

        $this->assertDatabaseCount(
            'academy_payment_bank_access_logs',
            0
        );
    }

    public function test_bank_access_wrong_payer_denied(): void
    {
        $fixture = $this->bankAccessFixture();

        $other = User::factory()->create([
            'password' => Hash::make(
                'BankAccessTest123!'
            ),
        ]);

        $this->actingAs($other);

        $this->postJson(
            route('academy.payer.bank-details'),
            $this->bankAccessPayload($fixture)
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_payment_bank_access_logs',
            0
        );
    }

    public function test_bank_access_wrong_organization_denied(): void
    {
        $fixture = $this->bankAccessFixture();

        $this->postJson(
            route('academy.payer.bank-details'),
            $this->bankAccessPayload($fixture, [
                'organization_id' => $this->academy->id + 999999,
            ])
        )->assertForbidden();
    }

    public function test_bank_access_revoked_grant_denied(): void
    {
        $fixture = $this->bankAccessFixture();

        DB::table('academy_payment_authorizations')
            ->where('id', $fixture['authorization_id'])
            ->update([
                'is_active' => false,
                'revoked_at_utc' => now('UTC'),
            ]);

        $this->postJson(
            route('academy.payer.bank-details'),
            $this->bankAccessPayload($fixture)
        )->assertForbidden();
    }

    public function test_bank_access_expired_grant_denied(): void
    {
        $fixture = $this->bankAccessFixture();

        DB::table('academy_payment_authorizations')
            ->where('id', $fixture['authorization_id'])
            ->update([
                'expires_at_utc' => now('UTC')->subMinute(),
            ]);

        $this->postJson(
            route('academy.payer.bank-details'),
            $this->bankAccessPayload($fixture)
        )->assertForbidden();
    }

    public function test_bank_access_disabled_bank_denied(): void
    {
        $fixture = $this->bankAccessFixture();

        DB::table('receiving_bank_accounts')
            ->where('id', $fixture['bank_id'])
            ->update(['is_active' => false]);

        $this->postJson(
            route('academy.payer.bank-details'),
            $this->bankAccessPayload($fixture)
        )->assertForbidden();
    }

    public function test_bank_access_inactive_recipient_denied(): void
    {
        $fixture = $this->bankAccessFixture();

        $fixture['owner']->forceFill([
            'is_active' => false,
        ])->save();

        $this->postJson(
            route('academy.payer.bank-details'),
            $this->bankAccessPayload($fixture)
        )->assertForbidden();
    }

    public function test_bank_access_pending_payment_blocks_new_transfer(): void
    {
        $fixture = $this->bankAccessFixture();

        $this->post(
            route('academy.payer.submit'),
            $this->payerWorkspacePayload($fixture)
        )->assertRedirect(route('academy.payer.index'));

        $this->postJson(
            route('academy.payer.bank-details'),
            $this->bankAccessPayload($fixture)
        )->assertUnprocessable()
            ->assertJsonValidationErrors('payment');

        $this->assertDatabaseCount(
            'academy_payment_bank_access_logs',
            0
        );
    }

    public function test_bank_access_paid_invoice_denied(): void
    {
        $fixture = $this->bankAccessFixture();

        DB::table('academy_invoices')
            ->where('id', $fixture['invoice_id'])
            ->update(['status' => 'paid']);

        $this->postJson(
            route('academy.payer.bank-details'),
            $this->bankAccessPayload($fixture)
        )->assertForbidden();
    }

    public function test_bank_access_platform_context_denied(): void
    {
        $fixture = $this->bankAccessFixture();

        $this->withSession([
            '1ma.platform_context' => [
                'user_id' => $fixture['payer']->id,
            ],
        ]);

        $this->postJson(
            route('academy.payer.bank-details'),
            $this->bankAccessPayload($fixture)
        )->assertForbidden();
    }

    public function test_bank_access_feature_locked(): void
    {
        $fixture = $this->bankAccessFixture();

        config([
            'organization.authorization_enabled' => false,
        ]);

        $this->postJson(
            route('academy.payer.bank-details'),
            $this->bankAccessPayload($fixture)
        )->assertNotFound();
    }

    public function test_bank_access_sensitive_fields_not_in_audit_schema(): void
    {
        $columns = Schema::getColumnListing(
            'academy_payment_bank_access_logs'
        );

        foreach ([
            'password',
            'account_number',
            'account_holder',
            'bank_account_snapshot',
        ] as $column) {
            $this->assertNotContains($column, $columns);
        }
    }

    public function test_bank_access_audit_unavailable_fails_closed(): void
    {
        $fixture = $this->bankAccessFixture();

        Schema::drop(
            'academy_payment_bank_access_logs'
        );

        try {
            $this->postJson(
                route('academy.payer.bank-details'),
                $this->bankAccessPayload($fixture)
            )->assertStatus(503);
        } finally {
            $migration = require database_path(
                'migrations/2026_12_28_126000_create_payment_bank_access_logs.php'
            );

            $migration->up();
        }
    }

    public function test_bank_access_full_incoming_payment_flow(): void
    {
        $fixture = $this->bankAccessFixture();

        $this->post(
            route('academy.payer.bank-details'),
            $this->bankAccessPayload($fixture)
        )->assertOk();

        $payload = $this->payerWorkspacePayload($fixture);

        $this->post(
            route('academy.payer.submit'),
            $payload
        )->assertRedirect(route('academy.payer.index'));

        $submissionId = (int) DB::table('academy_payment_submissions')
            ->where('organization_id', $this->academy->id)
            ->where('invoice_id', $fixture['invoice_id'])
            ->where('submitted_by', $fixture['payer']->id)
            ->value('id');

        $this->assertGreaterThan(0, $submissionId);

        $this->assertDatabaseCount('academy_payments', 0);

        $this->asReceiptOwner($fixture);

        $this->get(route('academy.payments.index'))
            ->assertOk()
            ->assertSee($payload['transfer_reference']);

        $this->get(route('academy.payments.proof.download', [
            'organizationId' => $this->academy->id,
            'submissionId' => $submissionId,
        ]))->assertOk();

        $this->post(
            '/__tests/payment-receipt/confirm',
            array_merge(
                $this->reviewPayload($fixture, $submissionId),
                ['submission_id' => $submissionId]
            )
        )->assertSuccessful();

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $submissionId,
                'status' => 'confirmed',
            ]
        );

        $this->actingAs($fixture['payer']);

        $this->get(route('academy.payer.index'))
            ->assertOk()
            ->assertSee('160.00')
            ->assertSee($payload['transfer_reference']);

        $this->assertDatabaseCount('academy_payments', 1);
    }

    private function incomingReconciliationFixture(): array
    {
        $f = $this->submissionFixture();

        $this->submitProof($f)->assertSuccessful();

        $submission = DB::table(
            'academy_payment_submissions'
        )->where('organization_id', $this->academy->id)
            ->where('invoice_id', $f['invoice_id'])
            ->where('status', 'pending')
            ->first();

        $this->assertNotNull($submission);

        $f['submission_id'] = (int) $submission->id;

        $this->registerReceiptAcceptanceRoutes();

        $this->asReceiptOwner($f);

        $this->postJson('/__tests/payment-receipt/issue', [
            'organization_id' => $this->academy->id,
            'submission_id' => $f['submission_id'],
            'issue_code' => 'wrong_amount',
            'actual_amount' => 1200,
            'remarks' => 'Bank statement confirms partial receipt.',
        ])->assertSuccessful();

        Route::middleware([
            'web',
            'auth',
            EnsureAcademySettingsEnabled::class,
        ])->post(
            '/__tests/incoming-reconciliation',
            function (Request $request) {
                try {
                    $id = app(
                        AcademyPaymentReceiptService::class
                    )->confirm(
                        $request,
                        (int) $request->input('organization_id'),
                        (int) $request->input('submission_id'),
                        (int) $request->input('actual_amount'),
                        $request->input('received_on'),
                        $request->input('bank_reference'),
                        $request->input('remarks'),
                        true,
                        $request->boolean('final_settlement_verified')
                    );

                    return response()->json(['payment_id' => $id]);
                } catch (\DomainException|\InvalidArgumentException $e) {
                    return response()->json([
                        'message' => $e->getMessage(),
                    ], 422);
                }
            }
        );

        return $f;
    }

    private function incomingReconciliationRequest(
        array $f,
        array $overrides = []
    ): TestResponse {
        $this->asReceiptOwner($f);

        return $this->postJson(
            '/__tests/incoming-reconciliation',
            array_merge([
                'organization_id' => $this->academy->id,
                'submission_id' => $f['submission_id'],
                'actual_amount' => 1200,
                'received_on' => $f['today'],
                'bank_reference' => 'RECON-'.Str::random(16),
                'remarks' => 'Final bank settlement personally verified.',
                'final_settlement_verified' => true,
            ], $overrides)
        );
    }

    public function test_incoming_reconciliation_credits_verified_actual_amount(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->incomingReconciliationRequest($f)
            ->assertSuccessful()
            ->assertJsonStructure(['payment_id']);

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $f['submission_id'],
                'status' => 'confirmed',
                'amount_minor' => 2000,
                'actual_received_minor' => 1200,
            ]
        );

        $this->assertDatabaseHas(
            'academy_payments',
            [
                'organization_id' => $this->academy->id,
                'amount_minor' => 1200,
            ]
        );

        $this->assertDatabaseHas(
            'academy_payment_receipt_events',
            [
                'submission_id' => $f['submission_id'],
                'previous_status' => 'disputed',
                'new_status' => 'confirmed',
                'actual_received_minor' => 1200,
            ]
        );
    }

    public function test_incoming_reconciliation_requires_final_acknowledgement(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->incomingReconciliationRequest($f, [
            'final_settlement_verified' => false,
        ])->assertUnprocessable()
            ->assertJsonPath(
                'message',
                'Final bank settlement must be verified.'
            );

        $this->assertDatabaseCount('academy_payments', 0);

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $f['submission_id'],
                'status' => 'disputed',
                'actual_received_minor' => 1200,
            ]
        );
    }

    public function test_incoming_reconciliation_cannot_inflate_receipt(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->incomingReconciliationRequest($f, [
            'actual_amount' => 1500,
        ])->assertUnprocessable();

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_incoming_reconciliation_cannot_reduce_receipt(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->incomingReconciliationRequest($f, [
            'actual_amount' => 1000,
        ])->assertUnprocessable();

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_incoming_reconciliation_requires_remarks(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->incomingReconciliationRequest($f, [
            'remarks' => '   ',
        ])->assertUnprocessable();

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_incoming_reconciliation_cannot_confirm_twice(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->incomingReconciliationRequest($f)
            ->assertSuccessful();

        $this->incomingReconciliationRequest($f)
            ->assertUnprocessable();

        $this->assertDatabaseCount('academy_payments', 1);
    }

    public function test_incoming_reconciliation_rejects_tampered_proof(): void
    {
        $f = $this->incomingReconciliationFixture();

        $path = DB::table(
            'academy_payment_submissions'
        )->where('id', $f['submission_id'])
            ->value('proof_path');

        $this->assertNotEmpty($path);

        Storage::disk('local')
            ->put($path, 'Modified payment proof');

        $this->incomingReconciliationRequest($f)
            ->assertUnprocessable();

        $this->assertDatabaseCount('academy_payments', 0);

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $f['submission_id'],
                'status' => 'disputed',
            ]
        );
    }

    public function test_incoming_reconciliation_rejects_missing_proof(): void
    {
        $f = $this->incomingReconciliationFixture();

        $path = DB::table(
            'academy_payment_submissions'
        )->where('id', $f['submission_id'])
            ->value('proof_path');

        Storage::disk('local')
            ->delete($path);

        $this->incomingReconciliationRequest($f)
            ->assertUnprocessable();

        $this->assertDatabaseCount('academy_payments', 0);
    }

    private function incomingProductionReconciliation(
        array $f,
        array $overrides = []
    ): TestResponse {
        $this->asReceiptOwner($f);

        return $this->postJson(
            route('academy.payments.review'),
            array_merge([
                'organization_id' => $this->academy->id,
                'submission_id' => $f['submission_id'],
                'operation' => 'reconcile',
                'actual_amount' => '12.00',
                'received_on' => $f['today'],
                'bank_reference' => 'RECON-'.Str::random(16),
                'remarks' => 'Actual bank settlement verified.',
                'receipt_verified' => true,
                'final_settlement_verified' => true,
            ], $overrides)
        );
    }

    public function test_incoming_production_reconciliation_success(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->incomingProductionReconciliation($f)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('academy_payments', [
            'organization_id' => $this->academy->id,
            'amount_minor' => 1200,
        ]);

        $this->assertDatabaseHas('academy_payment_submissions', [
            'id' => $f['submission_id'],
            'status' => 'confirmed',
            'amount_minor' => 2000,
            'actual_received_minor' => 1200,
        ]);

        $this->assertDatabaseHas('academy_payment_receipt_events', [
            'submission_id' => $f['submission_id'],
            'previous_status' => 'disputed',
            'new_status' => 'confirmed',
            'actual_received_minor' => 1200,
        ]);
    }

    public function test_incoming_production_reconciliation_requires_final_acknowledgement(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->incomingProductionReconciliation($f, [
            'final_settlement_verified' => false,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('final_settlement_verified');

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_incoming_production_reconciliation_requires_receipt_acknowledgement(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->incomingProductionReconciliation($f, [
            'receipt_verified' => false,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('receipt_verified');

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_incoming_production_reconciliation_rejects_fractional_minor_units(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->incomingProductionReconciliation($f, [
            'actual_amount' => '12.001',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('actual_amount');

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_incoming_production_reconciliation_rejects_inflated_amount(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->incomingProductionReconciliation($f, [
            'actual_amount' => '15.00',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('reconciliation');

        $this->assertDatabaseCount('academy_payments', 0);

        $this->assertDatabaseHas('academy_payment_submissions', [
            'id' => $f['submission_id'],
            'status' => 'disputed',
            'actual_received_minor' => 1200,
        ]);
    }

    public function test_incoming_production_reconciliation_rejects_duplicate(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->incomingProductionReconciliation($f)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->incomingProductionReconciliation($f)
            ->assertUnprocessable();

        $this->assertDatabaseCount('academy_payments', 1);
    }

    public function test_incoming_production_reconciliation_rejects_tampered_proof(): void
    {
        $f = $this->incomingReconciliationFixture();

        $path = DB::table(
            'academy_payment_submissions'
        )->where('id', $f['submission_id'])
            ->value('proof_path');

        $this->assertNotEmpty($path);

        Storage::disk('local')
            ->put($path, 'Tampered reconciliation proof');

        $this->incomingProductionReconciliation($f)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reconciliation');

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_incoming_production_reconciliation_requires_remarks(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->incomingProductionReconciliation($f, [
            'remarks' => '',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('remarks');

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_incoming_production_reconciliation_rejects_external_organization(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->incomingProductionReconciliation($f, [
            'organization_id' => $this->academy->id + 999999,
        ])->assertForbidden();

        $this->assertDatabaseCount('academy_payments', 0);

        $this->assertDatabaseHas('academy_payment_submissions', [
            'id' => $f['submission_id'],
            'status' => 'disputed',
            'actual_received_minor' => 1200,
        ]);
    }

    public function test_incoming_reconciliation_workspace_recipient_can_settle(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->asReceiptOwner($f);

        $this->get(route('academy.payments.index'))
            ->assertOk()
            ->assertSee('Incoming payment reconciliation')
            ->assertSee(
                'incoming-reconciliation-'.$f['submission_id'],
                false
            )
            ->assertSee('Confirm reconciled receipt')
            ->assertSee('name="final_settlement_verified"', false)
            ->assertSee('name="receipt_verified"', false)
            ->assertSee('name="actual_amount"', false)
            ->assertSee(
                route('academy.payments.proof.download', [
                    $this->academy->id,
                    $f['submission_id'],
                ]),
                false
            );
    }

    public function test_incoming_reconciliation_workspace_unknown_cannot_settle(): void
    {
        $f = $this->incomingReconciliationFixture();

        DB::table(
            'academy_payment_submissions'
        )->where(
            'organization_id',
            $this->academy->id
        )->where(
            'id',
            $f['submission_id']
        )->update([
            'actual_received_minor' => null,
        ]);

        $this->asReceiptOwner($f);

        $this->get(route('academy.payments.index'))
            ->assertOk()
            ->assertSee('Further verification is required before settlement.')
            ->assertDontSee('Confirm reconciled receipt');

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_incoming_reconciliation_workspace_confirmed_is_removed(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->incomingProductionReconciliation($f)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->asReceiptOwner($f);

        $this->get(route('academy.payments.index'))
            ->assertOk()
            ->assertDontSee(
                'incoming-reconciliation-'.$f['submission_id'],
                false
            )
            ->assertDontSee('Confirm reconciled receipt');

        $this->assertDatabaseCount('academy_payments', 1);
    }

    public function test_incoming_reconciliation_workspace_does_not_expose_proof_path(): void
    {
        $f = $this->incomingReconciliationFixture();

        $path = DB::table(
            'academy_payment_submissions'
        )->where(
            'id',
            $f['submission_id']
        )->value('proof_path');

        $this->assertNotEmpty($path);

        $this->asReceiptOwner($f);

        $this->get(route('academy.payments.index'))
            ->assertOk()
            ->assertDontSee($path, false);
    }

    private function incomingReassessment(
        array $fixture,
        array $overrides = []
    ) {
        $this->asReceiptOwner($fixture);

        $amount = (int) DB::table(
            'academy_payment_submissions'
        )->where(
            'id',
            $fixture['submission_id']
        )->value('actual_received_minor');

        return $this->post(
            route('academy.payments.review'),
            array_merge([
                'organization_id' => $this->academy->id,
                'submission_id' => $fixture['submission_id'],
                'operation' => 'issue',
                'actual_amount' => number_format(
                    $amount / 100,
                    2,
                    '.',
                    ''
                ),
                'issue_code' => 'wrong_amount',
                'remarks' => 'Bank receipt reassessed.',
            ], $overrides),
            ['Accept' => 'application/json']
        );
    }

    public function test_incoming_reassessment_updates_dispute_without_credit(): void
    {
        $f = $this->incomingReconciliationFixture();

        $amount = (int) DB::table(
            'academy_payment_submissions'
        )->where(
            'id',
            $f['submission_id']
        )->value('actual_received_minor');

        $updatedAmount = $amount + 100;

        $this->incomingReassessment($f, [
            'actual_amount' => number_format(
                $updatedAmount / 100,
                2,
                '.',
                ''
            ),
        ])->assertRedirect();

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $f['submission_id'],
                'status' => 'disputed',
                'actual_received_minor' => $updatedAmount,
                'review_reason' => 'Bank receipt reassessed.',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payment_receipt_events',
            [
                'submission_id' => $f['submission_id'],
                'event_type' => 'issue_reported',
                'previous_status' => 'disputed',
                'new_status' => 'disputed',
                'actual_received_minor' => $updatedAmount,
            ]
        );

        $this->assertDatabaseCount('academy_payments', 0);
        $this->assertDatabaseCount('academy_payment_allocations', 0);
    }

    public function test_incoming_reassessment_cannot_reset_positive_receipt(): void
    {
        $f = $this->incomingReconciliationFixture();

        $before = DB::table(
            'academy_payment_submissions'
        )->where(
            'id',
            $f['submission_id']
        )->first();

        $this->incomingReassessment($f, [
            'actual_amount' => '0.00',
            'issue_code' => 'not_received',
        ])->assertUnprocessable();

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $f['submission_id'],
                'status' => 'disputed',
                'actual_received_minor' => $before->actual_received_minor,
            ]
        );

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_incoming_reassessment_cannot_reset_receipt_to_unknown(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->incomingReassessment($f, [
            'actual_amount' => null,
        ])->assertUnprocessable();

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_incoming_reassessment_rejects_inconsistent_issue(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->incomingReassessment($f, [
            'issue_code' => 'not_received',
        ])->assertUnprocessable();

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_incoming_reassessment_confirmed_receipt_cannot_change(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->incomingProductionReconciliation($f)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->incomingReassessment($f)
            ->assertUnprocessable();

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $f['submission_id'],
                'status' => 'confirmed',
            ]
        );

        $this->assertDatabaseCount('academy_payments', 1);
    }

    public function test_incoming_reassessment_workspace_contains_form(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->asReceiptOwner($f);

        $this->get(route('academy.payments.index'))
            ->assertOk()
            ->assertSee('Reassess payment issue')
            ->assertSee('Save reassessment');
    }

    public function test_incoming_reassessment_event_failure_rolls_back(): void
    {
        $f = $this->incomingReconciliationFixture();

        $before = DB::table(
            'academy_payment_submissions'
        )->where(
            'id',
            $f['submission_id']
        )->first();

        $events = DB::table(
            'academy_payment_receipt_events'
        )->count();

        AcademyPaymentReceiptEvent::creating(
            function (): never {
                throw new \DomainException(
                    'Simulated reassessment event failure.'
                );
            }
        );

        $this->incomingReassessment($f)
            ->assertUnprocessable();

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $f['submission_id'],
                'status' => 'disputed',
                'actual_received_minor' => $before->actual_received_minor,
                'review_reason' => $before->review_reason,
            ]
        );

        $this->assertDatabaseCount(
            'academy_payment_receipt_events',
            $events
        );

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_incoming_retry_safety_dispute_cannot_be_bypassed(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->submitProof($f)
            ->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_payment_submissions',
            1
        );

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_incoming_retry_safety_positive_receipt_blocks_replacement(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->submitProof($f, [
            'previous_submission_id' => $f['submission_id'],
        ])->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_payment_submissions',
            1
        );

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_incoming_retry_safety_unknown_receipt_blocks_replacement(): void
    {
        $f = $this->incomingReconciliationFixture();

        DB::table('academy_payment_submissions')
            ->where('organization_id', $this->academy->id)
            ->where('id', $f['submission_id'])
            ->update([
                'actual_received_minor' => null,
                'issue_code' => 'not_received',
            ]);

        $this->submitProof($f, [
            'previous_submission_id' => $f['submission_id'],
        ])->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_payment_submissions',
            1
        );
    }

    public function test_incoming_retry_safety_wrong_account_blocks_replacement(): void
    {
        $f = $this->incomingReconciliationFixture();

        DB::table('academy_payment_submissions')
            ->where('organization_id', $this->academy->id)
            ->where('id', $f['submission_id'])
            ->update([
                'actual_received_minor' => 0,
                'issue_code' => 'wrong_account',
            ]);

        $this->submitProof($f, [
            'previous_submission_id' => $f['submission_id'],
        ])->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_payment_submissions',
            1
        );
    }

    public function test_incoming_retry_safety_proof_correction_cannot_change_amount(): void
    {
        $f = $this->incomingReconciliationFixture();

        DB::table('academy_payment_submissions')
            ->where('organization_id', $this->academy->id)
            ->where('id', $f['submission_id'])
            ->update([
                'actual_received_minor' => 0,
                'issue_code' => 'wrong_proof',
            ]);

        $this->submitProof($f, [
            'previous_submission_id' => $f['submission_id'],
            'amount' => 1000,
        ])->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_payment_submissions',
            1
        );
    }

    public function test_incoming_retry_safety_rejected_retry_preserves_original_proof(): void
    {
        $f = $this->incomingReconciliationFixture();

        $path = DB::table('academy_payment_submissions')
            ->where('id', $f['submission_id'])
            ->value('proof_path');

        Storage::disk('local')->assertExists($path);

        $this->submitProof($f, [
            'previous_submission_id' => $f['submission_id'],
        ])->assertUnprocessable();

        Storage::disk('local')->assertExists($path);

        $this->assertCount(
            1,
            Storage::disk('local')->allFiles('payment-proofs')
        );
    }

    public function test_incoming_retry_safety_settled_dispute_allows_remaining_payment(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->incomingProductionReconciliation($f)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->submitProof($f, [
            'amount' => 800,
        ])->assertSuccessful();

        $this->assertDatabaseCount(
            'academy_payment_submissions',
            2
        );

        $this->assertDatabaseCount('academy_payments', 1);
    }

    public function test_incoming_bank_dispute_safety_positive_receipt(): void
    {
        $fixture = $this->bankAccessFixture();

        $this->post(
            route('academy.payer.submit'),
            $this->payerWorkspacePayload($fixture)
        )->assertRedirect(route('academy.payer.index'));

        $submission = DB::table(
            'academy_payment_submissions'
        )->where(
            'organization_id',
            $this->academy->id
        )->where(
            'status',
            'pending'
        )->sole();

        $updated = DB::table(
            'academy_payment_submissions'
        )->where(
            'organization_id',
            $this->academy->id
        )->where(
            'id',
            $submission->id
        )->update([
            'status' => 'disputed',
            'actual_received_minor' => 1200,
            'issue_code' => 'wrong_amount',
            'review_reason' => 'Unresolved transfer dispute.',
        ]);

        $this->assertSame(1, $updated);

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $submission->id,
                'organization_id' => $this->academy->id,
                'status' => 'disputed',
                'actual_received_minor' => 1200,
            ]
        );

        $this->postJson(
            route('academy.payer.bank-details'),
            $this->bankAccessPayload($fixture)
        )->assertUnprocessable()
            ->assertJsonValidationErrors('payment');

        $this->assertDatabaseCount(
            'academy_payment_bank_access_logs',
            0
        );
    }

    public function test_incoming_bank_dispute_safety_unknown_receipt(): void
    {
        $fixture = $this->bankAccessFixture();

        $this->post(
            route('academy.payer.submit'),
            $this->payerWorkspacePayload($fixture)
        )->assertRedirect(route('academy.payer.index'));

        $submission = DB::table(
            'academy_payment_submissions'
        )->where(
            'organization_id',
            $this->academy->id
        )->where(
            'status',
            'pending'
        )->sole();

        $updated = DB::table(
            'academy_payment_submissions'
        )->where(
            'organization_id',
            $this->academy->id
        )->where(
            'id',
            $submission->id
        )->update([
            'status' => 'disputed',
            'actual_received_minor' => null,
            'issue_code' => 'not_received',
            'review_reason' => 'Unresolved transfer dispute.',
        ]);

        $this->assertSame(1, $updated);

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $submission->id,
                'organization_id' => $this->academy->id,
                'status' => 'disputed',
                'actual_received_minor' => null,
            ]
        );

        $this->postJson(
            route('academy.payer.bank-details'),
            $this->bankAccessPayload($fixture)
        )->assertUnprocessable()
            ->assertJsonValidationErrors('payment');

        $this->assertDatabaseCount(
            'academy_payment_bank_access_logs',
            0
        );
    }

    public function test_incoming_bank_dispute_safety_zero_receipt(): void
    {
        $fixture = $this->bankAccessFixture();

        $this->post(
            route('academy.payer.submit'),
            $this->payerWorkspacePayload($fixture)
        )->assertRedirect(route('academy.payer.index'));

        $submission = DB::table(
            'academy_payment_submissions'
        )->where(
            'organization_id',
            $this->academy->id
        )->where(
            'status',
            'pending'
        )->sole();

        $updated = DB::table(
            'academy_payment_submissions'
        )->where(
            'organization_id',
            $this->academy->id
        )->where(
            'id',
            $submission->id
        )->update([
            'status' => 'disputed',
            'actual_received_minor' => 0,
            'issue_code' => 'not_received',
            'review_reason' => 'Unresolved transfer dispute.',
        ]);

        $this->assertSame(1, $updated);

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $submission->id,
                'organization_id' => $this->academy->id,
                'status' => 'disputed',
                'actual_received_minor' => 0,
            ]
        );

        $this->postJson(
            route('academy.payer.bank-details'),
            $this->bankAccessPayload($fixture)
        )->assertUnprocessable()
            ->assertJsonValidationErrors('payment');

        $this->assertDatabaseCount(
            'academy_payment_bank_access_logs',
            0
        );
    }

    public function test_incoming_bank_dispute_safety_reconciliation_event_rollback(): void
    {
        $f = $this->incomingReconciliationFixture();

        $before = DB::table('academy_payment_submissions')
            ->where('organization_id', $this->academy->id)
            ->where('id', $f['submission_id'])
            ->sole();

        $invoice = DB::table('academy_invoices')
            ->where('organization_id', $this->academy->id)
            ->where('id', $f['invoice_id'])
            ->sole();

        $events = DB::table(
            'academy_payment_receipt_events'
        )->count();

        AcademyPaymentReceiptEvent::creating(
            function (): never {
                throw new \DomainException(
                    'Simulated reconciliation event failure.'
                );
            }
        );

        $this->incomingProductionReconciliation($f)
            ->assertUnprocessable();

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $f['submission_id'],
                'status' => 'disputed',
                'actual_received_minor' => $before->actual_received_minor,
                'review_reason' => $before->review_reason,
            ]
        );

        $this->assertDatabaseHas(
            'academy_invoices',
            [
                'id' => $f['invoice_id'],
                'status' => $invoice->status,
            ]
        );

        $this->assertDatabaseCount('academy_payments', 0);

        $this->assertDatabaseCount(
            'academy_payment_allocations',
            0
        );

        $this->assertDatabaseCount(
            'academy_payment_receipt_events',
            $events
        );

        Storage::disk('local')->assertExists(
            $before->proof_path
        );
    }

    public function test_incoming_reconciliation_audit_integrity_rollback(): void
    {
        $f = $this->incomingReconciliationFixture();

        $before = DB::table('academy_payment_submissions')
            ->where('organization_id', $this->academy->id)
            ->where('id', $f['submission_id'])
            ->sole();

        $invoice = DB::table('academy_invoices')
            ->where('organization_id', $this->academy->id)
            ->where('id', $f['invoice_id'])
            ->sole();

        $events = DB::table(
            'academy_payment_receipt_events'
        )->count();

        $auditCount = AuditLog::query()->count();

        AuditLog::creating(
            function (): never {
                throw new \DomainException(
                    'Simulated reconciliation audit failure.'
                );
            }
        );

        $this->incomingProductionReconciliation($f)
            ->assertUnprocessable();

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $f['submission_id'],
                'status' => 'disputed',
                'actual_received_minor' => $before->actual_received_minor,
                'review_reason' => $before->review_reason,
            ]
        );

        $this->assertDatabaseHas(
            'academy_invoices',
            [
                'id' => $f['invoice_id'],
                'status' => $invoice->status,
            ]
        );

        $this->assertDatabaseCount('academy_payments', 0);

        $this->assertDatabaseCount(
            'academy_payment_allocations',
            0
        );

        $this->assertDatabaseCount(
            'academy_payment_receipt_events',
            $events
        );

        Storage::disk('local')->assertExists(
            $before->proof_path
        );

        $this->assertSame(
            $auditCount,
            AuditLog::query()->count()
        );
    }

    public function test_incoming_reconciliation_audit_integrity_previous_status(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->incomingProductionReconciliation($f)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $audit = AuditLog::query()
            ->where('organization_id', $this->academy->id)
            ->where('module', 'payment_receipts')
            ->where('action', 'receipt_confirmed')
            ->sole();

        $old = $audit->getAttribute('old_values');
        $new = $audit->getAttribute('new_values');

        if (is_string($old)) {
            $old = json_decode(
                $old,
                true,
                512,
                JSON_THROW_ON_ERROR
            );
        }

        if (is_string($new)) {
            $new = json_decode(
                $new,
                true,
                512,
                JSON_THROW_ON_ERROR
            );
        }

        $this->assertIsArray($old);
        $this->assertIsArray($new);

        $this->assertSame('disputed', $old['status']);
        $this->assertSame('confirmed', $new['status']);

        $this->assertSame(
            $f['submission_id'],
            (int) $new['submission_id']
        );

        $this->assertSame(
            1200,
            (int) $new['actual_received_minor']
        );

        $this->assertDatabaseCount(
            'academy_payments',
            1
        );

        $this->assertDatabaseHas(
            'academy_payment_receipt_events',
            [
                'submission_id' => $f['submission_id'],
                'previous_status' => 'disputed',
                'new_status' => 'confirmed',
            ]
        );
    }

    private function retryAuthorizationFixture(): array
    {
        $f = $this->incomingReconciliationFixture();

        DB::table(
            'academy_payment_submissions'
        )->where('id', $f['submission_id'])->update([
            'actual_received_minor' => 0,
            'issue_code' => 'not_received',
        ]);

        $this->asReceiptOwner($f);

        return $f;
    }

    private function retryAuthorizationPayload(
        array $f,
        array $overrides = []
    ): array {
        $source = DB::table(
            'academy_payment_submissions'
        )->where('id', $f['submission_id'])->first();

        return array_replace([
            'direction' => 'incoming',
            'organization_id' => $source->organization_id,
            'submission_id' => $source->id,
            'operation' => 'issue',
            'resolution' => 'transfer_returned',
            'reason' => 'Original transfer verified as returned.',
            'maximum_amount' => '20.00',
            'final_transfer_verified' => true,
            'valid_hours' => 24,
        ], $overrides);
    }

    public function test_incoming_retry_authorization_issue_and_revoke(): void
    {
        $f = $this->retryAuthorizationFixture();

        $payload = $this->retryAuthorizationPayload($f);

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $payload
        )->assertOk();

        $id = $response->json('authorization_id');

        $grant = AcademyIncomingRetryAuthorization::findOrFail(
            $id
        );

        $this->assertSame(2000, $grant->maximum_minor);
        $this->assertNull($grant->consumed_at_utc);
        $this->assertNull($grant->revoked_at_utc);

        $this->assertSame(
            (int) $f['owner']->id,
            (int) $grant->authorized_by
        );

        $this->postJson(
            route('academy.payments.retry.change'),
            array_replace($payload, [
                'operation' => 'revoke',
                'authorization_id' => $id,
            ])
        )->assertOk();

        $this->assertNotNull($grant->fresh()->revoked_at_utc);

        $this->assertDatabaseCount('academy_payments', 0);
        $this->assertDatabaseCount(
            'academy_incoming_retry_authorizations',
            1
        );
    }

    public function test_incoming_retry_authorization_duplicate_denied(): void
    {
        $f = $this->retryAuthorizationFixture();

        $payload = $this->retryAuthorizationPayload($f);

        $this->postJson(
            route('academy.payments.retry.change'),
            $payload
        )->assertOk();

        $this->postJson(
            route('academy.payments.retry.change'),
            $payload
        )->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_incoming_retry_authorizations',
            1
        );
    }

    public function test_incoming_retry_authorization_requires_verification(): void
    {
        $f = $this->retryAuthorizationFixture();

        $this->postJson(
            route('academy.payments.retry.change'),
            $this->retryAuthorizationPayload($f, [
                'final_transfer_verified' => false,
            ])
        )->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_incoming_retry_authorizations',
            0
        );
    }

    public function test_incoming_retry_authorization_excess_denied(): void
    {
        $f = $this->retryAuthorizationFixture();

        $this->postJson(
            route('academy.payments.retry.change'),
            $this->retryAuthorizationPayload($f, [
                'maximum_amount' => '20.01',
            ])
        )->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_incoming_retry_authorizations',
            0
        );
    }

    public function test_incoming_retry_authorization_positive_receipt_denied(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->asReceiptOwner($f);

        $this->postJson(
            route('academy.payments.retry.change'),
            $this->retryAuthorizationPayload($f)
        )->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_incoming_retry_authorizations',
            0
        );
    }

    public function test_incoming_retry_authorization_external_context_denied(): void
    {
        $f = $this->retryAuthorizationFixture();

        $payload = $this->retryAuthorizationPayload($f);

        $payload['organization_id'] += 999999;

        $this->postJson(
            route('academy.payments.retry.change'),
            $payload
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_incoming_retry_authorizations',
            0
        );
    }

    public function test_incoming_rejected_payment_can_resubmit_without_retry_authorization(): void
    {
        $f = $this->retryAuthorizationFixture();

        $this->submitProof($f, [
            'previous_submission_id' => $f['submission_id'],
        ])->assertStatus(200);

        $this->assertDatabaseCount('academy_payment_submissions', 2);
        $this->assertDatabaseCount('academy_payments', 0);

        $source = DB::table(
            'academy_payment_submissions'
        )->where(
            'id',
            $f['submission_id']
        )->sole();

        $replacement = DB::table(
            'academy_payment_submissions'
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
            (int) $source->submitted_by,
            (int) $replacement->submitted_by
        );

        $this->assertSame(
            (int) $source->recipient_user_id,
            (int) $replacement->recipient_user_id
        );

        $this->assertSame(
            (int) $source->invoice_id,
            (int) $replacement->invoice_id
        );

        $this->assertDatabaseCount(
            'academy_incoming_retry_authorizations',
            0
        );

        $this->assertDatabaseCount(
            'academy_incoming_retry_reservations',
            0
        );

        $this->assertDatabaseCount(
            'academy_payments',
            0
        );

        $this->assertSame(
            0,
            DB::transactionLevel()
        );

    }

    public function test_incoming_atomic_retry_consumes_authorization(): void
    {
        $f = $this->retryAuthorizationFixture();

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $this->retryAuthorizationPayload($f)
        )->assertOk();

        $grant = AcademyIncomingRetryAuthorization::findOrFail(
            $response->json('authorization_id')
        );

        $this->submitProof($f, [
            'previous_submission_id' => $f['submission_id'],
        ])->assertSuccessful();

        $grant->refresh();

        $this->assertNotNull($grant->consumed_at_utc);
        $this->assertNotNull($grant->replacement_submission_id);

        $this->assertDatabaseHas('academy_payment_submissions', [
            'id' => $grant->replacement_submission_id,
            'previous_submission_id' => $f['submission_id'],
            'status' => 'pending',
        ]);

        $this->assertDatabaseCount('academy_payment_submissions', 2);
        $this->assertDatabaseCount('academy_payments', 0);

        $this->submitProof($f, [
            'previous_submission_id' => $f['submission_id'],
        ])->assertUnprocessable();

        $this->assertDatabaseCount('academy_payment_submissions', 2);
    }

    public function test_incoming_atomic_retry_rejects_excess_amount(): void
    {
        $f = $this->retryAuthorizationFixture();

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $this->retryAuthorizationPayload($f, [
                'maximum_amount' => '10.00',
            ])
        )->assertOk();

        $this->submitProof($f, [
            'previous_submission_id' => $f['submission_id'],
        ])->assertUnprocessable();

        $grant = AcademyIncomingRetryAuthorization::findOrFail(
            $response->json('authorization_id')
        );

        $this->assertNull($grant->consumed_at_utc);
        $this->assertDatabaseCount('academy_payment_submissions', 1);
    }

    public function test_incoming_atomic_retry_rejects_revoked_authorization(): void
    {
        $f = $this->retryAuthorizationFixture();
        $payload = $this->retryAuthorizationPayload($f);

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

        $this->submitProof($f, [
            'previous_submission_id' => $f['submission_id'],
        ])->assertUnprocessable();

        $this->assertNull(
            AcademyIncomingRetryAuthorization::findOrFail($id)
                ->consumed_at_utc
        );

        $this->assertDatabaseCount('academy_payment_submissions', 1);
    }

    public function test_incoming_atomic_retry_consumption_failure_rolls_back(): void
    {
        $injected = false;
        $snapshot = null;

        AcademyIncomingRetryAuthorization::updating(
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
                    'academy_payment_submissions'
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
                    'academy_payment_submissions'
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
            $this->test_incoming_atomic_retry_consumes_authorization();
        } catch (\Throwable $exception) {
            $failure = $exception;
        }

        $this->assertTrue(
            $injected,
            'The retry consumption failure was not reached.'
        );

        $this->assertNotNull($failure);
        $this->assertNotNull($snapshot);

        $grant = AcademyIncomingRetryAuthorization::findOrFail(
            $snapshot['authorization_id']
        );

        $this->assertNull($grant->consumed_at_utc);
        $this->assertNull($grant->replacement_submission_id);
        $this->assertNull($grant->revoked_at_utc);

        $this->assertDatabaseMissing('academy_payment_submissions', [
            'id' => $snapshot['replacement_id'],
            'organization_id' => $snapshot['organization_id'],
        ]);

        $this->assertDatabaseHas('academy_payment_submissions', [
            'id' => $snapshot['original_id'],
            'organization_id' => $snapshot['organization_id'],
            'status' => 'disputed',
            'actual_received_minor' => 0,
            'issue_code' => 'not_received',
        ]);

        $this->assertDatabaseMissing('academy_payment_receipt_events', [
            'submission_id' => $snapshot['replacement_id'],
            'organization_id' => $snapshot['organization_id'],
        ]);

        $this->assertDatabaseCount('academy_payments', 0);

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
            DB::table('academy_payment_submissions')
                ->where(
                    'organization_id',
                    $snapshot['organization_id']
                )->count()
        );
    }

    public function test_incoming_retry_workspace_hides_legacy_controls(): void
    {
        $f = $this->retryAuthorizationFixture();

        $this->asReceiptOwner($f);

        $this->get(route('academy.payments.index'))
            ->assertOk()
            ->assertDontSee('Authorize payment retry')
            ->assertDontSee('final_transfer_verified', false);

        $this->postJson(
            route('academy.payments.retry.change'),
            $this->retryAuthorizationPayload($f)
        )->assertOk();

        $this->get(route('academy.payments.index'))
            ->assertOk()
            ->assertDontSee('Revoke retry authorization')
            ->assertDontSee('Original transfer verified as returned.')
            ->assertDontSee('Authorize payment retry');

        $this->assertDatabaseCount('academy_payments', 0);

        $this->assertDatabaseCount(
            'academy_incoming_retry_authorizations',
            1
        );

        $this->assertDatabaseHas(
            'academy_incoming_retry_authorizations',
            [
                'resolution' => 'transfer_returned',
                'consumed_at_utc' => null,
                'revoked_at_utc' => null,
                'replacement_submission_id' => null,
            ]
        );

        $this->assertDatabaseCount(
            'academy_incoming_retry_reservations',
            0
        );

        $this->assertSame(
            0,
            DB::transactionLevel()
        );

    }

    public function test_incoming_retry_workspace_positive_receipt_cannot_authorize(): void
    {
        $f = $this->incomingReconciliationFixture();

        $this->asReceiptOwner($f);

        $this->get(route('academy.payments.index'))
            ->assertOk()
            ->assertDontSee('Authorize payment retry');

        $this->assertDatabaseCount(
            'academy_incoming_retry_authorizations',
            0
        );
    }

    public function test_incoming_atomic_retry_rejects_expired_authorization(): void
    {
        $f = $this->retryAuthorizationFixture();

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $this->retryAuthorizationPayload($f, [
                'valid_hours' => 1,
            ])
        )->assertOk();

        $grant = AcademyIncomingRetryAuthorization::findOrFail(
            $response->json('authorization_id')
        );

        $this->assertNull($grant->consumed_at_utc);

        $this->travel(2)->hours();

        try {
            $this->submitProof($f, [
                'previous_submission_id' => $f['submission_id'],
            ])->assertUnprocessable();

            $grant->refresh();

            $this->assertNull($grant->consumed_at_utc);
            $this->assertNull($grant->replacement_submission_id);
            $this->assertNull($grant->revoked_at_utc);

            $this->assertDatabaseCount('academy_payment_submissions', 1);
            $this->assertDatabaseCount('academy_payments', 0);

            $this->assertDatabaseHas('academy_payment_submissions', [
                'id' => $f['submission_id'],
                'status' => 'disputed',
                'actual_received_minor' => 0,
                'issue_code' => 'not_received',
            ]);
        } finally {
            $this->travelBack();
        }
    }

    public function test_incoming_atomic_retry_renewal_after_expiration(): void
    {
        $f = $this->retryAuthorizationFixture();

        $this->asReceiptOwner($f);

        $first = $this->postJson(
            route('academy.payments.retry.change'),
            $this->retryAuthorizationPayload($f, [
                'valid_hours' => 1,
            ])
        )->assertOk();

        $old = AcademyIncomingRetryAuthorization::findOrFail(
            $first->json('authorization_id')
        );

        $this->travel(2)->hours();

        try {
            $this->asReceiptOwner($f);

            $second = $this->postJson(
                route('academy.payments.retry.change'),
                $this->retryAuthorizationPayload($f, [
                    'valid_hours' => 24,
                ])
            )->assertOk();

            $new = AcademyIncomingRetryAuthorization::findOrFail(
                $second->json('authorization_id')
            );

            $this->assertNotSame($old->id, $new->id);

            $this->assertNull($old->fresh()->consumed_at_utc);
            $this->assertNull($new->consumed_at_utc);

            $this->submitProof($f, [
                'previous_submission_id' => $f['submission_id'],
            ])->assertSuccessful();

            $old->refresh();
            $new->refresh();

            $this->assertNull($old->consumed_at_utc);
            $this->assertNull($old->replacement_submission_id);

            $this->assertNotNull($new->consumed_at_utc);
            $this->assertNotNull(
                $new->replacement_submission_id
            );

            $this->assertDatabaseHas('academy_payment_submissions', [
                'id' => $new->replacement_submission_id,
                'previous_submission_id' => $f['submission_id'],
                'status' => 'pending',
            ]);

            $this->assertDatabaseCount('academy_payment_submissions', 2);
            $this->assertDatabaseCount('academy_payments', 0);
        } finally {
            $this->travelBack();
        }
    }

    public function test_incoming_reservation_lifecycle_real_transaction(): void
    {
        $f = $this->retryAuthorizationFixture();

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $this->retryAuthorizationPayload($f)
        )->assertOk();

        $authorizationId = (int) $response->json('authorization_id');

        $authorization = DB::table(
            'academy_incoming_retry_authorizations'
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
            ->whereNull('recipient_user_id')
            ->where('id', $f['bank_id'])
            ->where('is_active', true)
            ->value('id');

        $this->assertGreaterThan(0, $bankId);

        $service = app(
            AcademyRetryTransferReservationLifecycle::class
        );

        $reserve = fn () => DB::transaction(
            fn () => $service->reserveLocked(
                'incoming',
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
            'academy_incoming_retry_authorizations'
        )->where(
            'organization_id',
            $proofReservation->organization_id
        )->where(
            'id',
            $proofReservation->authorization_id
        );

        $proofGrant = (clone $proofGrantQuery)->sole();

        $proofArguments = [
            'incoming',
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
            'academy_incoming_retry_authorizations'
        )
            ->where('organization_id', $organizationId)
            ->where('id', $reservation->authorization_id)
            ->sole();

        $httpSourceId = (int) $httpGrant->submission_id;

        $httpQuery = DB::table(
            'academy_payment_submissions'
        )
            ->where('organization_id', $organizationId)
            ->where('id', $httpSourceId);

        $httpBefore = (clone $httpQuery)->sole();

        $this->asReceiptOwner($f);

        $this->postJson(
            route('academy.payments.review'),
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
            'academy_payments',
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
            'academy_incoming_retry_authorizations',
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
            'academy_incoming_retry_authorizations'
        )
            ->where('organization_id', $organizationId)
            ->where('id', $reservation->authorization_id)
            ->first();

        $this->assertNotNull($protectedGrant);

        $protectedSourceId = (int) $protectedGrant->submission_id;

        $protectedSource = DB::table(
            'academy_payment_submissions'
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
                        'incoming',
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
                        'incoming',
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
                        'incoming',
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
            'academy_incoming_retry_authorizations',
            [
                'id' => $protectedGrant->id,
                'organization_id' => $organizationId,
                'revoked_at_utc' => null,
                'consumed_at_utc' => null,
                'replacement_submission_id' => null,
            ]
        );

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $protectedSourceId,
                'organization_id' => $organizationId,
                'status' => 'disputed',
                'actual_received_minor' => 0,
            ]
        );

        $this->assertDatabaseMissing(
            'academy_payments',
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
                'incoming',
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
                'incoming',
                $organizationId,
                $submissionId,
                $authorizationId,
                $recipientId
            ),
            'ordinary_retry' => fn () => $retryLifecycle->requireActiveLocked(
                'incoming',
                $organizationId,
                $submissionId,
                $payerId,
                $recipientId,
                $authorization->currency,
                $amount
            ),
            'consume' => fn () => $retryLifecycle->consumeLocked(
                'incoming',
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
                    'academy_incoming_retry_authorizations'
                )->where('organization_id', $organizationId)
                    ->where('id', $authorizationId)
                    ->value('revoked_at_utc')
            );

            $this->assertNull(
                DB::table(
                    'academy_incoming_retry_authorizations'
                )->where('organization_id', $organizationId)
                    ->where('id', $authorizationId)
                    ->value('consumed_at_utc')
            );
        }

        DB::transaction(
            fn () => app(
                AcademyRetryReservationGuard::class
            )->assertNoUnresolvedLocked(
                'incoming',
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
                'incoming',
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
                    'incoming',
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
                'incoming',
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
                'incoming',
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
                'academy_incoming_retry_authorizations'
            )->where('id', $authorizationId)
                ->value('revoked_at_utc')
        );

        $this->assertDatabaseCount(
            'academy_incoming_retry_reservations',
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

    public function test_incoming_notification_approval_delivery(): void
    {
        $this->test_submitted_proof_can_be_confirmed_by_recipient();

        $this->assertPaymentNotificationIntegrity('incoming');

        $this->assertSame(
            1,
            DB::table('academy_notifications')
                ->where('event_type', 'payment_approved')
                ->count()
        );

    }

    public function test_incoming_notification_rejection_and_resubmission(): void
    {
        $this->test_disputed_proof_can_be_resubmitted_with_history();

        $this->assertPaymentNotificationIntegrity('incoming');

        foreach (['proof_submitted', 'payment_rejected', 'proof_resubmitted'] as $type) {
            $this->assertGreaterThanOrEqual(
                1,
                DB::table('academy_notifications')
                    ->where('event_type', $type)
                    ->count()
            );
        }

    }

    public function test_incoming_notification_submission_rollback(): void
    {
        $this->test_submission_event_failure_cleans_up_uploaded_proof();

        $this->assertPaymentNotificationIntegrity('incoming');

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

    public function test_financial_lifecycle_enabled_incoming_submission(): void
    {
        $fixture = $this->submissionFixture();

        $this->configureFinancialLifecycleModules(
            ['students', 'membership', 'finance', 'member_portal'],
            (int) $fixture['owner']->id
        );

        $id = $this->submitProof($fixture)
            ->assertOk()
            ->json('submission_id');

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $id,
                'organization_id' => $this->academy->id,
                'status' => 'pending',
            ]
        );

        $this->assertDatabaseCount('academy_payments', 0);
        $this->assertDatabaseCount('academy_payment_allocations', 0);

        $this->assertFinancialLifecycleRemovalBlocked();

        $this->asReceiptOwner($fixture);

        $this->postJson(
            '/__tests/payment-receipt/confirm',
            $this->reviewPayload($fixture, $id)
        )->assertOk();

        $this->assertDatabaseHas('academy_payments', [
            'submission_id' => $id,
            'amount_minor' => 2000,
            'confirmed_by' => $fixture['owner']->id,
        ]);

        $this->assertDatabaseHas('academy_invoices', [
            'id' => $fixture['invoice_id'],
            'status' => 'partial',
        ]);

        $this->assertFinancialLifecycleRemovalBlocked();
    }

    public function test_financial_lifecycle_disabled_incoming_submission(): void
    {
        $fixture = $this->submissionFixture();

        // Deliberately simulate a disabled runtime configuration.
        // The production configuration guard must not be bypassed
        // outside this isolated test fixture.
        $this->configureFinancialLifecycleModules(
            ['students', 'membership', 'member_portal'],
            (int) $fixture['owner']->id
        );

        $before = Storage::disk('local')->allFiles();

        $this->submitProof($fixture)->assertForbidden();

        $this->assertDatabaseCount(
            'academy_payment_submissions',
            0
        );

        $this->assertDatabaseCount('academy_payments', 0);
        $this->assertDatabaseCount('academy_payment_allocations', 0);

        $this->assertSame(
            $before,
            Storage::disk('local')->allFiles()
        );

        $this->assertDatabaseHas('academy_invoices', [
            'id' => $fixture['invoice_id'],
            'organization_id' => $this->academy->id,
        ]);
    }

    public function test_financial_lifecycle_disabled_receipt_confirmation(): void
    {
        $fixture = $this->submissionFixture();

        $id = $this->submitProof($fixture)
            ->assertOk()
            ->json('submission_id');

        $this->configureFinancialLifecycleModules(
            ['students', 'membership', 'member_portal'],
            (int) $fixture['owner']->id
        );

        $this->asReceiptOwner($fixture);

        $this->postJson(
            '/__tests/payment-receipt/confirm',
            $this->reviewPayload($fixture, $id)
        )->assertForbidden();

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $id,
                'status' => 'pending',
            ]
        );

        $this->assertDatabaseCount('academy_payments', 0);
        $this->assertDatabaseCount('academy_payment_allocations', 0);

        $this->assertDatabaseCount(
            'academy_payment_receipt_events',
            1
        );
    }

    public function test_financial_lifecycle_production_receipt_requires_verification(): void
    {
        [$fixture] = $this->proofDownloadFixture();

        $this->configureFinancialLifecycleModules(
            ['students', 'membership', 'finance', 'member_portal'],
            (int) $fixture[0]->id
        );

        $payload = $this->productionReviewPayload($fixture);

        unset($payload['receipt_verified']);

        $this->postJson(
            route('academy.payments.review'),
            $payload
        )->assertUnprocessable()
            ->assertJsonValidationErrors('receipt_verified');

        $this->assertDatabaseCount('academy_payments', 0);

        $this->post(
            route('academy.payments.review'),
            $this->productionReviewPayload($fixture)
        )->assertRedirect(route('academy.payments.index'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('academy_payments', [
            'submission_id' => $fixture[4],
            'confirmed_by' => $fixture[0]->id,
            'amount_minor' => 2000,
        ]);

        $this->assertFinancialLifecycleRemovalBlocked();
    }

    public function test_financial_lifecycle_other_owner_cannot_confirm(): void
    {
        [$fixture] = $this->proofDownloadFixture();

        $this->configureFinancialLifecycleModules(
            ['students', 'membership', 'finance', 'member_portal'],
            (int) $fixture[0]->id
        );

        $this->loginAs('owner');

        $this->postJson(
            route('academy.payments.review'),
            $this->productionReviewPayload($fixture)
        )->assertForbidden();

        $this->assertDatabaseCount('academy_payments', 0);

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $fixture[4],
                'status' => 'pending',
            ]
        );
    }

    public function test_financial_lifecycle_disabled_production_workspace(): void
    {
        [$fixture] = $this->proofDownloadFixture();

        $this->configureFinancialLifecycleModules(
            ['students', 'membership', 'member_portal'],
            (int) $fixture[0]->id
        );

        $this->get(
            route('academy.payments.index')
        )->assertForbidden();

        $this->postJson(
            route('academy.payments.review'),
            $this->productionReviewPayload($fixture)
        )->assertForbidden();

        $this->assertDatabaseCount('academy_payments', 0);

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $fixture[4],
                'status' => 'pending',
            ]
        );
    }

    private function enableIncomingSettlementAcceptance(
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

    private function incomingSettlementPending(
        array $fixture,
        array $overrides = []
    ): int {
        $id = (int) $this->submitProof(
            $fixture,
            $overrides
        )->assertOk()->json('submission_id');

        $this->assertGreaterThan(0, $id);

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $id,
                'organization_id' => $this->academy->id,
                'invoice_id' => $fixture['invoice_id'],
                'submitted_by' => $fixture['payer']->id,
                'recipient_user_id' => $fixture['owner']->id,
                'status' => 'pending',
            ]
        );

        return $id;
    }

    private function incomingSettlementConfirm(
        array $fixture,
        int $submissionId,
        array $overrides = []
    ) {
        $this->asReceiptOwner($fixture);

        return $this->postJson(
            '/__tests/payment-receipt/confirm',
            $this->reviewPayload(
                $fixture,
                $submissionId,
                $overrides
            )
        );
    }

    public function test_incoming_settlement_acceptance_existing_invoice(): void
    {
        $fixture = $this->submissionFixture();

        $this->enableIncomingSettlementAcceptance($fixture);

        $id = $this->incomingSettlementPending($fixture);

        $submission = DB::table('academy_payment_submissions')
            ->find($id);

        Storage::disk('local')->assertExists(
            $submission->proof_path
        );

        $this->assertDatabaseCount('academy_invoices', 1);
        $this->assertDatabaseCount('academy_payments', 0);
        $this->assertDatabaseCount('academy_payment_allocations', 0);
    }

    public function test_incoming_settlement_acceptance_pending_receipt(): void
    {
        $fixture = $this->submissionFixture();

        $id = $this->incomingSettlementPending($fixture);

        $this->enableIncomingSettlementAcceptance($fixture);

        $this->incomingSettlementConfirm(
            $fixture,
            $id
        )->assertOk();

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $id,
                'status' => 'confirmed',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payments',
            [
                'submission_id' => $id,
                'amount_minor' => 2000,
                'confirmed_by' => $fixture['owner']->id,
            ]
        );

        $this->assertDatabaseHas(
            'academy_invoices',
            [
                'id' => $fixture['invoice_id'],
                'status' => 'partial',
            ]
        );

        $this->assertDatabaseCount(
            'academy_payment_allocations',
            1
        );
    }

    public function test_incoming_settlement_acceptance_full_invoice(): void
    {
        $fixture = $this->submissionFixture();

        $this->enableIncomingSettlementAcceptance($fixture);

        $first = $this->incomingSettlementPending($fixture);

        $this->incomingSettlementConfirm(
            $fixture,
            $first
        )->assertOk();

        $second = $this->incomingSettlementPending(
            $fixture,
            ['amount' => 16000]
        );

        $this->incomingSettlementConfirm(
            $fixture,
            $second,
            ['actual_amount' => 16000]
        )->assertOk();

        $this->assertNotSame($first, $second);

        $this->assertDatabaseHas(
            'academy_invoices',
            [
                'id' => $fixture['invoice_id'],
                'status' => 'paid',
            ]
        );

        $this->assertDatabaseCount('academy_payments', 2);
        $this->assertDatabaseCount('academy_payment_allocations', 2);

        $this->assertSame(
            18000,
            (int) DB::table('academy_payments')
                ->where('organization_id', $this->academy->id)
                ->sum('amount_minor')
        );

        $this->submitProof($fixture)->assertForbidden();

        $this->assertDatabaseCount(
            'academy_payment_submissions',
            2
        );

        $this->assertDatabaseCount('academy_payments', 2);
    }

    public function test_incoming_settlement_acceptance_unrelated_payer_denied(): void
    {
        $fixture = $this->submissionFixture();

        $this->enableIncomingSettlementAcceptance($fixture);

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

        $this->assertDatabaseCount('academy_payments', 0);

        $this->incomingSettlementPending($fixture);
    }

    public function test_incoming_settlement_acceptance_revoked_grant_denied(): void
    {
        $fixture = $this->submissionFixture();

        $this->enableIncomingSettlementAcceptance($fixture);

        DB::table('academy_payment_authorizations')
            ->where('id', $fixture['authorization_id'])
            ->update([
                'is_active' => false,
                'revoked_at_utc' => now(),
            ]);

        $before = Storage::disk('local')->allFiles();

        $this->submitProof($fixture)->assertForbidden();

        $this->assertDatabaseCount(
            'academy_payment_submissions',
            0
        );

        $this->assertDatabaseCount('academy_payments', 0);

        $this->assertSame(
            $before,
            Storage::disk('local')->allFiles()
        );
    }

    public function test_incoming_settlement_acceptance_payer_cannot_confirm(): void
    {
        $fixture = $this->submissionFixture();

        $this->enableIncomingSettlementAcceptance($fixture);

        $id = $this->incomingSettlementPending($fixture);

        $this->actingAs($fixture['payer']);

        $this->postJson(
            '/__tests/payment-receipt/confirm',
            $this->reviewPayload($fixture, $id)
        )->assertForbidden();

        $this->assertDatabaseCount('academy_payments', 0);
        $this->assertDatabaseCount('academy_payment_allocations', 0);

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $id,
                'status' => 'pending',
            ]
        );

        $this->incomingSettlementConfirm(
            $fixture,
            $id
        )->assertOk();
    }

    public function test_incoming_settlement_acceptance_duplicate_pending(): void
    {
        $fixture = $this->submissionFixture();

        $this->enableIncomingSettlementAcceptance($fixture);

        $this->incomingSettlementPending($fixture);

        $this->submitProof($fixture)->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_payment_submissions',
            1
        );

        $this->assertDatabaseCount('academy_payments', 0);

        $this->assertCount(
            1,
            Storage::disk('local')->allFiles('payment-proofs')
        );
    }

    public function test_incoming_settlement_acceptance_confirmed_replay(): void
    {
        $fixture = $this->submissionFixture();

        $this->enableIncomingSettlementAcceptance($fixture);

        $id = $this->incomingSettlementPending($fixture);

        $this->incomingSettlementConfirm(
            $fixture,
            $id
        )->assertOk();

        $before = DB::table('academy_payments')
            ->orderBy('id')
            ->get()
            ->toJson();

        $this->incomingSettlementConfirm(
            $fixture,
            $id
        )->assertForbidden();

        $this->assertSame(
            $before,
            DB::table('academy_payments')
                ->orderBy('id')
                ->get()
                ->toJson()
        );

        $this->assertDatabaseCount('academy_payments', 1);
        $this->assertDatabaseCount('academy_payment_allocations', 1);
    }

    public function test_incoming_settlement_acceptance_report_issue(): void
    {
        $fixture = $this->submissionFixture();

        $this->enableIncomingSettlementAcceptance($fixture);

        $id = $this->incomingSettlementPending($fixture);

        $this->asReceiptOwner($fixture);

        $this->postJson(
            '/__tests/payment-receipt/issue',
            $this->reviewPayload(
                $fixture,
                $id,
                [
                    'actual_amount' => 1200,
                    'issue_code' => 'wrong_amount',
                    'remarks' => 'Actual bank receipt is RM12.',
                ]
            )
        )->assertOk();

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $id,
                'status' => 'disputed',
                'actual_received_minor' => 1200,
            ]
        );

        $this->assertDatabaseCount('academy_payments', 0);
        $this->assertDatabaseCount('academy_payment_allocations', 0);

        $this->assertDatabaseHas(
            'academy_invoices',
            [
                'id' => $fixture['invoice_id'],
                'status' => 'issued',
            ]
        );
    }

    public function test_incoming_settlement_acceptance_default_flag(): void
    {
        $fixture = $this->submissionFixture();

        $id = $this->incomingSettlementPending($fixture);

        $this->enableIncomingSettlementAcceptance(
            $fixture,
            false
        );

        $this->submitProof($fixture)->assertForbidden();

        $this->incomingSettlementConfirm(
            $fixture,
            $id
        )->assertForbidden();

        $this->assertDatabaseCount('academy_payments', 0);

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $this->incomingSettlementConfirm(
            $fixture,
            $id
        )->assertOk();

        $this->assertDatabaseCount('academy_payments', 1);

        $this->assertFinancialLifecycleRemovalBlocked();
    }

    private function settlementDisputedIncoming(): array
    {
        $fixture = $this->incomingReconciliationFixture();

        $this->enableIncomingSettlementAcceptance($fixture);

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $fixture['submission_id'],
                'status' => 'disputed',
                'actual_received_minor' => 1200,
            ]
        );

        $this->assertDatabaseCount('academy_payments', 0);
        $this->assertDatabaseCount('academy_payment_allocations', 0);

        return $fixture;
    }

    public function test_settlement_reconciliation_incoming_actual_receipt(): void
    {
        $f = $this->settlementDisputedIncoming();

        $this->incomingReconciliationRequest($f)
            ->assertSuccessful();

        $this->assertDatabaseHas(
            'academy_payments',
            [
                'organization_id' => $this->academy->id,
                'submission_id' => $f['submission_id'],
                'amount_minor' => 1200,
                'confirmed_by' => $f['owner']->id,
            ]
        );

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $f['submission_id'],
                'status' => 'confirmed',
                'amount_minor' => 2000,
                'actual_received_minor' => 1200,
            ]
        );

        $this->assertDatabaseHas(
            'academy_payment_receipt_events',
            [
                'submission_id' => $f['submission_id'],
                'previous_status' => 'disputed',
                'new_status' => 'confirmed',
                'actual_received_minor' => 1200,
            ]
        );

        $this->assertDatabaseCount(
            'academy_payment_allocations',
            1
        );

        $this->assertSame(
            1200,
            (int) DB::table('academy_payment_allocations')
                ->sum('amount_minor')
        );
    }

    public function test_settlement_reconciliation_incoming_final_acknowledgement(): void
    {
        $f = $this->settlementDisputedIncoming();

        $this->incomingReconciliationRequest($f, [
            'final_settlement_verified' => false,
        ])->assertUnprocessable();

        $this->assertDatabaseCount('academy_payments', 0);
        $this->assertDatabaseCount('academy_payment_allocations', 0);

        $this->incomingReconciliationRequest($f)
            ->assertSuccessful();

        $this->assertDatabaseCount('academy_payments', 1);
    }

    public function test_settlement_reconciliation_incoming_amount_integrity(): void
    {
        $f = $this->settlementDisputedIncoming();

        foreach ([1000, 1500, 2000] as $amount) {
            $this->incomingReconciliationRequest($f, [
                'actual_amount' => $amount,
            ])->assertUnprocessable();

            $this->assertDatabaseCount('academy_payments', 0);
            $this->assertDatabaseCount('academy_payment_allocations', 0);

            $this->assertDatabaseHas(
                'academy_payment_submissions',
                [
                    'id' => $f['submission_id'],
                    'status' => 'disputed',
                    'actual_received_minor' => 1200,
                ]
            );
        }

        $this->incomingReconciliationRequest($f)
            ->assertSuccessful();

        $this->assertSame(
            1200,
            (int) DB::table('academy_payments')
                ->sum('amount_minor')
        );
    }

    public function test_settlement_reconciliation_incoming_tampered_proof(): void
    {
        $f = $this->settlementDisputedIncoming();

        $path = DB::table('academy_payment_submissions')
            ->where('id', $f['submission_id'])
            ->value('proof_path');

        $this->assertNotEmpty($path);

        $original = Storage::disk('local')->get($path);

        Storage::disk('local')->put(
            $path,
            'Tampered settlement proof'
        );

        $this->incomingReconciliationRequest($f)
            ->assertUnprocessable();

        $this->assertDatabaseCount('academy_payments', 0);

        Storage::disk('local')->put($path, $original);

        $this->incomingReconciliationRequest($f)
            ->assertSuccessful();

        $this->assertDatabaseCount('academy_payments', 1);
    }

    public function test_settlement_reconciliation_incoming_replay(): void
    {
        $f = $this->settlementDisputedIncoming();

        $this->incomingReconciliationRequest($f)
            ->assertSuccessful();

        $before = DB::table('academy_payments')
            ->orderBy('id')
            ->get()
            ->toJson();

        $this->incomingReconciliationRequest($f)
            ->assertForbidden();

        $this->assertSame(
            $before,
            DB::table('academy_payments')
                ->orderBy('id')
                ->get()
                ->toJson()
        );

        $this->assertDatabaseCount('academy_payments', 1);
        $this->assertDatabaseCount('academy_payment_allocations', 1);
    }

    public function test_settlement_reconciliation_incoming_wrong_proof_replacement(): void
    {
        $f = $this->submissionFixture();

        $this->enableIncomingSettlementAcceptance($f);

        $old = $this->incomingSettlementPending($f);

        $this->asReceiptOwner($f);

        $this->postJson(
            '/__tests/payment-receipt/issue',
            $this->reviewPayload($f, $old, [
                'actual_amount' => 0,
                'issue_code' => 'wrong_proof',
                'remarks' => 'Please replace incorrect proof.',
            ])
        )->assertOk();

        $this->assertDatabaseCount('academy_payments', 0);

        $new = $this->incomingSettlementPending($f, [
            'previous_submission_id' => $old,
        ]);

        $this->assertNotSame($old, $new);

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $new,
                'previous_submission_id' => $old,
                'status' => 'pending',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $old,
                'status' => 'disputed',
            ]
        );

        $this->assertDatabaseCount('academy_payments', 0);

        $this->incomingSettlementConfirm($f, $new)
            ->assertOk();

        $this->assertDatabaseCount('academy_payments', 1);

        $this->assertDatabaseHas(
            'academy_payments',
            [
                'submission_id' => $new,
                'amount_minor' => 2000,
            ]
        );

        $this->assertDatabaseMissing(
            'academy_payments',
            ['submission_id' => $old]
        );

        $this->assertCount(
            2,
            Storage::disk('local')->allFiles('payment-proofs')
        );
    }

    public function test_settlement_reconciliation_incoming_remaining_balance(): void
    {
        $f = $this->settlementDisputedIncoming();

        $this->incomingReconciliationRequest($f)
            ->assertSuccessful();

        $next = $this->incomingSettlementPending($f, [
            'amount' => 16800,
        ]);

        $this->incomingSettlementConfirm($f, $next, [
            'actual_amount' => 16800,
        ])->assertOk();

        $this->assertDatabaseHas(
            'academy_invoices',
            [
                'id' => $f['invoice_id'],
                'status' => 'paid',
            ]
        );

        $this->assertDatabaseCount('academy_payments', 2);
        $this->assertDatabaseCount('academy_payment_allocations', 2);

        $this->assertSame(
            18000,
            (int) DB::table('academy_payments')
                ->sum('amount_minor')
        );

        $this->assertSame(
            18000,
            (int) DB::table('academy_payment_allocations')
                ->sum('amount_minor')
        );
    }

    private function settlementRetryIncomingFixture(): array
    {
        $f = $this->retryAuthorizationFixture();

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
            '/__tests/settlement-retry-incoming',
            function (Request $request) {
                try {
                    $id = app(
                        AcademyPaymentRetryAuthorizationService::class
                    )->change(
                        request: $request,
                        direction: 'incoming',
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

        $this->asReceiptOwner($f);

        return $f;
    }

    public function test_settlement_retry_incoming_issue_revoke(): void
    {
        $f = $this->settlementRetryIncomingFixture();

        $payload = $this->retryAuthorizationPayload($f);

        $id = $this->postJson(
            '/__tests/settlement-retry-incoming',
            $payload
        )->assertOk()->json('authorization_id');

        $this->assertDatabaseHas('academy_incoming_retry_authorizations', [
            'id' => $id,
            'organization_id' => $this->academy->id,
            'submission_id' => $f['submission_id'],
            'authorized_by' => $f['owner']->id,
            'maximum_minor' => 2000,
            'consumed_at_utc' => null,
            'revoked_at_utc' => null,
        ]);

        $this->postJson(
            '/__tests/settlement-retry-incoming',
            array_replace($payload, [
                'operation' => 'revoke',
                'authorization_id' => $id,
            ])
        )->assertOk();

        $this->assertNotNull(
            DB::table('academy_incoming_retry_authorizations')
                ->where('id', $id)
                ->value('revoked_at_utc')
        );

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_settlement_retry_incoming_duplicate_denied(): void
    {
        $f = $this->settlementRetryIncomingFixture();

        $payload = $this->retryAuthorizationPayload($f);

        $this->postJson(
            '/__tests/settlement-retry-incoming',
            $payload
        )->assertOk();

        $this->postJson(
            '/__tests/settlement-retry-incoming',
            $payload
        )->assertUnprocessable();

        $this->assertDatabaseCount('academy_incoming_retry_authorizations', 1);
        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_settlement_retry_incoming_payer_denied(): void
    {
        $f = $this->settlementRetryIncomingFixture();

        $this->actingAs($f['payer']);

        $this->postJson(
            '/__tests/settlement-retry-incoming',
            $this->retryAuthorizationPayload($f)
        )->assertForbidden();

        $this->assertDatabaseCount('academy_incoming_retry_authorizations', 0);
        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_settlement_retry_incoming_verification_required(): void
    {
        $f = $this->settlementRetryIncomingFixture();

        $this->postJson(
            '/__tests/settlement-retry-incoming',
            $this->retryAuthorizationPayload($f, [
                'final_transfer_verified' => false,
            ])
        )->assertUnprocessable();

        $this->assertDatabaseCount('academy_incoming_retry_authorizations', 0);
        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_settlement_retry_incoming_positive_receipt_denied(): void
    {
        $f = $this->settlementRetryIncomingFixture();

        DB::table('academy_payment_submissions')
            ->where('organization_id', $this->academy->id)
            ->where('id', $f['submission_id'])
            ->update([
                'actual_received_minor' => 100,
                'issue_code' => 'wrong_amount',
            ]);

        $this->postJson(
            '/__tests/settlement-retry-incoming',
            $this->retryAuthorizationPayload($f)
        )->assertUnprocessable();

        $this->assertDatabaseCount('academy_incoming_retry_authorizations', 0);
        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_settlement_replacement_incoming_consumes_authorization(): void
    {
        $f = $this->settlementRetryIncomingFixture();

        $response = $this->postJson(
            '/__tests/settlement-retry-incoming',
            $this->retryAuthorizationPayload($f)
        )->assertOk();

        $grant = AcademyIncomingRetryAuthorization::findOrFail(
            $response->json('authorization_id')
        );

        $this->submitProof($f, [
            'previous_submission_id' => $f['submission_id'],
        ])->assertSuccessful();

        $grant->refresh();

        $this->assertNotNull($grant->consumed_at_utc);
        $this->assertNotNull($grant->replacement_submission_id);

        $this->assertDatabaseHas('academy_payment_submissions', [
            'id' => $grant->replacement_submission_id,
            'previous_submission_id' => $f['submission_id'],
            'status' => 'pending',
        ]);

        $this->assertDatabaseCount('academy_payment_submissions', 2);
        $this->assertDatabaseCount('academy_payments', 0);

        $this->submitProof($f, [
            'previous_submission_id' => $f['submission_id'],
        ])->assertUnprocessable();

        $this->assertDatabaseCount('academy_payment_submissions', 2);
    }

    public function test_settlement_replacement_incoming_rejects_excess_amount(): void
    {
        $f = $this->settlementRetryIncomingFixture();

        $response = $this->postJson(
            '/__tests/settlement-retry-incoming',
            $this->retryAuthorizationPayload($f, [
                'maximum_amount' => '10.00',
            ])
        )->assertOk();

        $this->submitProof($f, [
            'previous_submission_id' => $f['submission_id'],
        ])->assertUnprocessable();

        $grant = AcademyIncomingRetryAuthorization::findOrFail(
            $response->json('authorization_id')
        );

        $this->assertNull($grant->consumed_at_utc);
        $this->assertDatabaseCount('academy_payment_submissions', 1);
    }

    public function test_settlement_replacement_incoming_rejects_revoked_authorization(): void
    {
        $f = $this->settlementRetryIncomingFixture();
        $payload = $this->retryAuthorizationPayload($f);

        $response = $this->postJson(
            '/__tests/settlement-retry-incoming',
            $payload
        )->assertOk();

        $id = $response->json('authorization_id');

        $this->postJson(
            '/__tests/settlement-retry-incoming',
            array_replace($payload, [
                'operation' => 'revoke',
                'authorization_id' => $id,
            ])
        )->assertOk();

        $this->submitProof($f, [
            'previous_submission_id' => $f['submission_id'],
        ])->assertUnprocessable();

        $this->assertNull(
            AcademyIncomingRetryAuthorization::findOrFail($id)
                ->consumed_at_utc
        );

        $this->assertDatabaseCount('academy_payment_submissions', 1);
    }

    public function test_settlement_replacement_incoming_rejects_expired_authorization(): void
    {
        $f = $this->settlementRetryIncomingFixture();

        $response = $this->postJson(
            '/__tests/settlement-retry-incoming',
            $this->retryAuthorizationPayload($f, [
                'valid_hours' => 1,
            ])
        )->assertOk();

        $grant = AcademyIncomingRetryAuthorization::findOrFail(
            $response->json('authorization_id')
        );

        $this->assertNull($grant->consumed_at_utc);

        $this->travel(2)->hours();

        try {
            $this->submitProof($f, [
                'previous_submission_id' => $f['submission_id'],
            ])->assertUnprocessable();

            $grant->refresh();

            $this->assertNull($grant->consumed_at_utc);
            $this->assertNull($grant->replacement_submission_id);
            $this->assertNull($grant->revoked_at_utc);

            $this->assertDatabaseCount('academy_payment_submissions', 1);
            $this->assertDatabaseCount('academy_payments', 0);

            $this->assertDatabaseHas('academy_payment_submissions', [
                'id' => $f['submission_id'],
                'status' => 'disputed',
                'actual_received_minor' => 0,
                'issue_code' => 'not_received',
            ]);
        } finally {
            $this->travelBack();
        }
    }

    public function test_settlement_replacement_incoming_final_receipt(): void
    {
        $f = $this->settlementRetryIncomingFixture();

        $response = $this->postJson(
            '/__tests/settlement-retry-incoming',
            $this->retryAuthorizationPayload($f)
        )->assertOk();

        $grant = AcademyIncomingRetryAuthorization::findOrFail(
            $response->json('authorization_id')
        );

        $this->submitProof($f, [
            'previous_submission_id' => $f['submission_id'],
        ])->assertSuccessful();

        $grant->refresh();

        $this->assertNotNull($grant->consumed_at_utc);
        $this->assertNotNull($grant->replacement_submission_id);

        $this->assertDatabaseHas('academy_payment_submissions', [
            'id' => $grant->replacement_submission_id,
            'previous_submission_id' => $f['submission_id'],
            'status' => 'pending',
        ]);

        $this->assertDatabaseCount('academy_payment_submissions', 2);
        $this->assertDatabaseCount('academy_payments', 0);

        $this->submitProof($f, [
            'previous_submission_id' => $f['submission_id'],
        ])->assertUnprocessable();

        $this->assertDatabaseCount('academy_payment_submissions', 2);

        $originalId = (int) $f['submission_id'];

        $replacementRow = DB::table('academy_payment_submissions')
            ->where('organization_id', $this->academy->id)
            ->where('previous_submission_id', $originalId)
            ->where('status', 'pending')
            ->sole();

        $replacementId = (int) $replacementRow->id;
        $amount = (int) $replacementRow->amount_minor;

        $this->assertGreaterThan(0, $amount);

        $this->assertDatabaseCount('academy_payments', 0);

        $this->incomingSettlementConfirm($f, $replacementId, [
            'actual_amount' => $amount,
        ])->assertOk();

        $this->assertDatabaseHas('academy_payment_submissions', [
            'id' => $replacementId,
            'organization_id' => $this->academy->id,
            'status' => 'confirmed',
        ]);

        $this->assertDatabaseHas('academy_payments', [
            'organization_id' => $this->academy->id,
            'submission_id' => $replacementId,
            'amount_minor' => $amount,
            'confirmed_by' => $f['owner']->id,
        ]);

        $this->assertDatabaseMissing('academy_payments', [
            'submission_id' => $originalId,
        ]);

        $this->assertDatabaseCount('academy_payments', 1);

        $this->assertDatabaseHas('academy_payment_submissions', [
            'id' => $originalId,
            'status' => 'disputed',
        ]);

        $this->assertDatabaseCount(
            'academy_payment_allocations',
            1
        );

        $this->assertSame(
            $amount,
            (int) DB::table('academy_payment_allocations')
                ->sum('amount_minor')
        );

        $before = DB::table('academy_payments')
            ->orderBy('id')
            ->get()
            ->toJson();

        $this->incomingSettlementConfirm($f, $replacementId, [
            'actual_amount' => $amount,
        ])->assertForbidden();

        $this->assertSame(
            $before,
            DB::table('academy_payments')
                ->orderBy('id')
                ->get()
                ->toJson()
        );

        $this->assertDatabaseCount('academy_payments', 1);

    }

    public function test_settlement_incoming_atomic_retry_consumption_failure_rolls_back(): void
    {
        $injected = false;
        $snapshot = null;

        AcademyIncomingRetryAuthorization::updating(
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
                    'academy_payment_submissions'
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
                    'academy_payment_submissions'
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
            $this->test_settlement_replacement_incoming_consumes_authorization();
        } catch (\Throwable $exception) {
            $failure = $exception;
        }

        $this->assertTrue(
            $injected,
            'The retry consumption failure was not reached.'
        );

        $this->assertNotNull($failure);
        $this->assertNotNull($snapshot);

        $grant = AcademyIncomingRetryAuthorization::findOrFail(
            $snapshot['authorization_id']
        );

        $this->assertNull($grant->consumed_at_utc);
        $this->assertNull($grant->replacement_submission_id);
        $this->assertNull($grant->revoked_at_utc);

        $this->assertDatabaseMissing('academy_payment_submissions', [
            'id' => $snapshot['replacement_id'],
            'organization_id' => $snapshot['organization_id'],
        ]);

        $this->assertDatabaseHas('academy_payment_submissions', [
            'id' => $snapshot['original_id'],
            'organization_id' => $snapshot['organization_id'],
            'status' => 'disputed',
            'actual_received_minor' => 0,
            'issue_code' => 'not_received',
        ]);

        $this->assertDatabaseMissing('academy_payment_receipt_events', [
            'submission_id' => $snapshot['replacement_id'],
            'organization_id' => $snapshot['organization_id'],
        ]);

        $this->assertDatabaseCount('academy_payments', 0);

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
            DB::table('academy_payment_submissions')
                ->where(
                    'organization_id',
                    $snapshot['organization_id']
                )->count()
        );
    }

    public function test_reserved_completion_incoming_acceptance_and_rollback(): void
    {
        $f = $this->retryAuthorizationFixture();

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $this->retryAuthorizationPayload($f)
        )->assertOk();

        $authorizationId = (int) $response->json('authorization_id');

        $authorization = DB::table(
            'academy_incoming_retry_authorizations'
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
            ->whereNull('recipient_user_id')
            ->where('id', $f['bank_id'])
            ->where('is_active', true)
            ->value('id');

        $this->assertGreaterThan(0, $bankId);

        $service = app(
            AcademyRetryTransferReservationLifecycle::class
        );

        $reserve = fn () => DB::transaction(
            fn () => $service->reserveLocked(
                'incoming',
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

        $reservationTable = 'academy_incoming_retry_reservations';
        $authorizationTable = 'academy_incoming_retry_authorizations';
        $submissionTable = 'academy_payment_submissions';
        $paymentTable = 'academy_payments';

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
                'incoming',
                $organizationId,
                $reservationId,
                $submissionId,
                $payerId,
                $recipientId,
                $bankId,
                $reservation->currency,
                (int) $reservation->amount_minor
            );

            $replacement = new AcademyPaymentSubmission;

            $replacement->forceFill(array_merge([
                'organization_id' => $organizationId,
                'invoice_id' => $source->invoice_id,
                'payment_authorization_id' => $source->payment_authorization_id,
                'submitted_by' => $payerId,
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
            'incoming',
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

    public function test_reserved_submission_incoming_acceptance_and_cleanup(): void
    {
        $f = $this->retryAuthorizationFixture();

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $this->retryAuthorizationPayload($f)
        )->assertOk();

        $authorizationId = (int) $response->json('authorization_id');

        $authorization = DB::table(
            'academy_incoming_retry_authorizations'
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
            ->whereNull('recipient_user_id')
            ->where('id', $f['bank_id'])
            ->where('is_active', true)
            ->value('id');

        $this->assertGreaterThan(0, $bankId);

        $service = app(
            AcademyRetryTransferReservationLifecycle::class
        );

        $reserve = fn () => DB::transaction(
            fn () => $service->reserveLocked(
                'incoming',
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

        $submissionTable = 'academy_payment_submissions';
        $reservationTable = 'academy_incoming_retry_reservations';
        $authorizationTable = 'academy_incoming_retry_authorizations';
        $paymentTable = 'academy_payments';
        $eventTable = 'academy_payment_receipt_events';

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
                '/__tests/reserved-incoming-submit',
                function (Request $request) {
                    try {
                        $id = app(
                            AcademyPaymentSubmissionService::class
                        )->submit(
                            $request,
                            (int) $request->input('organization_id'),
                            (int) $request->input('authorization_id'),
                            (int) $request->input('amount_minor'),
                            $request->input('transferred_on'),
                            $request->input('reference'),
                            $request->file('proof'),
                            (int) $request->input('previous_submission_id'),
                            (int) $request->input('reservation_id')
                        );
                    } catch (\DomainException $exception) {
                        if ($exception->getMessage() !== 'This invoice already has a pending payment.') {
                            throw $exception;
                        }

                        return response()->json([
                            'message' => $exception->getMessage(),
                        ], 422);
                    }

                    return response()->json(['id' => $id], 201);
                }
            );

        $payer = User::query()
            ->findOrFail($payerId);

        $this->actingAs($payer);

        $send = function (
            array $overrides = []
        ) use (
            $organizationId,
            $source,
            $reservation,
            $reservationId,
            $submissionId

        ) {
            return $this->post(
                '/__tests/reserved-incoming-submit',
                array_merge([
                    'organization_id' => $organizationId,
                    'authorization_id' => $source->payment_authorization_id,
                    'previous_submission_id' => $submissionId,
                    'reservation_id' => $reservationId,
                    'amount_minor' => (int) $reservation->amount_minor,
                    'transferred_on' => $source->transferred_on,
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

        AcademyIncomingRetryTransferReservation::updating(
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
            (int) $replacement->submitted_by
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

        $model = AcademyPaymentSubmission::query()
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

        $replay->assertStatus(422);

        $replay->assertJsonPath(
            'message',
            'This invoice already has a pending payment.'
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

    public function test_reserved_historical_incoming_expired(): void
    {
        $f = $this->retryAuthorizationFixture();

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $this->retryAuthorizationPayload($f)
        )->assertOk();

        $authorizationId = (int) $response->json('authorization_id');

        $authorization = DB::table(
            'academy_incoming_retry_authorizations'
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
            ->whereNull('recipient_user_id')
            ->where('id', $f['bank_id'])
            ->where('is_active', true)
            ->value('id');

        $this->assertGreaterThan(0, $bankId);

        $service = app(
            AcademyRetryTransferReservationLifecycle::class
        );

        $reserve = fn () => DB::transaction(
            fn () => $service->reserveLocked(
                'incoming',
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

        $submissionTable = 'academy_payment_submissions';
        $reservationTable = 'academy_incoming_retry_reservations';
        $authorizationTable = 'academy_incoming_retry_authorizations';
        $paymentTable = 'academy_payments';
        $eventTable = 'academy_payment_receipt_events';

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
                '/__tests/reserved-incoming-submit',
                function (Request $request) {
                    try {
                        $id = app(
                            AcademyPaymentSubmissionService::class
                        )->submit(
                            $request,
                            (int) $request->input('organization_id'),
                            (int) $request->input('authorization_id'),
                            (int) $request->input('amount_minor'),
                            $request->input('transferred_on'),
                            $request->input('reference'),
                            $request->file('proof'),
                            (int) $request->input('previous_submission_id'),
                            (int) $request->input('reservation_id')
                        );
                    } catch (\DomainException $exception) {
                        if ($exception->getMessage() !== 'This invoice already has a pending payment.') {
                            throw $exception;
                        }

                        return response()->json([
                            'message' => $exception->getMessage(),
                        ], 422);
                    }

                    return response()->json(['id' => $id], 201);
                }
            );

        $payer = User::query()
            ->findOrFail($payerId);

        $this->actingAs($payer);

        $send = function (
            array $overrides = []
        ) use (
            $organizationId,
            $source,
            $reservation,
            $reservationId,
            $submissionId

        ) {
            return $this->post(
                '/__tests/reserved-incoming-submit',
                array_merge([
                    'organization_id' => $organizationId,
                    'authorization_id' => $source->payment_authorization_id,
                    'previous_submission_id' => $submissionId,
                    'reservation_id' => $reservationId,
                    'amount_minor' => (int) $reservation->amount_minor,
                    'transferred_on' => $source->transferred_on,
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

        $model = AcademyPaymentSubmission::query()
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

    public function test_reserved_historical_incoming_inactive_bank(): void
    {
        $f = $this->retryAuthorizationFixture();

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $this->retryAuthorizationPayload($f)
        )->assertOk();

        $authorizationId = (int) $response->json('authorization_id');

        $authorization = DB::table(
            'academy_incoming_retry_authorizations'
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
            ->whereNull('recipient_user_id')
            ->where('id', $f['bank_id'])
            ->where('is_active', true)
            ->value('id');

        $this->assertGreaterThan(0, $bankId);

        $service = app(
            AcademyRetryTransferReservationLifecycle::class
        );

        $reserve = fn () => DB::transaction(
            fn () => $service->reserveLocked(
                'incoming',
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

        $submissionTable = 'academy_payment_submissions';
        $reservationTable = 'academy_incoming_retry_reservations';
        $authorizationTable = 'academy_incoming_retry_authorizations';
        $paymentTable = 'academy_payments';
        $eventTable = 'academy_payment_receipt_events';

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
                '/__tests/reserved-incoming-submit',
                function (Request $request) {
                    try {
                        $id = app(
                            AcademyPaymentSubmissionService::class
                        )->submit(
                            $request,
                            (int) $request->input('organization_id'),
                            (int) $request->input('authorization_id'),
                            (int) $request->input('amount_minor'),
                            $request->input('transferred_on'),
                            $request->input('reference'),
                            $request->file('proof'),
                            (int) $request->input('previous_submission_id'),
                            (int) $request->input('reservation_id')
                        );
                    } catch (\DomainException $exception) {
                        if ($exception->getMessage() !== 'This invoice already has a pending payment.') {
                            throw $exception;
                        }

                        return response()->json([
                            'message' => $exception->getMessage(),
                        ], 422);
                    }

                    return response()->json(['id' => $id], 201);
                }
            );

        $payer = User::query()
            ->findOrFail($payerId);

        $this->actingAs($payer);

        $send = function (
            array $overrides = []
        ) use (
            $organizationId,
            $source,
            $reservation,
            $reservationId,
            $submissionId

        ) {
            return $this->post(
                '/__tests/reserved-incoming-submit',
                array_merge([
                    'organization_id' => $organizationId,
                    'authorization_id' => $source->payment_authorization_id,
                    'previous_submission_id' => $submissionId,
                    'reservation_id' => $reservationId,
                    'amount_minor' => (int) $reservation->amount_minor,
                    'transferred_on' => $source->transferred_on,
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

        $model = AcademyPaymentSubmission::query()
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

    public function test_reserved_historical_incoming_before_window(): void
    {
        $f = $this->retryAuthorizationFixture();

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $this->retryAuthorizationPayload($f)
        )->assertOk();

        $authorizationId = (int) $response->json('authorization_id');

        $authorization = DB::table(
            'academy_incoming_retry_authorizations'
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
            ->whereNull('recipient_user_id')
            ->where('id', $f['bank_id'])
            ->where('is_active', true)
            ->value('id');

        $this->assertGreaterThan(0, $bankId);

        $service = app(
            AcademyRetryTransferReservationLifecycle::class
        );

        $reserve = fn () => DB::transaction(
            fn () => $service->reserveLocked(
                'incoming',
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

        $submissionTable = 'academy_payment_submissions';
        $reservationTable = 'academy_incoming_retry_reservations';
        $authorizationTable = 'academy_incoming_retry_authorizations';
        $paymentTable = 'academy_payments';
        $eventTable = 'academy_payment_receipt_events';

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
                '/__tests/reserved-incoming-submit',
                function (Request $request) {
                    try {
                        $id = app(
                            AcademyPaymentSubmissionService::class
                        )->submit(
                            $request,
                            (int) $request->input('organization_id'),
                            (int) $request->input('authorization_id'),
                            (int) $request->input('amount_minor'),
                            $request->input('transferred_on'),
                            $request->input('reference'),
                            $request->file('proof'),
                            (int) $request->input('previous_submission_id'),
                            (int) $request->input('reservation_id')
                        );
                    } catch (\DomainException $exception) {
                        if ($exception->getMessage() !== 'This invoice already has a pending payment.') {
                            throw $exception;
                        }

                        return response()->json([
                            'message' => $exception->getMessage(),
                        ], 422);
                    }

                    return response()->json(['id' => $id], 201);
                }
            );

        $payer = User::query()
            ->findOrFail($payerId);

        $this->actingAs($payer);

        $send = function (
            array $overrides = []
        ) use (
            $organizationId,
            $source,
            $reservation,
            $reservationId,
            $submissionId

        ) {
            return $this->post(
                '/__tests/reserved-incoming-submit',
                array_merge([
                    'organization_id' => $organizationId,
                    'authorization_id' => $source->payment_authorization_id,
                    'previous_submission_id' => $submissionId,
                    'reservation_id' => $reservationId,
                    'amount_minor' => (int) $reservation->amount_minor,
                    'transferred_on' => $source->transferred_on,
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

    public function test_reserved_historical_incoming_after_window(): void
    {
        $f = $this->retryAuthorizationFixture();

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $this->retryAuthorizationPayload($f)
        )->assertOk();

        $authorizationId = (int) $response->json('authorization_id');

        $authorization = DB::table(
            'academy_incoming_retry_authorizations'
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
            ->whereNull('recipient_user_id')
            ->where('id', $f['bank_id'])
            ->where('is_active', true)
            ->value('id');

        $this->assertGreaterThan(0, $bankId);

        $service = app(
            AcademyRetryTransferReservationLifecycle::class
        );

        $reserve = fn () => DB::transaction(
            fn () => $service->reserveLocked(
                'incoming',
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

        $submissionTable = 'academy_payment_submissions';
        $reservationTable = 'academy_incoming_retry_reservations';
        $authorizationTable = 'academy_incoming_retry_authorizations';
        $paymentTable = 'academy_payments';
        $eventTable = 'academy_payment_receipt_events';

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
                '/__tests/reserved-incoming-submit',
                function (Request $request) {
                    try {
                        $id = app(
                            AcademyPaymentSubmissionService::class
                        )->submit(
                            $request,
                            (int) $request->input('organization_id'),
                            (int) $request->input('authorization_id'),
                            (int) $request->input('amount_minor'),
                            $request->input('transferred_on'),
                            $request->input('reference'),
                            $request->file('proof'),
                            (int) $request->input('previous_submission_id'),
                            (int) $request->input('reservation_id')
                        );
                    } catch (\DomainException $exception) {
                        if ($exception->getMessage() !== 'This invoice already has a pending payment.') {
                            throw $exception;
                        }

                        return response()->json([
                            'message' => $exception->getMessage(),
                        ], 422);
                    }

                    return response()->json(['id' => $id], 201);
                }
            );

        $payer = User::query()
            ->findOrFail($payerId);

        $this->actingAs($payer);

        $send = function (
            array $overrides = []
        ) use (
            $organizationId,
            $source,
            $reservation,
            $reservationId,
            $submissionId

        ) {
            return $this->post(
                '/__tests/reserved-incoming-submit',
                array_merge([
                    'organization_id' => $organizationId,
                    'authorization_id' => $source->payment_authorization_id,
                    'previous_submission_id' => $submissionId,
                    'reservation_id' => $reservationId,
                    'amount_minor' => (int) $reservation->amount_minor,
                    'transferred_on' => $source->transferred_on,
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

    public function test_reserved_historical_incoming_changed_bank(): void
    {
        $f = $this->retryAuthorizationFixture();

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $this->retryAuthorizationPayload($f)
        )->assertOk();

        $authorizationId = (int) $response->json('authorization_id');

        $authorization = DB::table(
            'academy_incoming_retry_authorizations'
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
            ->whereNull('recipient_user_id')
            ->where('id', $f['bank_id'])
            ->where('is_active', true)
            ->value('id');

        $this->assertGreaterThan(0, $bankId);

        $service = app(
            AcademyRetryTransferReservationLifecycle::class
        );

        $reserve = fn () => DB::transaction(
            fn () => $service->reserveLocked(
                'incoming',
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

        $submissionTable = 'academy_payment_submissions';
        $reservationTable = 'academy_incoming_retry_reservations';
        $authorizationTable = 'academy_incoming_retry_authorizations';
        $paymentTable = 'academy_payments';
        $eventTable = 'academy_payment_receipt_events';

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
                '/__tests/reserved-incoming-submit',
                function (Request $request) {
                    try {
                        $id = app(
                            AcademyPaymentSubmissionService::class
                        )->submit(
                            $request,
                            (int) $request->input('organization_id'),
                            (int) $request->input('authorization_id'),
                            (int) $request->input('amount_minor'),
                            $request->input('transferred_on'),
                            $request->input('reference'),
                            $request->file('proof'),
                            (int) $request->input('previous_submission_id'),
                            (int) $request->input('reservation_id')
                        );
                    } catch (\DomainException $exception) {
                        if ($exception->getMessage() !== 'This invoice already has a pending payment.') {
                            throw $exception;
                        }

                        return response()->json([
                            'message' => $exception->getMessage(),
                        ], 422);
                    }

                    return response()->json(['id' => $id], 201);
                }
            );

        $payer = User::query()
            ->findOrFail($payerId);

        $this->actingAs($payer);

        $send = function (
            array $overrides = []
        ) use (
            $organizationId,
            $source,
            $reservation,
            $reservationId,
            $submissionId

        ) {
            return $this->post(
                '/__tests/reserved-incoming-submit',
                array_merge([
                    'organization_id' => $organizationId,
                    'authorization_id' => $source->payment_authorization_id,
                    'previous_submission_id' => $submissionId,
                    'reservation_id' => $reservationId,
                    'amount_minor' => (int) $reservation->amount_minor,
                    'transferred_on' => $source->transferred_on,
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

        $model = AcademyPaymentSubmission::query()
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

    public function test_reserved_historical_incoming_lifecycle_date(): void
    {
        $f = $this->retryAuthorizationFixture();

        $response = $this->postJson(
            route('academy.payments.retry.change'),
            $this->retryAuthorizationPayload($f)
        )->assertOk();

        $authorizationId = (int) $response->json('authorization_id');

        $authorization = DB::table(
            'academy_incoming_retry_authorizations'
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
            ->whereNull('recipient_user_id')
            ->where('id', $f['bank_id'])
            ->where('is_active', true)
            ->value('id');

        $this->assertGreaterThan(0, $bankId);

        $service = app(
            AcademyRetryTransferReservationLifecycle::class
        );

        $reserve = fn () => DB::transaction(
            fn () => $service->reserveLocked(
                'incoming',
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

        $submissionTable = 'academy_payment_submissions';
        $reservationTable = 'academy_incoming_retry_reservations';
        $authorizationTable = 'academy_incoming_retry_authorizations';
        $paymentTable = 'academy_payments';
        $eventTable = 'academy_payment_receipt_events';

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
                '/__tests/reserved-incoming-submit',
                function (Request $request) {
                    try {
                        $id = app(
                            AcademyPaymentSubmissionService::class
                        )->submit(
                            $request,
                            (int) $request->input('organization_id'),
                            (int) $request->input('authorization_id'),
                            (int) $request->input('amount_minor'),
                            $request->input('transferred_on'),
                            $request->input('reference'),
                            $request->file('proof'),
                            (int) $request->input('previous_submission_id'),
                            (int) $request->input('reservation_id')
                        );
                    } catch (\DomainException $exception) {
                        if ($exception->getMessage() !== 'This invoice already has a pending payment.') {
                            throw $exception;
                        }

                        return response()->json([
                            'message' => $exception->getMessage(),
                        ], 422);
                    }

                    return response()->json(['id' => $id], 201);
                }
            );

        $payer = User::query()
            ->findOrFail($payerId);

        $this->actingAs($payer);

        $send = function (
            array $overrides = []
        ) use (
            $organizationId,
            $source,
            $reservation,
            $reservationId,
            $submissionId

        ) {
            return $this->post(
                '/__tests/reserved-incoming-submit',
                array_merge([
                    'organization_id' => $organizationId,
                    'authorization_id' => $source->payment_authorization_id,
                    'previous_submission_id' => $submissionId,
                    'reservation_id' => $reservationId,
                    'amount_minor' => (int) $reservation->amount_minor,
                    'transferred_on' => $source->transferred_on,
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

        AcademyPaymentSubmission::created(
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

    public function test_settlement_receipt_protection_unverified(): void
    {
        $f = $this->submissionFixture();

        $submissionId = $this->incomingSettlementPending($f);

        $this->configureFinancialLifecycleModules(
            ['coaching'],
            (int) $f['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $organizationId = (int) $this->academy->id;

        $this->assertSame(
            AcademySettlementAccessPolicy::SETTLEMENT_ONLY,
            app(AcademySettlementAccessPolicy::class)
                ->mode($organizationId, 'finance')
        );

        $submission = DB::table('academy_payment_submissions')
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId)
            ->first();

        $this->assertNotNull($submission);
        $this->assertSame('pending', $submission->status);

        $disk = Storage::disk('local');

        $this->assertTrue(
            $disk->exists($submission->proof_path)
        );

        $originalProof = $disk->get($submission->proof_path);

        $this->assertSame(
            $submission->proof_sha256,
            hash('sha256', $originalProof)
        );

        $tables = [
            'academy_payment_submissions',
            'academy_invoices',
            'academy_payments',
            'academy_payment_allocations',
            'academy_payment_receipt_events',
        ];

        $snapshot = function () use ($tables, $organizationId): array {
            $rows = [];

            foreach ($tables as $table) {
                $rows[$table] = DB::table($table)
                    ->where('organization_id', $organizationId)
                    ->orderBy('id')
                    ->get()
                    ->map(fn ($row) => (array) $row)
                    ->all();
            }

            return $rows;
        };

        $before = $snapshot();

        $this->assertCount(0, $before['academy_payments']);

        $overrides = [
            'receipt_verified' => true,
            'actual_amount' => (int) $submission->amount_minor,
        ];

        $overrides['receipt_verified'] = false;

        $this->incomingSettlementConfirm(
            $f,
            $submissionId,
            $overrides
        )->assertStatus(422)
            ->assertJsonPath('message', 'Actual bank receipt must be verified.');

        $this->assertSame($before, $snapshot());

        $this->assertSame(0, DB::transactionLevel());

        $disk->put(
            $submission->proof_path,
            $originalProof
        );

        $overrides['receipt_verified'] = true;

        $this->incomingSettlementConfirm(
            $f,
            $submissionId,
            $overrides
        )->assertOk();

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $submissionId,
                'organization_id' => $organizationId,
                'status' => 'confirmed',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payments',
            [
                'organization_id' => $organizationId,
                'submission_id' => $submissionId,
                'amount_minor' => (int) $submission->amount_minor,
                'confirmed_by' => (int) $f['owner']->id,
            ]
        );

        $this->assertSame(
            1,
            DB::table('academy_payments')
                ->where('organization_id', $organizationId)
                ->where('submission_id', $submissionId)
                ->count()
        );

        $this->assertSame(
            $submission->proof_sha256,
            hash(
                'sha256',
                $disk->get($submission->proof_path)
            )
        );

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_settlement_receipt_protection_missing_proof(): void
    {
        $f = $this->submissionFixture();

        $submissionId = $this->incomingSettlementPending($f);

        $this->configureFinancialLifecycleModules(
            ['coaching'],
            (int) $f['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $organizationId = (int) $this->academy->id;

        $this->assertSame(
            AcademySettlementAccessPolicy::SETTLEMENT_ONLY,
            app(AcademySettlementAccessPolicy::class)
                ->mode($organizationId, 'finance')
        );

        $submission = DB::table('academy_payment_submissions')
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId)
            ->first();

        $this->assertNotNull($submission);
        $this->assertSame('pending', $submission->status);

        $disk = Storage::disk('local');

        $this->assertTrue(
            $disk->exists($submission->proof_path)
        );

        $originalProof = $disk->get($submission->proof_path);

        $this->assertSame(
            $submission->proof_sha256,
            hash('sha256', $originalProof)
        );

        $tables = [
            'academy_payment_submissions',
            'academy_invoices',
            'academy_payments',
            'academy_payment_allocations',
            'academy_payment_receipt_events',
        ];

        $snapshot = function () use ($tables, $organizationId): array {
            $rows = [];

            foreach ($tables as $table) {
                $rows[$table] = DB::table($table)
                    ->where('organization_id', $organizationId)
                    ->orderBy('id')
                    ->get()
                    ->map(fn ($row) => (array) $row)
                    ->all();
            }

            return $rows;
        };

        $before = $snapshot();

        $this->assertCount(0, $before['academy_payments']);

        $overrides = [
            'receipt_verified' => true,
            'actual_amount' => (int) $submission->amount_minor,
        ];

        $disk->delete($submission->proof_path);

        $this->incomingSettlementConfirm(
            $f,
            $submissionId,
            $overrides
        )->assertStatus(422)
            ->assertJsonPath('message', 'Payment proof is unavailable.');

        $this->assertSame($before, $snapshot());

        $this->assertSame(0, DB::transactionLevel());

        $disk->put(
            $submission->proof_path,
            $originalProof
        );

        $overrides['receipt_verified'] = true;

        $this->incomingSettlementConfirm(
            $f,
            $submissionId,
            $overrides
        )->assertOk();

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $submissionId,
                'organization_id' => $organizationId,
                'status' => 'confirmed',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payments',
            [
                'organization_id' => $organizationId,
                'submission_id' => $submissionId,
                'amount_minor' => (int) $submission->amount_minor,
                'confirmed_by' => (int) $f['owner']->id,
            ]
        );

        $this->assertSame(
            1,
            DB::table('academy_payments')
                ->where('organization_id', $organizationId)
                ->where('submission_id', $submissionId)
                ->count()
        );

        $this->assertSame(
            $submission->proof_sha256,
            hash(
                'sha256',
                $disk->get($submission->proof_path)
            )
        );

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_settlement_receipt_protection_tampered_proof(): void
    {
        $f = $this->submissionFixture();

        $submissionId = $this->incomingSettlementPending($f);

        $this->configureFinancialLifecycleModules(
            ['coaching'],
            (int) $f['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $organizationId = (int) $this->academy->id;

        $this->assertSame(
            AcademySettlementAccessPolicy::SETTLEMENT_ONLY,
            app(AcademySettlementAccessPolicy::class)
                ->mode($organizationId, 'finance')
        );

        $submission = DB::table('academy_payment_submissions')
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId)
            ->first();

        $this->assertNotNull($submission);
        $this->assertSame('pending', $submission->status);

        $disk = Storage::disk('local');

        $this->assertTrue(
            $disk->exists($submission->proof_path)
        );

        $originalProof = $disk->get($submission->proof_path);

        $this->assertSame(
            $submission->proof_sha256,
            hash('sha256', $originalProof)
        );

        $tables = [
            'academy_payment_submissions',
            'academy_invoices',
            'academy_payments',
            'academy_payment_allocations',
            'academy_payment_receipt_events',
        ];

        $snapshot = function () use ($tables, $organizationId): array {
            $rows = [];

            foreach ($tables as $table) {
                $rows[$table] = DB::table($table)
                    ->where('organization_id', $organizationId)
                    ->orderBy('id')
                    ->get()
                    ->map(fn ($row) => (array) $row)
                    ->all();
            }

            return $rows;
        };

        $before = $snapshot();

        $this->assertCount(0, $before['academy_payments']);

        $overrides = [
            'receipt_verified' => true,
            'actual_amount' => (int) $submission->amount_minor,
        ];

        $disk->put($submission->proof_path, 'Modified proof.');

        $this->incomingSettlementConfirm(
            $f,
            $submissionId,
            $overrides
        )->assertStatus(422)
            ->assertJsonPath('message', 'Payment proof integrity check failed.');

        $this->assertSame($before, $snapshot());

        $this->assertSame(0, DB::transactionLevel());

        $disk->put(
            $submission->proof_path,
            $originalProof
        );

        $overrides['receipt_verified'] = true;

        $this->incomingSettlementConfirm(
            $f,
            $submissionId,
            $overrides
        )->assertOk();

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $submissionId,
                'organization_id' => $organizationId,
                'status' => 'confirmed',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payments',
            [
                'organization_id' => $organizationId,
                'submission_id' => $submissionId,
                'amount_minor' => (int) $submission->amount_minor,
                'confirmed_by' => (int) $f['owner']->id,
            ]
        );

        $this->assertSame(
            1,
            DB::table('academy_payments')
                ->where('organization_id', $organizationId)
                ->where('submission_id', $submissionId)
                ->count()
        );

        $this->assertSame(
            $submission->proof_sha256,
            hash(
                'sha256',
                $disk->get($submission->proof_path)
            )
        );

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_operational_receipt_protection_unverified(): void
    {
        $f = $this->submissionFixture();

        $submissionId = $this->incomingSettlementPending($f);

        $this->configureFinancialLifecycleModules(
            ['coaching', 'finance'],
            (int) $f['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $organizationId = (int) $this->academy->id;

        $this->assertSame(
            AcademySettlementAccessPolicy::OPERATIONAL,
            app(AcademySettlementAccessPolicy::class)
                ->mode($organizationId, 'finance')
        );

        $submission = DB::table('academy_payment_submissions')
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId)
            ->first();

        $this->assertNotNull($submission);
        $this->assertSame('pending', $submission->status);

        $disk = Storage::disk('local');

        $this->assertTrue(
            $disk->exists($submission->proof_path)
        );

        $originalProof = $disk->get($submission->proof_path);

        $this->assertSame(
            $submission->proof_sha256,
            hash('sha256', $originalProof)
        );

        $tables = [
            'academy_payment_submissions',
            'academy_invoices',
            'academy_payments',
            'academy_payment_allocations',
            'academy_payment_receipt_events',
        ];

        $snapshot = function () use ($tables, $organizationId): array {
            $rows = [];

            foreach ($tables as $table) {
                $rows[$table] = DB::table($table)
                    ->where('organization_id', $organizationId)
                    ->orderBy('id')
                    ->get()
                    ->map(fn ($row) => (array) $row)
                    ->all();
            }

            return $rows;
        };

        $before = $snapshot();

        $this->assertCount(0, $before['academy_payments']);

        $overrides = [
            'receipt_verified' => true,
            'actual_amount' => (int) $submission->amount_minor,
        ];

        $overrides['receipt_verified'] = false;

        $this->incomingSettlementConfirm(
            $f,
            $submissionId,
            $overrides
        )->assertStatus(422)
            ->assertJsonPath('message', 'Actual bank receipt must be verified.');

        $this->assertSame($before, $snapshot());

        $this->assertSame(0, DB::transactionLevel());

        $disk->put(
            $submission->proof_path,
            $originalProof
        );

        $overrides['receipt_verified'] = true;

        $this->incomingSettlementConfirm(
            $f,
            $submissionId,
            $overrides
        )->assertOk();

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $submissionId,
                'organization_id' => $organizationId,
                'status' => 'confirmed',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payments',
            [
                'organization_id' => $organizationId,
                'submission_id' => $submissionId,
                'amount_minor' => (int) $submission->amount_minor,
                'confirmed_by' => (int) $f['owner']->id,
            ]
        );

        $this->assertSame(
            1,
            DB::table('academy_payments')
                ->where('organization_id', $organizationId)
                ->where('submission_id', $submissionId)
                ->count()
        );

        $this->assertSame(
            $submission->proof_sha256,
            hash(
                'sha256',
                $disk->get($submission->proof_path)
            )
        );

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_operational_receipt_protection_missing_proof(): void
    {
        $f = $this->submissionFixture();

        $submissionId = $this->incomingSettlementPending($f);

        $this->configureFinancialLifecycleModules(
            ['coaching', 'finance'],
            (int) $f['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $organizationId = (int) $this->academy->id;

        $this->assertSame(
            AcademySettlementAccessPolicy::OPERATIONAL,
            app(AcademySettlementAccessPolicy::class)
                ->mode($organizationId, 'finance')
        );

        $submission = DB::table('academy_payment_submissions')
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId)
            ->first();

        $this->assertNotNull($submission);
        $this->assertSame('pending', $submission->status);

        $disk = Storage::disk('local');

        $this->assertTrue(
            $disk->exists($submission->proof_path)
        );

        $originalProof = $disk->get($submission->proof_path);

        $this->assertSame(
            $submission->proof_sha256,
            hash('sha256', $originalProof)
        );

        $tables = [
            'academy_payment_submissions',
            'academy_invoices',
            'academy_payments',
            'academy_payment_allocations',
            'academy_payment_receipt_events',
        ];

        $snapshot = function () use ($tables, $organizationId): array {
            $rows = [];

            foreach ($tables as $table) {
                $rows[$table] = DB::table($table)
                    ->where('organization_id', $organizationId)
                    ->orderBy('id')
                    ->get()
                    ->map(fn ($row) => (array) $row)
                    ->all();
            }

            return $rows;
        };

        $before = $snapshot();

        $this->assertCount(0, $before['academy_payments']);

        $overrides = [
            'receipt_verified' => true,
            'actual_amount' => (int) $submission->amount_minor,
        ];

        $disk->delete($submission->proof_path);

        $this->incomingSettlementConfirm(
            $f,
            $submissionId,
            $overrides
        )->assertStatus(422)
            ->assertJsonPath('message', 'Payment proof is unavailable.');

        $this->assertSame($before, $snapshot());

        $this->assertSame(0, DB::transactionLevel());

        $disk->put(
            $submission->proof_path,
            $originalProof
        );

        $overrides['receipt_verified'] = true;

        $this->incomingSettlementConfirm(
            $f,
            $submissionId,
            $overrides
        )->assertOk();

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $submissionId,
                'organization_id' => $organizationId,
                'status' => 'confirmed',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payments',
            [
                'organization_id' => $organizationId,
                'submission_id' => $submissionId,
                'amount_minor' => (int) $submission->amount_minor,
                'confirmed_by' => (int) $f['owner']->id,
            ]
        );

        $this->assertSame(
            1,
            DB::table('academy_payments')
                ->where('organization_id', $organizationId)
                ->where('submission_id', $submissionId)
                ->count()
        );

        $this->assertSame(
            $submission->proof_sha256,
            hash(
                'sha256',
                $disk->get($submission->proof_path)
            )
        );

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_operational_receipt_protection_tampered_proof(): void
    {
        $f = $this->submissionFixture();

        $submissionId = $this->incomingSettlementPending($f);

        $this->configureFinancialLifecycleModules(
            ['coaching', 'finance'],
            (int) $f['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $organizationId = (int) $this->academy->id;

        $this->assertSame(
            AcademySettlementAccessPolicy::OPERATIONAL,
            app(AcademySettlementAccessPolicy::class)
                ->mode($organizationId, 'finance')
        );

        $submission = DB::table('academy_payment_submissions')
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId)
            ->first();

        $this->assertNotNull($submission);
        $this->assertSame('pending', $submission->status);

        $disk = Storage::disk('local');

        $this->assertTrue(
            $disk->exists($submission->proof_path)
        );

        $originalProof = $disk->get($submission->proof_path);

        $this->assertSame(
            $submission->proof_sha256,
            hash('sha256', $originalProof)
        );

        $tables = [
            'academy_payment_submissions',
            'academy_invoices',
            'academy_payments',
            'academy_payment_allocations',
            'academy_payment_receipt_events',
        ];

        $snapshot = function () use ($tables, $organizationId): array {
            $rows = [];

            foreach ($tables as $table) {
                $rows[$table] = DB::table($table)
                    ->where('organization_id', $organizationId)
                    ->orderBy('id')
                    ->get()
                    ->map(fn ($row) => (array) $row)
                    ->all();
            }

            return $rows;
        };

        $before = $snapshot();

        $this->assertCount(0, $before['academy_payments']);

        $overrides = [
            'receipt_verified' => true,
            'actual_amount' => (int) $submission->amount_minor,
        ];

        $disk->put($submission->proof_path, 'Modified proof.');

        $this->incomingSettlementConfirm(
            $f,
            $submissionId,
            $overrides
        )->assertStatus(422)
            ->assertJsonPath('message', 'Payment proof integrity check failed.');

        $this->assertSame($before, $snapshot());

        $this->assertSame(0, DB::transactionLevel());

        $disk->put(
            $submission->proof_path,
            $originalProof
        );

        $overrides['receipt_verified'] = true;

        $this->incomingSettlementConfirm(
            $f,
            $submissionId,
            $overrides
        )->assertOk();

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $submissionId,
                'organization_id' => $organizationId,
                'status' => 'confirmed',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payments',
            [
                'organization_id' => $organizationId,
                'submission_id' => $submissionId,
                'amount_minor' => (int) $submission->amount_minor,
                'confirmed_by' => (int) $f['owner']->id,
            ]
        );

        $this->assertSame(
            1,
            DB::table('academy_payments')
                ->where('organization_id', $organizationId)
                ->where('submission_id', $submissionId)
                ->count()
        );

        $this->assertSame(
            $submission->proof_sha256,
            hash(
                'sha256',
                $disk->get($submission->proof_path)
            )
        );

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_operational_receipt_protection_null_verification(): void
    {
        $f = $this->submissionFixture();

        $submissionId = $this->incomingSettlementPending($f);

        $this->configureFinancialLifecycleModules(
            ['coaching', 'finance'],
            (int) $f['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $organizationId = (int) $this->academy->id;

        $this->assertSame(
            AcademySettlementAccessPolicy::OPERATIONAL,
            app(AcademySettlementAccessPolicy::class)
                ->mode($organizationId, 'finance')
        );

        $submission = DB::table('academy_payment_submissions')
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId)
            ->first();

        $this->assertNotNull($submission);
        $this->assertSame('pending', $submission->status);

        $disk = Storage::disk('local');

        $this->assertTrue(
            $disk->exists($submission->proof_path)
        );

        $originalProof = $disk->get($submission->proof_path);

        $this->assertSame(
            $submission->proof_sha256,
            hash('sha256', $originalProof)
        );

        $tables = [
            'academy_payment_submissions',
            'academy_invoices',
            'academy_payments',
            'academy_payment_allocations',
            'academy_payment_receipt_events',
        ];

        $snapshot = function () use ($tables, $organizationId): array {
            $rows = [];

            foreach ($tables as $table) {
                $rows[$table] = DB::table($table)
                    ->where('organization_id', $organizationId)
                    ->orderBy('id')
                    ->get()
                    ->map(fn ($row) => (array) $row)
                    ->all();
            }

            return $rows;
        };

        $before = $snapshot();

        $this->assertCount(0, $before['academy_payments']);

        $overrides = [
            'receipt_verified' => true,
            'actual_amount' => (int) $submission->amount_minor,
        ];

        $overrides['receipt_verified'] = null;

        $this->incomingSettlementConfirm(
            $f,
            $submissionId,
            $overrides
        )->assertStatus(422)
            ->assertJsonPath('message', 'Actual bank receipt must be verified.');

        $this->assertSame($before, $snapshot());

        $this->assertSame(0, DB::transactionLevel());

        $disk->put(
            $submission->proof_path,
            $originalProof
        );

        $overrides['receipt_verified'] = true;

        $this->incomingSettlementConfirm(
            $f,
            $submissionId,
            $overrides
        )->assertOk();

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $submissionId,
                'organization_id' => $organizationId,
                'status' => 'confirmed',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payments',
            [
                'organization_id' => $organizationId,
                'submission_id' => $submissionId,
                'amount_minor' => (int) $submission->amount_minor,
                'confirmed_by' => (int) $f['owner']->id,
            ]
        );

        $this->assertSame(
            1,
            DB::table('academy_payments')
                ->where('organization_id', $organizationId)
                ->where('submission_id', $submissionId)
                ->count()
        );

        $this->assertSame(
            $submission->proof_sha256,
            hash(
                'sha256',
                $disk->get($submission->proof_path)
            )
        );

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_direct_receipt_omission_settlement(): void
    {
        $f = $this->submissionFixture();

        $submissionId = $this->incomingSettlementPending($f);

        $this->configureFinancialLifecycleModules(
            ['coaching'],
            (int) $f['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $organizationId = (int) $this->academy->id;

        $this->assertSame(
            AcademySettlementAccessPolicy::SETTLEMENT_ONLY,
            app(AcademySettlementAccessPolicy::class)
                ->mode($organizationId, 'finance')
        );

        $submission = DB::table('academy_payment_submissions')
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId)
            ->first();

        $this->assertNotNull($submission);
        $this->assertSame('pending', $submission->status);

        $disk = Storage::disk('local');

        $this->assertTrue(
            $disk->exists($submission->proof_path)
        );

        $originalProof = $disk->get($submission->proof_path);

        $this->assertSame(
            $submission->proof_sha256,
            hash('sha256', $originalProof)
        );

        $tables = [
            'academy_payment_submissions',
            'academy_invoices',
            'academy_payments',
            'academy_payment_allocations',
            'academy_payment_receipt_events',
        ];

        $snapshot = function () use ($tables, $organizationId): array {
            $rows = [];

            foreach ($tables as $table) {
                $rows[$table] = DB::table($table)
                    ->where('organization_id', $organizationId)
                    ->orderBy('id')
                    ->get()
                    ->map(fn ($row) => (array) $row)
                    ->all();
            }

            return $rows;
        };

        $before = $snapshot();

        $this->assertCount(0, $before['academy_payments']);

        $overrides = [
            'receipt_verified' => true,
            'actual_amount' => (int) $submission->amount_minor,
        ];

        $this->asReceiptOwner($f);

        $payload = $this->reviewPayload(
            $f,
            $submissionId,
            $overrides
        );

        $service = app(
            AcademyPaymentReceiptService::class
        );

        $reached = false;

        Route::middleware([
            'web',
            'auth',
        ])->post(
            '/__tests/direct-receipt-omission',
            function (Request $request) use (
                $service,
                &$reached
            ) {
                $reached = true;

                try {
                    // Intentionally omit receiptVerified.
                    // Do not pass false or null.
                    $service->confirm(
                        $request,
                        (int) $request->input('organization_id'),
                        (int) $request->input('submission_id'),
                        (int) $request->input('actual_amount'),
                        $request->input('received_on'),
                        $request->input('bank_reference')
                    );

                    return response()->json([
                        'unexpected_confirmation' => true,
                    ]);
                } catch (\DomainException $exception) {
                    return response()->json([
                        'message' => $exception->getMessage(),
                    ], 422);
                }
            }
        );

        unset($payload['receipt_verified']);

        $this->assertArrayNotHasKey(
            'receipt_verified',
            $payload
        );

        $this->postJson(
            '/__tests/direct-receipt-omission',
            $payload
        )->assertStatus(422)
            ->assertJsonPath(
                'message',
                'Actual bank receipt must be verified.'
            );

        $this->assertTrue($reached);

        $this->assertSame($before, $snapshot());

        $this->assertSame(0, DB::transactionLevel());

        $disk->put(
            $submission->proof_path,
            $originalProof
        );

        $overrides['receipt_verified'] = true;

        $this->incomingSettlementConfirm(
            $f,
            $submissionId,
            $overrides
        )->assertOk();

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $submissionId,
                'organization_id' => $organizationId,
                'status' => 'confirmed',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payments',
            [
                'organization_id' => $organizationId,
                'submission_id' => $submissionId,
                'amount_minor' => (int) $submission->amount_minor,
                'confirmed_by' => (int) $f['owner']->id,
            ]
        );

        $this->assertSame(
            1,
            DB::table('academy_payments')
                ->where('organization_id', $organizationId)
                ->where('submission_id', $submissionId)
                ->count()
        );

        $this->assertSame(
            $submission->proof_sha256,
            hash(
                'sha256',
                $disk->get($submission->proof_path)
            )
        );

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_direct_receipt_omission_operational(): void
    {
        $f = $this->submissionFixture();

        $submissionId = $this->incomingSettlementPending($f);

        $this->configureFinancialLifecycleModules(
            ['coaching', 'finance'],
            (int) $f['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $organizationId = (int) $this->academy->id;

        $this->assertSame(
            AcademySettlementAccessPolicy::OPERATIONAL,
            app(AcademySettlementAccessPolicy::class)
                ->mode($organizationId, 'finance')
        );

        $submission = DB::table('academy_payment_submissions')
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId)
            ->first();

        $this->assertNotNull($submission);
        $this->assertSame('pending', $submission->status);

        $disk = Storage::disk('local');

        $this->assertTrue(
            $disk->exists($submission->proof_path)
        );

        $originalProof = $disk->get($submission->proof_path);

        $this->assertSame(
            $submission->proof_sha256,
            hash('sha256', $originalProof)
        );

        $tables = [
            'academy_payment_submissions',
            'academy_invoices',
            'academy_payments',
            'academy_payment_allocations',
            'academy_payment_receipt_events',
        ];

        $snapshot = function () use ($tables, $organizationId): array {
            $rows = [];

            foreach ($tables as $table) {
                $rows[$table] = DB::table($table)
                    ->where('organization_id', $organizationId)
                    ->orderBy('id')
                    ->get()
                    ->map(fn ($row) => (array) $row)
                    ->all();
            }

            return $rows;
        };

        $before = $snapshot();

        $this->assertCount(0, $before['academy_payments']);

        $overrides = [
            'receipt_verified' => true,
            'actual_amount' => (int) $submission->amount_minor,
        ];

        $this->asReceiptOwner($f);

        $payload = $this->reviewPayload(
            $f,
            $submissionId,
            $overrides
        );

        $service = app(
            AcademyPaymentReceiptService::class
        );

        $reached = false;

        Route::middleware([
            'web',
            'auth',
        ])->post(
            '/__tests/direct-receipt-omission',
            function (Request $request) use (
                $service,
                &$reached
            ) {
                $reached = true;

                try {
                    // Intentionally omit receiptVerified.
                    // Do not pass false or null.
                    $service->confirm(
                        $request,
                        (int) $request->input('organization_id'),
                        (int) $request->input('submission_id'),
                        (int) $request->input('actual_amount'),
                        $request->input('received_on'),
                        $request->input('bank_reference')
                    );

                    return response()->json([
                        'unexpected_confirmation' => true,
                    ]);
                } catch (\DomainException $exception) {
                    return response()->json([
                        'message' => $exception->getMessage(),
                    ], 422);
                }
            }
        );

        unset($payload['receipt_verified']);

        $this->assertArrayNotHasKey(
            'receipt_verified',
            $payload
        );

        $this->postJson(
            '/__tests/direct-receipt-omission',
            $payload
        )->assertStatus(422)
            ->assertJsonPath(
                'message',
                'Actual bank receipt must be verified.'
            );

        $this->assertTrue($reached);

        $this->assertSame($before, $snapshot());

        $this->assertSame(0, DB::transactionLevel());

        $disk->put(
            $submission->proof_path,
            $originalProof
        );

        $overrides['receipt_verified'] = true;

        $this->incomingSettlementConfirm(
            $f,
            $submissionId,
            $overrides
        )->assertOk();

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $submissionId,
                'organization_id' => $organizationId,
                'status' => 'confirmed',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payments',
            [
                'organization_id' => $organizationId,
                'submission_id' => $submissionId,
                'amount_minor' => (int) $submission->amount_minor,
                'confirmed_by' => (int) $f['owner']->id,
            ]
        );

        $this->assertSame(
            1,
            DB::table('academy_payments')
                ->where('organization_id', $organizationId)
                ->where('submission_id', $submissionId)
                ->count()
        );

        $this->assertSame(
            $submission->proof_sha256,
            hash(
                'sha256',
                $disk->get($submission->proof_path)
            )
        );

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_direct_receipt_omission_legacy(): void
    {
        $f = $this->submissionFixture();

        $submissionId = $this->incomingSettlementPending($f);

        config([
            'academy-modules.enforcement_enabled' => false,
            'academy-modules.settlement_integration_enabled' => false,
        ]);

        $organizationId = (int) $this->academy->id;

        $this->assertFalse(
            config('academy-modules.enforcement_enabled')
        );

        $this->assertFalse(
            config('academy-modules.settlement_integration_enabled')
        );

        $submission = DB::table('academy_payment_submissions')
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId)
            ->first();

        $this->assertNotNull($submission);
        $this->assertSame('pending', $submission->status);

        $disk = Storage::disk('local');

        $this->assertTrue(
            $disk->exists($submission->proof_path)
        );

        $originalProof = $disk->get($submission->proof_path);

        $this->assertSame(
            $submission->proof_sha256,
            hash('sha256', $originalProof)
        );

        $tables = [
            'academy_payment_submissions',
            'academy_invoices',
            'academy_payments',
            'academy_payment_allocations',
            'academy_payment_receipt_events',
        ];

        $snapshot = function () use ($tables, $organizationId): array {
            $rows = [];

            foreach ($tables as $table) {
                $rows[$table] = DB::table($table)
                    ->where('organization_id', $organizationId)
                    ->orderBy('id')
                    ->get()
                    ->map(fn ($row) => (array) $row)
                    ->all();
            }

            return $rows;
        };

        $before = $snapshot();

        $this->assertCount(0, $before['academy_payments']);

        $overrides = [
            'receipt_verified' => true,
            'actual_amount' => (int) $submission->amount_minor,
        ];

        $this->asReceiptOwner($f);

        $payload = $this->reviewPayload(
            $f,
            $submissionId,
            $overrides
        );

        $service = app(
            AcademyPaymentReceiptService::class
        );

        $reached = false;

        Route::middleware([
            'web',
            'auth',
        ])->post(
            '/__tests/direct-receipt-omission',
            function (Request $request) use (
                $service,
                &$reached
            ) {
                $reached = true;

                try {
                    // Intentionally omit receiptVerified.
                    // Do not pass false or null.
                    $service->confirm(
                        $request,
                        (int) $request->input('organization_id'),
                        (int) $request->input('submission_id'),
                        (int) $request->input('actual_amount'),
                        $request->input('received_on'),
                        $request->input('bank_reference')
                    );

                    return response()->json([
                        'unexpected_confirmation' => true,
                    ]);
                } catch (\DomainException $exception) {
                    return response()->json([
                        'message' => $exception->getMessage(),
                    ], 422);
                }
            }
        );

        unset($payload['receipt_verified']);

        $this->assertArrayNotHasKey(
            'receipt_verified',
            $payload
        );

        $this->postJson(
            '/__tests/direct-receipt-omission',
            $payload
        )->assertStatus(422)
            ->assertJsonPath(
                'message',
                'Actual bank receipt must be verified.'
            );

        $this->assertTrue($reached);

        $this->assertSame($before, $snapshot());

        $this->assertSame(0, DB::transactionLevel());

        $disk->put(
            $submission->proof_path,
            $originalProof
        );

        $overrides['receipt_verified'] = true;

        $this->incomingSettlementConfirm(
            $f,
            $submissionId,
            $overrides
        )->assertOk();

        $this->assertDatabaseHas(
            'academy_payment_submissions',
            [
                'id' => $submissionId,
                'organization_id' => $organizationId,
                'status' => 'confirmed',
            ]
        );

        $this->assertDatabaseHas(
            'academy_payments',
            [
                'organization_id' => $organizationId,
                'submission_id' => $submissionId,
                'amount_minor' => (int) $submission->amount_minor,
                'confirmed_by' => (int) $f['owner']->id,
            ]
        );

        $this->assertSame(
            1,
            DB::table('academy_payments')
                ->where('organization_id', $organizationId)
                ->where('submission_id', $submissionId)
                ->count()
        );

        $this->assertSame(
            $submission->proof_sha256,
            hash(
                'sha256',
                $disk->get($submission->proof_path)
            )
        );

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_settlement_http_incoming_workspace(): void
    {
        $f = $this->submissionFixture();

        $submissionId = $this->incomingSettlementPending($f);

        $this->configureFinancialLifecycleModules(
            ['coaching'],
            (int) $f['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $submission = DB::table('academy_payment_submissions')
            ->where('id', $submissionId)
            ->first();

        $this->assertNotNull($submission);

        $organizationId = (int) $submission->organization_id;

        $this->assertSame(
            'settlement_only',
            app(AcademySettlementAccessPolicy::class)
                ->mode($organizationId, 'finance')
        );

        $this->asReceiptOwner($f);

        $response = $this->get(route('academy.payments.index'));

        $response->assertOk();

        $response->assertViewHas(
            'submissions',
            fn ($items) => $items->contains(
                fn ($item) => (int) $item->id === $submissionId
            )
        );

        $this->assertStringContainsString(
            'no-store',
            (string) $response->headers->get('Cache-Control')
        );

        $this->assertDatabaseHas('academy_payment_submissions', [
            'id' => $submissionId,
            'status' => 'pending',
        ]);

        $this->assertDatabaseMissing('academy_payments', [
            'organization_id' => $organizationId,
            'submission_id' => $submissionId,
        ]);

        $response->assertViewHas('settlementOnly', true);
        $response->assertSee('data-settlement-only="true"', false);
        $response->assertSee('Historical payment settlement');
        $response->assertSee('Payment Settlement');

        $response->assertDontSee(
            route('academy.payments.authorizations.index'),
            false
        );
        $response->assertDontSee(
            route('academy.operations.outgoing.index'),
            false
        );
        $response->assertSee(
            route('academy.payments.proof.download', [
                'organizationId' => $submission->organization_id,
                'submissionId' => $submissionId,
            ]),
            false
        );

        $this->assertFalse(
            app(AcademyModuleRuntime::class)
                ->enabled((int) $submission->organization_id, 'finance')
        );
    }

    public function test_settlement_http_incoming_verified_receipt(): void
    {
        $f = $this->submissionFixture();

        $submissionId = $this->incomingSettlementPending($f);

        $this->configureFinancialLifecycleModules(
            ['coaching'],
            (int) $f['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $submission = DB::table('academy_payment_submissions')
            ->where('id', $submissionId)
            ->first();

        $this->assertNotNull($submission);

        $organizationId = (int) $submission->organization_id;

        $amount = (int) $submission->amount_minor;

        $this->assertGreaterThan(0, $amount);

        $this->assertSame(
            'settlement_only',
            app(AcademySettlementAccessPolicy::class)
                ->mode($organizationId, 'finance')
        );

        $this->asReceiptOwner($f);

        $payload = [
            'organization_id' => $organizationId,
            'submission_id' => $submissionId,
            'operation' => 'confirm',
            'actual_amount' => number_format($amount / 100, 2, '.', ''),
            'received_on' => $f['today'],
            'bank_reference' => 'SETTLEMENT-HTTP-'.uniqid(),
        ];

        $tables = [
            'academy_payment_submissions',
            'academy_invoices',
            'academy_payments',
            'academy_payment_allocations',
            'academy_payment_receipt_events',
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

            return serialize($result);
        };

        $before = $snapshot();

        // Missing acknowledgement must be rejected at the real HTTP boundary.
        $this->postJson(
            route('academy.payments.review'),
            $payload
        )->assertUnprocessable()
            ->assertJsonValidationErrors('receipt_verified');

        $this->assertSame($before, $snapshot());

        // Explicit false must also be rejected.
        $this->postJson(
            route('academy.payments.review'),
            array_merge($payload, ['receipt_verified' => false])
        )->assertUnprocessable()
            ->assertJsonValidationErrors('receipt_verified');

        $this->assertSame($before, $snapshot());

        // A foreign organization cannot be supplied by the client.
        $this->postJson(
            route('academy.payments.review'),
            array_merge($payload, [
                'organization_id' => PHP_INT_MAX,
                'receipt_verified' => true,
            ])
        )->assertForbidden();

        $this->assertSame($before, $snapshot());

        $this->assertDatabaseMissing('academy_payments', [
            'organization_id' => $organizationId,
            'submission_id' => $submissionId,
        ]);

        $this->post(
            route('academy.payments.review'),
            array_merge($payload, ['receipt_verified' => '1'])
        )->assertRedirect(route('academy.payments.index'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('academy_payment_submissions', [
            'id' => $submissionId,
            'organization_id' => $organizationId,
            'status' => 'confirmed',
        ]);

        $this->assertSame(
            1,
            DB::table('academy_payments')
                ->where('organization_id', $organizationId)
                ->where('submission_id', $submissionId)
                ->count()
        );

        $this->assertDatabaseHas('academy_payments', [
            'organization_id' => $organizationId,
            'submission_id' => $submissionId,
            'amount_minor' => $amount,
            'confirmed_by' => $f['owner']->id,
        ]);

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_settlement_http_incoming_default_flag_denied(): void
    {
        $f = $this->submissionFixture();

        $submissionId = $this->incomingSettlementPending($f);

        $this->configureFinancialLifecycleModules(
            ['coaching'],
            (int) $f['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => false,
        ]);

        $this->asReceiptOwner($f);

        $this->get(
            route('academy.payments.index')
        )->assertForbidden();

        $this->assertDatabaseHas('academy_payment_submissions', [
            'id' => $submissionId,
            'status' => 'pending',
        ]);

        $this->assertDatabaseMissing('academy_payments', [
            'submission_id' => $submissionId,
        ]);
    }

    public function test_settlement_http_proof_designated_owner(): void
    {
        $f = $this->submissionFixture();

        $submissionId = $this->incomingSettlementPending($f);

        $this->configureFinancialLifecycleModules(
            ['coaching'],
            (int) $f['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $organizationId = (int) $this->academy->id;

        $this->assertSame(
            'settlement_only',
            app(AcademySettlementAccessPolicy::class)
                ->mode($organizationId, 'finance')
        );

        $submission = DB::table('academy_payment_submissions')
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId)
            ->first();

        $this->assertNotNull($submission);

        $this->assertSame(
            (int) $f['owner']->id,
            (int) $submission->recipient_user_id
        );

        $this->assertSame('pending', $submission->status);

        Storage::disk('local')->assertExists(
            $submission->proof_path
        );

        $this->assertSame(
            $submission->proof_sha256,
            hash(
                'sha256',
                Storage::disk('local')->get(
                    $submission->proof_path
                )
            )
        );

        $url = route('academy.payments.proof.download', [
            'organizationId' => $organizationId,
            'submissionId' => $submissionId,
        ]);

        $this->asReceiptOwner($f);

        $ledgerBefore = DB::table('academy_payments')
            ->where('organization_id', $organizationId)
            ->orderBy('id')
            ->get()
            ->toArray();

        $eventsBefore = DB::table('academy_payment_receipt_events')
            ->where('organization_id', $organizationId)
            ->orderBy('id')
            ->get()
            ->toArray();

        $response = $this->get($url)
            ->assertOk()
            ->assertHeader(
                'Content-Type',
                'application/octet-stream'
            )
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->assertStringContainsString(
            'attachment;',
            (string) $response->headers->get(
                'Content-Disposition'
            )
        );

        $this->assertStringContainsString(
            'no-store',
            (string) $response->headers->get('Cache-Control')
        );

        $this->assertSame(
            $submission->proof_sha256,
            hash('sha256', $response->getContent())
        );

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $organizationId,
            'module' => 'payment_receipts',
            'action' => 'proof_downloaded',
        ]);

        $this->assertEquals(
            $submission,
            DB::table('academy_payment_submissions')
                ->where('organization_id', $organizationId)
                ->where('id', $submissionId)
                ->first()
        );

        $this->assertEquals(
            $ledgerBefore,
            DB::table('academy_payments')
                ->where('organization_id', $organizationId)
                ->orderBy('id')
                ->get()
                ->toArray()
        );

        $this->assertEquals(
            $eventsBefore,
            DB::table('academy_payment_receipt_events')
                ->where('organization_id', $organizationId)
                ->orderBy('id')
                ->get()
                ->toArray()
        );

        $this->assertDatabaseMissing('academy_payments', [
            'submission_id' => $submissionId,
        ]);

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_settlement_http_proof_default_flag_denied(): void
    {
        $f = $this->submissionFixture();

        $submissionId = $this->incomingSettlementPending($f);

        $this->configureFinancialLifecycleModules(
            ['coaching'],
            (int) $f['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $organizationId = (int) $this->academy->id;

        $this->assertSame(
            'settlement_only',
            app(AcademySettlementAccessPolicy::class)
                ->mode($organizationId, 'finance')
        );

        $submission = DB::table('academy_payment_submissions')
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId)
            ->first();

        $this->assertNotNull($submission);

        $this->assertSame(
            (int) $f['owner']->id,
            (int) $submission->recipient_user_id
        );

        $this->assertSame('pending', $submission->status);

        Storage::disk('local')->assertExists(
            $submission->proof_path
        );

        $this->assertSame(
            $submission->proof_sha256,
            hash(
                'sha256',
                Storage::disk('local')->get(
                    $submission->proof_path
                )
            )
        );

        $url = route('academy.payments.proof.download', [
            'organizationId' => $organizationId,
            'submissionId' => $submissionId,
        ]);

        $this->asReceiptOwner($f);

        $ledgerBefore = DB::table('academy_payments')
            ->where('organization_id', $organizationId)
            ->orderBy('id')
            ->get()
            ->toArray();

        $eventsBefore = DB::table('academy_payment_receipt_events')
            ->where('organization_id', $organizationId)
            ->orderBy('id')
            ->get()
            ->toArray();

        config([
            'academy-modules.settlement_integration_enabled' => false,
        ]);

        $this->get($url)->assertForbidden();

        $this->assertEquals(
            $submission,
            DB::table('academy_payment_submissions')
                ->where('organization_id', $organizationId)
                ->where('id', $submissionId)
                ->first()
        );

        $this->assertEquals(
            $ledgerBefore,
            DB::table('academy_payments')
                ->where('organization_id', $organizationId)
                ->orderBy('id')
                ->get()
                ->toArray()
        );

        $this->assertEquals(
            $eventsBefore,
            DB::table('academy_payment_receipt_events')
                ->where('organization_id', $organizationId)
                ->orderBy('id')
                ->get()
                ->toArray()
        );

        $this->assertDatabaseMissing('academy_payments', [
            'submission_id' => $submissionId,
        ]);

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_settlement_http_proof_foreign_organization_denied(): void
    {
        $f = $this->submissionFixture();

        $submissionId = $this->incomingSettlementPending($f);

        $this->configureFinancialLifecycleModules(
            ['coaching'],
            (int) $f['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $organizationId = (int) $this->academy->id;

        $this->assertSame(
            'settlement_only',
            app(AcademySettlementAccessPolicy::class)
                ->mode($organizationId, 'finance')
        );

        $submission = DB::table('academy_payment_submissions')
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId)
            ->first();

        $this->assertNotNull($submission);

        $this->assertSame(
            (int) $f['owner']->id,
            (int) $submission->recipient_user_id
        );

        $this->assertSame('pending', $submission->status);

        Storage::disk('local')->assertExists(
            $submission->proof_path
        );

        $this->assertSame(
            $submission->proof_sha256,
            hash(
                'sha256',
                Storage::disk('local')->get(
                    $submission->proof_path
                )
            )
        );

        $url = route('academy.payments.proof.download', [
            'organizationId' => $organizationId,
            'submissionId' => $submissionId,
        ]);

        $this->asReceiptOwner($f);

        $ledgerBefore = DB::table('academy_payments')
            ->where('organization_id', $organizationId)
            ->orderBy('id')
            ->get()
            ->toArray();

        $eventsBefore = DB::table('academy_payment_receipt_events')
            ->where('organization_id', $organizationId)
            ->orderBy('id')
            ->get()
            ->toArray();

        $foreignUrl = route('academy.payments.proof.download', [
            'organizationId' => PHP_INT_MAX,
            'submissionId' => $submissionId,
        ]);

        $this->get($foreignUrl)->assertNotFound();

        $this->assertEquals(
            $submission,
            DB::table('academy_payment_submissions')
                ->where('organization_id', $organizationId)
                ->where('id', $submissionId)
                ->first()
        );

        $this->assertEquals(
            $ledgerBefore,
            DB::table('academy_payments')
                ->where('organization_id', $organizationId)
                ->orderBy('id')
                ->get()
                ->toArray()
        );

        $this->assertEquals(
            $eventsBefore,
            DB::table('academy_payment_receipt_events')
                ->where('organization_id', $organizationId)
                ->orderBy('id')
                ->get()
                ->toArray()
        );

        $this->assertDatabaseMissing('academy_payments', [
            'submission_id' => $submissionId,
        ]);

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_settlement_http_proof_tampered_file_denied(): void
    {
        $f = $this->submissionFixture();

        $submissionId = $this->incomingSettlementPending($f);

        $this->configureFinancialLifecycleModules(
            ['coaching'],
            (int) $f['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $organizationId = (int) $this->academy->id;

        $this->assertSame(
            'settlement_only',
            app(AcademySettlementAccessPolicy::class)
                ->mode($organizationId, 'finance')
        );

        $submission = DB::table('academy_payment_submissions')
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId)
            ->first();

        $this->assertNotNull($submission);

        $this->assertSame(
            (int) $f['owner']->id,
            (int) $submission->recipient_user_id
        );

        $this->assertSame('pending', $submission->status);

        Storage::disk('local')->assertExists(
            $submission->proof_path
        );

        $this->assertSame(
            $submission->proof_sha256,
            hash(
                'sha256',
                Storage::disk('local')->get(
                    $submission->proof_path
                )
            )
        );

        $url = route('academy.payments.proof.download', [
            'organizationId' => $organizationId,
            'submissionId' => $submissionId,
        ]);

        $this->asReceiptOwner($f);

        $ledgerBefore = DB::table('academy_payments')
            ->where('organization_id', $organizationId)
            ->orderBy('id')
            ->get()
            ->toArray();

        $eventsBefore = DB::table('academy_payment_receipt_events')
            ->where('organization_id', $organizationId)
            ->orderBy('id')
            ->get()
            ->toArray();

        $disk = Storage::disk('local');

        $original = $disk->get($submission->proof_path);

        try {
            $disk->put(
                $submission->proof_path,
                'tampered-payment-proof'
            );

            $this->get($url)->assertNotFound();
        } finally {
            $disk->put($submission->proof_path, $original);
        }

        $this->assertSame(
            $submission->proof_sha256,
            hash(
                'sha256',
                $disk->get($submission->proof_path)
            )
        );

        $this->assertEquals(
            $submission,
            DB::table('academy_payment_submissions')
                ->where('organization_id', $organizationId)
                ->where('id', $submissionId)
                ->first()
        );

        $this->assertEquals(
            $ledgerBefore,
            DB::table('academy_payments')
                ->where('organization_id', $organizationId)
                ->orderBy('id')
                ->get()
                ->toArray()
        );

        $this->assertEquals(
            $eventsBefore,
            DB::table('academy_payment_receipt_events')
                ->where('organization_id', $organizationId)
                ->orderBy('id')
                ->get()
                ->toArray()
        );

        $this->assertDatabaseMissing('academy_payments', [
            'submission_id' => $submissionId,
        ]);

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_settlement_http_proof_missing_file_denied(): void
    {
        $f = $this->submissionFixture();

        $submissionId = $this->incomingSettlementPending($f);

        $this->configureFinancialLifecycleModules(
            ['coaching'],
            (int) $f['owner']->id
        );

        config([
            'academy-modules.settlement_integration_enabled' => true,
        ]);

        $organizationId = (int) $this->academy->id;

        $this->assertSame(
            'settlement_only',
            app(AcademySettlementAccessPolicy::class)
                ->mode($organizationId, 'finance')
        );

        $submission = DB::table('academy_payment_submissions')
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId)
            ->first();

        $this->assertNotNull($submission);

        $this->assertSame(
            (int) $f['owner']->id,
            (int) $submission->recipient_user_id
        );

        $this->assertSame('pending', $submission->status);

        Storage::disk('local')->assertExists(
            $submission->proof_path
        );

        $this->assertSame(
            $submission->proof_sha256,
            hash(
                'sha256',
                Storage::disk('local')->get(
                    $submission->proof_path
                )
            )
        );

        $url = route('academy.payments.proof.download', [
            'organizationId' => $organizationId,
            'submissionId' => $submissionId,
        ]);

        $this->asReceiptOwner($f);

        $ledgerBefore = DB::table('academy_payments')
            ->where('organization_id', $organizationId)
            ->orderBy('id')
            ->get()
            ->toArray();

        $eventsBefore = DB::table('academy_payment_receipt_events')
            ->where('organization_id', $organizationId)
            ->orderBy('id')
            ->get()
            ->toArray();

        $disk = Storage::disk('local');

        $original = $disk->get($submission->proof_path);

        try {
            $disk->delete($submission->proof_path);

            $this->get($url)->assertNotFound();
        } finally {
            $disk->put($submission->proof_path, $original);
        }

        $disk->assertExists($submission->proof_path);

        $this->assertEquals(
            $submission,
            DB::table('academy_payment_submissions')
                ->where('organization_id', $organizationId)
                ->where('id', $submissionId)
                ->first()
        );

        $this->assertEquals(
            $ledgerBefore,
            DB::table('academy_payments')
                ->where('organization_id', $organizationId)
                ->orderBy('id')
                ->get()
                ->toArray()
        );

        $this->assertEquals(
            $eventsBefore,
            DB::table('academy_payment_receipt_events')
                ->where('organization_id', $organizationId)
                ->orderBy('id')
                ->get()
                ->toArray()
        );

        $this->assertDatabaseMissing('academy_payments', [
            'submission_id' => $submissionId,
        ]);

        $this->assertSame(0, DB::transactionLevel());
    }
}
