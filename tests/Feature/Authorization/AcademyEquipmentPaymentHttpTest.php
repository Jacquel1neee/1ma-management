<?php

namespace Tests\Feature\Authorization;

use App\Models\AcademyEquipmentEnquiry;
use App\Models\AcademyEquipmentPreorder;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\ReceivingBankAccount;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademyEquipmentCatalogService;
use App\Services\AcademyEquipmentEnquiryService;
use App\Services\AcademyEquipmentFinance;
use App\Services\AcademyEquipmentInventoryService;
use App\Services\AcademyEquipmentOrderService;
use App\Services\AcademyEquipmentPreorderService;
use App\Services\AcademyPaymentPayerAuthorization;
use App\Services\AcademyPaymentReceiptService;
use App\Services\AcademyPaymentSubmissionService;
use App\Services\OrganizationContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class AcademyEquipmentPaymentHttpTest extends TestCase
{
    private Organization $academy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->beforeRefreshingDatabase();
        if (DB::transactionLevel() !== 0 || DB::connection()->getPdo()->query('PRAGMA database_list')->fetchColumn(2) !== '') {
            throw new \RuntimeException('A fresh in-memory SQLite connection is required.');
        }
        $this->artisan('migrate', ['--database' => 'sqlite', '--no-interaction' => true])->assertExitCode(0);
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

        $this->withoutVite();

        config([
            'equipment.store_enabled' => true,
            'equipment.orders_enabled' => true,
        ]);

        config(['equipment.management_enabled' => true]);

        $this->academy->forceFill([
            'timezone' => 'Asia/Kuala_Lumpur',
        ])->saveOrFail();

    }

    protected function beforeRefreshingDatabase(): void
    {
        if (
            ! $this->app->environment('testing')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || DB::connection()->getDriverName()
                !== 'sqlite'
            || DB::connection()->getDatabaseName()
                !== ':memory:'
        ) {
            throw new \RuntimeException(
                'Grading tests require SQLite memory isolation.'
            );
        }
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

    private function participantRequest(
        User $user,
        string $role
    ): Request {
        $request = app('request');

        $request->setUserResolver(
            fn () => $user
        );

        $request->setLaravelSession(
            app('session.store')
        );

        $request->session()->put(
            OrganizationContext::SESSION_KEY,
            [
                'user_id' => $user->id,
                'organization_id' => $this->academy->id,
            ]
        );

        $request->session()->put(
            config('active-role.session_key'),
            [
                'user_id' => $user->id,
                'role' => $role,
            ]
        );

        $request->attributes->set(
            'organization_id',
            (int) $this->academy->id
        );

        $request->attributes->set('active_role', $role);

        return $request;
    }

    private function catalog()
    {
        return app(AcademyEquipmentCatalogService::class);
    }

    private function inventory()
    {
        return app(AcademyEquipmentInventoryService::class);
    }

    private function actorRequest(string $role = 'owner')
    {
        $actor = $this->loginAs($role);

        return $this->participantRequest($actor, $role);
    }

    private function org(): int
    {
        return (int) $this->academy->id;
    }

    private function category($request)
    {
        return $this->catalog()->createCategory(
            $request,
            $this->org(),
            [
                'name' => 'Dobok',
                'name_zh' => '道服',
                'code' => 'DOBOK',
            ]
        );
    }

    private function productFixture(): array
    {
        $request = $this->actorRequest();

        $category = $this->category($request);

        $product = $this->catalog()->createProduct(
            $request,
            $this->org(),
            [
                'category_id' => $category->id,
                'name' => 'GTF Training Dobok',
                'name_zh' => 'GTF 训练道服',
            ]
        );

        return [$request, $category, $product];
    }

    private function variantData(array $changes = []): array
    {
        return array_replace([
            'sku' => 'dobok-140',
            'name' => 'Size 140',
            'size' => '140',
            'color' => 'White',
            'price_minor' => 12000,
            'cost_minor' => 7000,
            'low_stock_threshold' => 3,
        ], $changes);
    }

    private function variantFixture(): array
    {
        [$request, $category, $product] = $this->productFixture();

        $variant = $this->catalog()->createVariant(
            $request,
            $this->org(),
            $product->id,
            $this->variantData()
        );

        return [$request, $category, $product, $variant];
    }

    private function blocked(callable $operation, int $status = 403): void
    {
        try {
            $operation();

            $this->fail('Unauthorized operation succeeded.');
        } catch (
            HttpExceptionInterface $e
        ) {
            $this->assertSame($status, $e->getStatusCode());
        }
    }

    private function stockIn($request, $variant, int $quantity = 10)
    {
        return $this->inventory()->move(
            $request,
            $this->org(),
            $variant->id,
            'stock_in',
            $quantity,
            'delivery-001',
            'Supplier delivery'
        );
    }

    private function makeStudent(
        ?Organization $academy = null
    ): Student {
        $student = new Student;

        $student->forceFill([
            'organization_id' => ($academy ?? $this->academy)->id,
            'student_code' => 'ATT-'.Str::upper(Str::random(12)),
            'name' => 'Attendance Student',
            'belt_rank' => 'white',
            'status' => 'active',
            'joined_at' => '2026-12-01',
        ])->saveOrFail();

        return $student;
    }

    private function orders()
    {
        return app(AcademyEquipmentOrderService::class);
    }

    private function orderFixture(int $stock = 10): array
    {
        [$request, $category, $product, $variant] = $this->variantFixture();

        $this->catalog()->publish(
            $request,
            $this->org(),
            $product->id
        );

        if ($stock > 0) {
            $this->stockIn($request, $variant, $stock);
        }

        $student = $this->makeStudent();

        $parent = $this->loginAs('parent');

        $guardian = DB::table('guardians')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->org(),
            'user_id' => $parent->id,
            'name' => 'Equipment Parent',
            'phone' => '0100000011',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('guardian_student')->insert([
            'organization_id' => $this->org(),
            'guardian_id' => $guardian,
            'student_id' => $student->id,
            'relationship' => 'parent',
            'is_primary_contact' => true,
            'is_emergency_contact' => false,
            'portal_access_enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $request = $this->participantRequest($parent, 'parent');

        return compact(
            'request',
            'parent',
            'guardian',
            'student',
            'product',
            'variant'
        );
    }

    private function cart(array $f, int $quantity = 2): array
    {
        return [[
            'variant_id' => $f['variant']->id,
            'quantity' => $quantity,
        ]];
    }

    private function placeOrder(
        array $f,
        int $quantity = 2,
        string $key = 'order-test-001'
    ) {
        return $this->orders()->place(
            $f['request'],
            $this->org(),
            $f['student']->id,
            $this->cart($f, $quantity),
            $key,
            12000 * $quantity
        );
    }

    private function invalidOrder(callable $operation): void
    {
        try {
            $operation();

            $this->fail('Invalid order was accepted.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
    }

    private function enquiryService(): AcademyEquipmentEnquiryService
    {
        return app(AcademyEquipmentEnquiryService::class);
    }

    private function enquiryFixture(): array
    {
        config([
            'equipment.enquiries_enabled' => false, 'equipment.preorders_enabled' => true,
            'equipment.store_enabled' => true,
            'equipment.management_enabled' => true,
        ]);

        $f = $this->orderFixture();

        $variant = $f['variant'];
        $student = $f['student'];

        $f['variant_id'] = is_object($variant)
            ? (int) $variant->id
            : (int) $variant;

        $f['student_id'] = is_object($student)
            ? (int) $student->id
            : (int) $student;

        DB::table('academy_equipment_variants')
            ->where('organization_id', $this->org())
            ->where('id', $f['variant_id'])
            ->update([
                'stock_on_hand' => 0,
                'stock_reserved' => 0,
            ]);

        return $f;
    }

    private function enquiryParent(array $f): Request
    {
        $this->actingAs($f['parent']);

        return $this->participantRequest($f['parent'], 'parent');
    }

    private function submitEnquiry(
        array $f,
        int $quantity = 2,
        string $key = 'enquiry-test-001'
    ): AcademyEquipmentEnquiry {
        return $this->enquiryService()->submit(
            $this->enquiryParent($f),
            $this->org(),
            $f['student_id'],
            $f['variant_id'],
            $quantity,
            $key,
            'Please check supplier availability.'
        );
    }

    private function quoteEnquiry(
        int $id,
        int $version = 0,
        int $amount = 8500
    ): AcademyEquipmentEnquiry {
        $this->actorRequest('owner');

        return $this->enquiryService()->quote(
            app('request'),
            $this->org(),
            $id,
            $amount,
            now('Asia/Kuala_Lumpur')->addDays(7)->toDateString(),
            $version
        );
    }

    private function fixedService(): AcademyEquipmentPreorderService
    {
        return app(AcademyEquipmentPreorderService::class);
    }

    private function fixedCart(array $f, int $quantity = 2): array
    {
        return [[
            'variant_id' => $f['variant_id'],
            'quantity' => $quantity,
        ]];
    }

    private function fixedPreview(array $f, int $quantity = 2): array
    {
        return $this->fixedService()->preview(
            $this->enquiryParent($f),
            $this->org(),
            $f['student_id'],
            $this->fixedCart($f, $quantity)
        );
    }

    private function fixedPlace(
        array $f,
        int $quantity = 2,
        string $key = 'preorder-test-001'
    ): AcademyEquipmentPreorder {
        $summary = $this->fixedPreview($f, $quantity);

        return $this->fixedService()->place(
            $this->enquiryParent($f),
            $this->org(),
            $f['student_id'],
            $this->fixedCart($f, $quantity),
            $key,
            $summary['total_minor'],
            $summary['price_fingerprint']
        );
    }

    private function proofFile()
    {
        return UploadedFile::fake()->createWithContent('proof.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
    }

    private function equipmentFinance(): AcademyEquipmentFinance
    {
        return app(AcademyEquipmentFinance::class);
    }

    private function billable(): array
    {
        config(['equipment.finance_enabled' => true]);

        $f = $this->enquiryFixture();
        $a = $this->fixedPlace($f);
        $request = $this->actorRequest('owner');
        $owner = $request->user();
        $org = $this->org();

        $base = ['organization_id' => $a->organization_id, 'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
            'currency' => 'MYR', 'billing_mode' => 'calendar', 'monthly_fee_minor' => 13000, 'registration_fee_minor' => 5000];
        $plan = DB::table('academy_membership_plans')->insertGetId($base + ['name' => 'Equipment fixture']);
        $day = now()->startOfMonth()->toDateString();
        $membership = DB::table('academy_student_memberships')->insertGetId($base + [
            'student_id' => $a->student_id, 'plan_id' => $plan, 'starts_on' => $day, 'billing_anchor_on' => $day,
            'next_billing_on' => $day, 'status' => 'active',
        ]);

        return [$f, $a, $owner, $request, $org];
    }

    private function payable(): array
    {
        [$f, $a, $owner, $request, $org] = $this->billable();

        $invoice = $this->equipmentFinance()->issue(
            $request, $org, $a->id
        );

        $bank = new ReceivingBankAccount;
        $bank->forceFill(['organization_id' => $org, 'recipient_user_id' => null, 'bank_name' => 'Test Bank',
            'account_number' => '0000001234', 'account_holder' => 'Example', 'account_last_four' => '1234', 'is_active' => true, 'created_by' => $owner->id])->saveOrFail();

        $grant = app(AcademyPaymentPayerAuthorization::class)
            ->grant($request, $org, $invoice, $f['parent']->id, $bank->id);

        $r = $this->enquiryParent($f);

        return [$f, $a, $owner, $r, $org, $invoice, $grant, $bank];
    }

    private function submitted(int $amount = 24000): array
    {
        [$f, $a, $owner, $r, $org, $invoice, $grant] = $this->payable();

        $day = now('Asia/Kuala_Lumpur')->toDateString();

        $id = app(AcademyPaymentSubmissionService::class)
            ->submit(
                $r,
                $org,
                $grant,
                $amount,
                $day,
                'EQ-TRANSFER-001',
                $this->proofFile()
            );

        return [$f, $a, $owner, $r, $org, $invoice, $id, $day];
    }

    private function paid(int $amount = 24000): array
    {
        [$f, $a, $owner, $r, $org, $invoice, $id, $day]
            = $this->submitted($amount);

        $this->actingAs($owner);
        $r = $this->participantRequest($owner, 'owner');

        $payment = app(AcademyPaymentReceiptService::class)
            ->confirm(
                $r,
                $org,
                $id,
                $amount,
                $day,
                'EQ-BANK-001',
                receiptVerified: true
            );

        return [$f, $a, $owner, $r, $org, $invoice, $id, $payment];
    }

    private function equipmentActor($user, string $role = 'owner'): void
    {
        $this->actingAs($user);

        $this->withSession([
            OrganizationContext::SESSION_KEY => [
                'user_id' => $user->id,
                'organization_id' => $this->academy->id,
            ],
            config('active-role.session_key') => [
                'user_id' => $user->id,
                'role' => $role,
            ],
        ]);
    }

    private function equipmentUrl(): string
    {
        return route('academy.equipment.index');
    }

    private function equipmentEnabled(): void
    {
        config([
            'equipment.finance_enabled' => true,
            'equipment.management_enabled' => true,
            'equipment.preorders_enabled' => true,
            'equipment.store_enabled' => true,
        ]);
    }

    private function storeUrl(): string
    {
        return route('academy.equipment.store');
    }

    private function storeFixture(): array
    {
        $this->equipmentEnabled();

        $f = $this->enquiryFixture();

        $this->equipmentActor($f['parent'], 'parent');

        return $f;
    }

    private function storePreview(array $f, int $qty = 2)
    {
        return $this->post(
            route('academy.equipment.store.preview'),
            [
                'organization_id' => $this->org(),
                'student_id' => $f['student_id'],
                'quantities' => [
                    $f['variant_id'] => $qty,
                ],
            ]
        );
    }

    private function storeCheckout(array $f): array
    {
        $response = $this->storePreview($f);

        $response->assertOk();

        $review = $response->viewData('storeReview');

        return [
            'organization_id' => $this->org(),
            'request_key' => $review['request_key'],
            'confirmation' => '1',
        ];
    }

    private function paymentUrl($order): string
    {
        return route('academy.equipment.store.payment', $order->id);
    }

    private function paymentData(
        int $org,
        int $grant,
        string $amount = '240.00'
    ): array {
        return [
            'organization_id' => $org,
            'authorization_id' => $grant,
            'amount' => $amount,
            'transferred_on' => now('Asia/Kuala_Lumpur')->toDateString(),
            'transfer_reference' => 'EQUIPMENT-HTTP-001',
            'transfer_completed' => '1',
            'proof' => $this->proofFile(),
        ];
    }

    public function test_parent_sees_equipment_payment_form(): void
    {
        [$f, $a] = $this->payable();

        $this->equipmentActor($f['parent'], 'parent');

        $this->get($this->storeUrl())
            ->assertOk()
            ->assertSee('data-ui="equipment-payment-panel"', false)
            ->assertSee('Submit payment proof')
            ->assertSee($this->paymentUrl($a), false)
            ->assertSee('240.00');
    }

    public function test_parent_sees_password_protected_bank_access(): void
    {
        [$f, $a] = $this->payable();

        $this->equipmentActor($f['parent'], 'parent');

        $this->get($this->storeUrl())
            ->assertOk()
            ->assertSee(route('academy.payer.bank-details'), false)
            ->assertSee('name="password"', false)
            ->assertDontSee('0000001234');
    }

    public function test_parent_can_submit_transfer_receipt(): void
    {
        [$f, $a, $owner, $r, $org, $invoice, $grant] = $this->payable();

        $this->equipmentActor($f['parent'], 'parent');

        $this->post(
            $this->paymentUrl($a),
            $this->paymentData($org, $grant)
        )->assertRedirect();

        $this->assertDatabaseHas('academy_payment_submissions', [
            'organization_id' => $org,
            'invoice_id' => $invoice,
            'submitted_by' => $f['parent']->id,
            'amount_minor' => 24000,
            'status' => 'pending',
        ]);

        $this->assertDatabaseCount('academy_payments', 0);
        $this->assertSame('pending_payment', $a->fresh()->status);
    }

    public function test_pending_receipt_hides_second_payment_form(): void
    {
        [$f, $a] = $this->submitted();

        $this->equipmentActor($f['parent'], 'parent');

        $this->get($this->storeUrl())
            ->assertOk()
            ->assertSee('Payment under review')
            ->assertDontSee('Submit payment proof')
            ->assertDontSee($this->paymentUrl($a), false);
    }

    public function test_partial_payment_displays_remaining_balance(): void
    {
        [$f, $a] = $this->paid(10000);

        $this->equipmentActor($f['parent'], 'parent');

        $this->get($this->storeUrl())
            ->assertOk()
            ->assertSee('Partially paid')
            ->assertSee('140.00')
            ->assertSee('100.00');
    }

    public function test_confirmed_payment_displays_tracking(): void
    {
        [$f, $a] = $this->paid();

        $this->equipmentActor($f['parent'], 'parent');

        $this->get($this->storeUrl())
            ->assertOk()
            ->assertSee('Payment confirmed')
            ->assertSee('data-ui="equipment-order-tracking"', false)
            ->assertDontSee('Submit payment proof');
    }

    public function test_fully_paid_order_cannot_receive_new_submission(): void
    {
        [$f, $a, $owner, $r, $org, $invoice] = $this->paid();

        $this->equipmentActor($f['parent'], 'parent');

        $grant = DB::table('academy_payment_authorizations')
            ->where('invoice_id', $invoice)
            ->value('id');

        $this->post(
            $this->paymentUrl($a),
            $this->paymentData($org, (int) $grant)
        )->assertForbidden();

        $this->assertDatabaseCount('academy_payments', 1);
    }

    public function test_overpayment_rejected(): void
    {
        [$f, $a, $owner, $r, $org, $invoice, $grant] = $this->payable();

        $this->equipmentActor($f['parent'], 'parent');

        $this->post(
            $this->paymentUrl($a),
            $this->paymentData($org, $grant, '240.01')
        )->assertSessionHasErrors('amount');

        $this->assertDatabaseCount('academy_payment_submissions', 0);
    }

    public function test_zero_payment_rejected(): void
    {
        [$f, $a, $owner, $r, $org, $invoice, $grant] = $this->payable();

        $this->equipmentActor($f['parent'], 'parent');

        $this->post(
            $this->paymentUrl($a),
            $this->paymentData($org, $grant, '0.00')
        )->assertSessionHasErrors('amount');
    }

    public function test_missing_receipt_rejected(): void
    {
        [$f, $a, $owner, $r, $org, $invoice, $grant] = $this->payable();

        $this->equipmentActor($f['parent'], 'parent');

        $data = $this->paymentData($org, $grant);

        unset($data['proof']);

        $this->post(
            $this->paymentUrl($a),
            $data
        )->assertSessionHasErrors('proof');
    }

    public function test_invalid_receipt_type_rejected(): void
    {
        [$f, $a, $owner, $r, $org, $invoice, $grant] = $this->payable();

        $this->equipmentActor($f['parent'], 'parent');

        $data = $this->paymentData($org, $grant);

        $data['proof'] = UploadedFile::fake()
            ->create('unsafe.txt', 10, 'text/plain');

        $this->post(
            $this->paymentUrl($a),
            $data
        )->assertSessionHasErrors('proof');
    }

    public function test_transfer_confirmation_is_required(): void
    {
        [$f, $a, $owner, $r, $org, $invoice, $grant] = $this->payable();

        $this->equipmentActor($f['parent'], 'parent');

        $data = $this->paymentData($org, $grant);

        unset($data['transfer_completed']);

        $this->post(
            $this->paymentUrl($a),
            $data
        )->assertSessionHasErrors('transfer_completed');
    }

    public function test_wrong_authorization_rejected(): void
    {
        [$f, $a, $owner, $r, $org, $invoice, $grant] = $this->payable();

        $this->equipmentActor($f['parent'], 'parent');

        $this->post(
            $this->paymentUrl($a),
            $this->paymentData($org, $grant + 999)
        )->assertForbidden();

        $this->assertDatabaseCount('academy_payment_submissions', 0);
    }

    public function test_foreign_organization_rejected(): void
    {
        [$f, $a, $owner, $r, $org, $invoice, $grant] = $this->payable();

        $this->equipmentActor($f['parent'], 'parent');

        $this->post(
            $this->paymentUrl($a),
            $this->paymentData($org + 1000, $grant)
        )->assertForbidden();
    }

    public function test_other_parent_cannot_pay_private_order(): void
    {
        [$f, $a, $owner, $r, $org, $invoice, $grant] = $this->payable();

        $this->loginAs('parent');

        $this->post(
            $this->paymentUrl($a),
            $this->paymentData($org, $grant)
        )->assertNotFound();

        $this->assertDatabaseCount('academy_payment_submissions', 0);
    }

    public function test_revoked_guardian_cannot_pay(): void
    {
        [$f, $a, $owner, $r, $org, $invoice, $grant] = $this->payable();

        DB::table('guardian_student')
            ->where('guardian_id', $f['guardian'])
            ->update(['portal_access_enabled' => false]);

        $this->equipmentActor($f['parent'], 'parent');

        $this->post(
            $this->paymentUrl($a),
            $this->paymentData($org, $grant)
        )->assertForbidden();

        $this->assertDatabaseCount('academy_payment_submissions', 0);
    }

    public function test_owner_cannot_submit_as_parent(): void
    {
        [$f, $a, $owner, $r, $org, $invoice, $grant] = $this->payable();

        $this->equipmentActor($owner);

        $this->post(
            $this->paymentUrl($a),
            $this->paymentData($org, $grant)
        )->assertForbidden();
    }

    public function test_payment_feature_lock(): void
    {
        [$f, $a, $owner, $r, $org, $invoice, $grant] = $this->payable();

        $this->equipmentActor($f['parent'], 'parent');

        config(['equipment.finance_enabled' => false]);

        $this->post(
            $this->paymentUrl($a),
            $this->paymentData($org, $grant)
        )->assertNotFound();
    }

    public function test_parent_can_track_arrived_equipment(): void
    {
        [$f, $a, $owner, $r, $org] = $this->paid();

        $this->equipmentFinance()->advance($r, $org, $a->id, 'ordered');

        $this->equipmentFinance()->advance(
            $r,
            $org,
            $a->id,
            'ready_for_collection'
        );

        $this->equipmentActor($f['parent'], 'parent');

        $this->get($this->storeUrl())
            ->assertOk()
            ->assertSee('Ready for collection')
            ->assertSee('Order progress');
    }

    public function test_cancelled_order_does_not_show_payment_form(): void
    {
        $f = $this->storeFixture();

        $a = $this->fixedPlace($f);

        $this->fixedService()->cancel(
            $this->enquiryParent($f),
            $this->org(),
            $a->id
        );

        $this->equipmentActor($f['parent'], 'parent');

        $this->get($this->storeUrl())
            ->assertOk()
            ->assertSee('Cancelled')
            ->assertDontSee('Submit payment proof');
    }
}
