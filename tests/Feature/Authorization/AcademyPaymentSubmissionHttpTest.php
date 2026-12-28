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
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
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
            ->assertSee('Confirm receipt')
            ->assertSee('Report issue')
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
}
