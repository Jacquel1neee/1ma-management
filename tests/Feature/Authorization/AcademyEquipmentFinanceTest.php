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

class AcademyEquipmentFinanceTest extends TestCase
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

    public function test_owner_issues_fixed_price_invoice(): void
    {
        [$f, $a, $owner, $r, $org] = $this->billable();

        $id = $this->equipmentFinance()->issue($r, $org, $a->id);

        $this->assertDatabaseHas('academy_invoices', [
            'id' => $id,
            'organization_id' => $org,
            'student_id' => $a->student_id,
            'billing_key' => 'equipment:'.$a->id,
            'currency' => 'MYR',
            'total_minor' => 24000,
            'status' => 'issued',
        ]);

        $this->assertDatabaseHas('academy_invoice_items', [
            'invoice_id' => $id,
            'item_type' => 'equipment_preorder',
            'amount_minor' => 24000,
        ]);

        $this->assertSame($id, $a->fresh()->invoice_id);
        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_invoice_retry_is_idempotent(): void
    {
        [$f, $a, $owner, $r, $org] = $this->billable();

        $first = $this->equipmentFinance()->issue($r, $org, $a->id);
        $second = $this->equipmentFinance()->issue($r, $org, $a->id);

        $this->assertSame($first, $second);
        $this->assertDatabaseCount('academy_invoices', 1);
        $this->assertDatabaseCount('academy_invoice_items', 1);

        $this->assertSame(
            1,
            DB::table('academy_notifications')
                ->where('event_key', 'equipment:'.$a->id.':invoice_issued')
                ->count()
        );
    }

    public function test_missing_membership_preserves_preorder(): void
    {
        config(['equipment.finance_enabled' => true]);

        $f = $this->enquiryFixture();
        $a = $this->fixedPlace($f);
        $r = $this->actorRequest();

        $this->blocked(
            fn () => $this->equipmentFinance()
                ->issue($r, $this->org(), $a->id),
            409
        );

        $this->assertNull($a->fresh()->invoice_id);
        $this->assertDatabaseCount('academy_invoices', 0);
    }

    public function test_admin_cannot_issue_invoice(): void
    {
        [$f, $a, $owner, $r, $org] = $this->billable();

        $r = $this->actorRequest('admin');

        $this->blocked(
            fn () => $this->equipmentFinance()->issue($r, $org, $a->id)
        );
    }

    public function test_parent_cannot_issue_invoice(): void
    {
        [$f, $a, $owner, $r, $org] = $this->billable();

        $r = $this->enquiryParent($f);

        $this->blocked(
            fn () => $this->equipmentFinance()->issue($r, $org, $a->id)
        );
    }

    public function test_foreign_organization_is_rejected(): void
    {
        [$f, $a, $owner, $r, $org] = $this->billable();

        $this->blocked(
            fn () => $this->equipmentFinance()->issue($r, $org + 100, $a->id)
        );

        $this->assertDatabaseCount('academy_invoices', 0);
    }

    public function test_cancelled_preorder_cannot_be_billed(): void
    {
        [$f, $a, $owner, $r, $org] = $this->billable();

        $this->fixedService()->cancel(
            $this->enquiryParent($f),
            $org,
            $a->id
        );

        $this->actingAs($owner);
        $r = $this->participantRequest($owner, 'owner');

        $this->blocked(
            fn () => $this->equipmentFinance()->issue($r, $org, $a->id),
            409
        );

        $this->assertDatabaseCount('academy_invoices', 0);
    }

    public function test_tampered_preorder_snapshot_is_rejected(): void
    {
        [$f, $a, $owner, $r, $org] = $this->billable();

        DB::table('academy_equipment_preorder_items')
            ->where('preorder_id', $a->id)
            ->update(['sku' => 'ALTERED']);

        $this->blocked(
            fn () => $this->equipmentFinance()->issue($r, $org, $a->id),
            409
        );

        $this->assertDatabaseCount('academy_invoices', 0);
    }

    public function test_parent_receives_invoice_notification(): void
    {
        [$f, $a, $owner, $r, $org] = $this->payable();

        $this->assertDatabaseHas('academy_notifications', [
            'organization_id' => $org,
            'user_id' => $f['parent']->id,
            'event_type' => 'invoice_issued',
            'event_key' => 'equipment:'.$a->id.':invoice_issued',
        ]);
    }

    public function test_other_parent_cannot_receive_payment_grant(): void
    {
        [$f, $a, $owner, $r, $org, $invoice, $grant, $bank]
            = $this->payable();

        $other = $this->loginAs('parent');

        $this->actingAs($owner);
        $r = $this->participantRequest($owner, 'owner');

        $this->blocked(
            fn () => app(AcademyPaymentPayerAuthorization::class)
                ->grant($r, $org, $invoice, $other->id, $bank->id)
        );
    }

    public function test_revoked_guardian_cannot_submit_payment(): void
    {
        [$f, $a, $owner, $r, $org, $invoice, $grant] = $this->payable();

        DB::table('guardian_student')
            ->where('guardian_id', $f['guardian'])
            ->update(['portal_access_enabled' => false]);

        $this->blocked(
            fn () => app(AcademyPaymentSubmissionService::class)
                ->submit(
                    $r,
                    $org,
                    $grant,
                    24000,
                    now('Asia/Kuala_Lumpur')->toDateString(),
                    'EQ-DENIED',
                    $this->proofFile()
                )
        );

        $this->assertDatabaseCount('academy_payment_submissions', 0);
    }

    public function test_payment_proof_does_not_mark_order_paid(): void
    {
        [$f, $a, $owner, $r, $org, $invoice, $id] = $this->submitted();

        $this->assertSame('pending_payment', $a->fresh()->status);

        $this->assertDatabaseHas('academy_payment_submissions', [
            'id' => $id,
            'status' => 'pending',
        ]);

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_parent_cannot_confirm_own_payment(): void
    {
        [$f, $a, $owner, $r, $org, $invoice, $id, $day]
            = $this->submitted();

        $this->blocked(
            fn () => app(AcademyPaymentReceiptService::class)
                ->confirm($r, $org, $id, 24000, $day, 'SELF-CONFIRM', receiptVerified: true)
        );

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_unrelated_owner_cannot_confirm_receipt(): void
    {
        [$f, $a, $owner, $r, $org, $invoice, $id, $day]
            = $this->submitted();

        $r = $this->actorRequest('owner');

        $this->blocked(
            fn () => app(AcademyPaymentReceiptService::class)
                ->confirm($r, $org, $id, 24000, $day, 'OTHER-OWNER', receiptVerified: true)
        );

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_recipient_confirmation_clears_order(): void
    {
        [$f, $a, $owner, $r, $org, $invoice, $id, $payment]
            = $this->paid();

        $this->assertSame('paid', $a->fresh()->status);

        $this->assertDatabaseHas('academy_payments', [
            'id' => $payment,
            'submission_id' => $id,
            'amount_minor' => 24000,
        ]);

        $this->assertDatabaseHas('academy_invoices', [
            'id' => $invoice,
            'status' => 'paid',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $org,
            'module' => 'equipment_preorder',
            'action' => 'payment_cleared',
        ]);
    }

    public function test_partial_payment_does_not_allow_purchasing(): void
    {
        [$f, $a, $owner, $r, $org, $invoice] = $this->paid(10000);

        $this->assertDatabaseHas('academy_invoices', [
            'id' => $invoice,
            'status' => 'partial',
        ]);

        $this->assertSame('pending_payment', $a->fresh()->status);

        $this->assertSame(
            [],
            $this->equipmentFinance()->purchaseSummary($r, $org)
        );

        $this->blocked(
            fn () => $this->equipmentFinance()
                ->advance($r, $org, $a->id, 'ordered'),
            409
        );
    }

    public function test_fake_paid_status_cannot_enable_purchasing(): void
    {
        [$f, $a, $owner, $r, $org, $invoice] = $this->payable();

        DB::table('academy_invoices')->where('id', $invoice)
            ->update(['status' => 'paid']);

        DB::table('academy_equipment_preorders')->where('id', $a->id)
            ->update(['status' => 'paid']);

        $this->actingAs($owner);
        $r = $this->participantRequest($owner, 'owner');

        $this->blocked(
            fn () => $this->equipmentFinance()
                ->advance($r, $org, $a->id, 'ordered'),
            409
        );
    }

    public function test_paid_order_appears_in_purchase_summary(): void
    {
        [$f, $a, $owner, $r, $org] = $this->paid();

        $summary = $this->equipmentFinance()->purchaseSummary($r, $org);

        $this->assertCount(1, $summary);
        $this->assertSame(2, $summary[0]['quantity']);
        $this->assertSame($f['variant_id'], $summary[0]['variant_id']);
        $this->assertSame([$a->id], $summary[0]['preorder_ids']);
        $this->assertArrayNotHasKey('cost_minor', $summary[0]);
    }

    public function test_admin_cannot_view_purchase_summary(): void
    {
        [$f, $a, $owner, $r, $org] = $this->billable();

        $r = $this->actorRequest('admin');

        $this->blocked(
            fn () => $this->equipmentFinance()->purchaseSummary($r, $org)
        );
    }

    public function test_ordered_items_leave_purchase_summary(): void
    {
        [$f, $a, $owner, $r, $org] = $this->paid();

        $this->equipmentFinance()->advance($r, $org, $a->id, 'ordered');

        $this->assertSame('ordered', $a->fresh()->status);

        $this->assertSame(
            [],
            $this->equipmentFinance()->purchaseSummary($r, $org)
        );
    }

    public function test_cannot_skip_purchasing_states(): void
    {
        [$f, $a, $owner, $r, $org] = $this->paid();

        $this->blocked(
            fn () => $this->equipmentFinance()
                ->advance($r, $org, $a->id, 'collected'),
            409
        );

        $this->assertSame('paid', $a->fresh()->status);
    }

    public function test_complete_purchasing_and_collection(): void
    {
        [$f, $a, $owner, $r, $org] = $this->paid();

        foreach (['ordered', 'ready_for_collection', 'collected'] as $state) {
            $this->equipmentFinance()->advance($r, $org, $a->id, $state);

            $this->assertSame($state, $a->fresh()->status);

            $this->assertDatabaseHas('academy_notifications', [
                'organization_id' => $org,
                'user_id' => $f['parent']->id,
                'event_type' => $state,
            ]);

            $this->assertDatabaseHas('audit_logs', [
                'organization_id' => $org,
                'module' => 'equipment_preorder',
                'action' => $state,
            ]);
        }

        $this->blocked(
            fn () => $this->equipmentFinance()
                ->advance($r, $org, $a->id, 'collected'),
            409
        );
    }

    public function test_purchasing_does_not_deduct_stock(): void
    {
        [$f, $a, $owner, $r, $org] = $this->paid();

        foreach (['ordered', 'ready_for_collection', 'collected'] as $state) {
            $this->equipmentFinance()->advance($r, $org, $a->id, $state);
        }

        $this->assertDatabaseHas('academy_equipment_variants', [
            'id' => $f['variant_id'],
            'stock_on_hand' => 0,
            'stock_reserved' => 0,
        ]);
    }

    public function test_equipment_finance_feature_lock(): void
    {
        [$f, $a, $owner, $r, $org] = $this->billable();

        config(['equipment.finance_enabled' => false]);

        $this->blocked(
            fn () => $this->equipmentFinance()->issue($r, $org, $a->id),
            404
        );
    }
}
