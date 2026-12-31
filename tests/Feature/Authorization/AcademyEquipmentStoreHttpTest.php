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

class AcademyEquipmentStoreHttpTest extends TestCase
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

    public function test_guest_cannot_open_store(): void
    {
        $this->equipmentEnabled();

        $this->get($this->storeUrl())->assertRedirect();
    }

    public function test_parent_can_open_store(): void
    {
        $f = $this->storeFixture();

        $this->get($this->storeUrl())
            ->assertOk()
            ->assertSee('Equipment Store')
            ->assertSee('GTF Training Dobok')
            ->assertSee('120.00')
            ->assertSee('Attendance Student');
    }

    public function test_owner_cannot_enter_parent_store(): void
    {
        $this->equipmentEnabled();
        $this->loginAs('owner');

        $this->get($this->storeUrl())->assertForbidden();
    }

    public function test_admin_cannot_enter_parent_store(): void
    {
        $this->equipmentEnabled();
        $this->loginAs('admin');

        $this->get($this->storeUrl())->assertForbidden();
    }

    public function test_coach_cannot_enter_parent_store(): void
    {
        $this->equipmentEnabled();
        $this->loginAs('coach');

        $this->get($this->storeUrl())->assertForbidden();
    }

    public function test_store_feature_lock(): void
    {
        $f = $this->storeFixture();

        config(['equipment.store_enabled' => false]);

        $this->get($this->storeUrl())->assertNotFound();
    }

    public function test_draft_product_is_hidden(): void
    {
        $f = $this->storeFixture();

        DB::table('academy_equipment_products')
            ->where('organization_id', $this->org())
            ->update(['status' => 'draft']);

        $this->get($this->storeUrl())
            ->assertOk()
            ->assertDontSee('GTF Training Dobok');
    }

    public function test_archived_product_is_hidden(): void
    {
        $f = $this->storeFixture();

        DB::table('academy_equipment_products')
            ->where('organization_id', $this->org())
            ->update(['status' => 'archived']);

        $this->get($this->storeUrl())
            ->assertOk()
            ->assertDontSee('GTF Training Dobok');
    }

    public function test_disabled_variant_is_hidden(): void
    {
        $f = $this->storeFixture();

        DB::table('academy_equipment_variants')
            ->where('id', $f['variant_id'])
            ->update(['is_active' => false]);

        $this->get($this->storeUrl())
            ->assertOk()
            ->assertDontSee('GTF Training Dobok');
    }

    public function test_zero_stock_product_can_be_previewed(): void
    {
        $f = $this->storeFixture();

        $this->storePreview($f)
            ->assertOk()
            ->assertSee('240.00')
            ->assertSee('Confirm order');

        $this->assertDatabaseCount('academy_equipment_preorders', 0);
    }

    public function test_parent_can_confirm_fixed_price_purchase(): void
    {
        $f = $this->storeFixture();

        $payload = $this->storeCheckout($f);

        $this->post(
            route('academy.equipment.store.place'),
            $payload
        )->assertRedirect($this->storeUrl());

        $this->assertDatabaseHas('academy_equipment_preorders', [
            'organization_id' => $this->org(),
            'ordered_by' => $f['parent']->id,
            'student_id' => $f['student_id'],
            'total_minor' => 24000,
            'status' => 'pending_payment',
        ]);

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_checkout_requires_confirmation(): void
    {
        $f = $this->storeFixture();

        $payload = $this->storeCheckout($f);
        unset($payload['confirmation']);

        $this->post(
            route('academy.equipment.store.place'),
            $payload
        )->assertSessionHasErrors('confirmation');

        $this->assertDatabaseCount('academy_equipment_preorders', 0);
    }

    public function test_checkout_rejects_price_injection(): void
    {
        $f = $this->storeFixture();

        $payload = $this->storeCheckout($f);
        $payload['total_minor'] = 1;

        $this->post(
            route('academy.equipment.store.place'),
            $payload
        )->assertSessionHasErrors('total_minor');

        $this->assertDatabaseCount('academy_equipment_preorders', 0);
    }

    public function test_checkout_rejects_student_replacement(): void
    {
        $f = $this->storeFixture();

        $payload = $this->storeCheckout($f);
        $payload['student_id'] = 99999;

        $this->post(
            route('academy.equipment.store.place'),
            $payload
        )->assertSessionHasErrors('student_id');
    }

    public function test_checkout_rejects_invalid_request_key(): void
    {
        $f = $this->storeFixture();

        $payload = $this->storeCheckout($f);
        $payload['request_key'] = (string) Str::uuid();

        $this->post(
            route('academy.equipment.store.place'),
            $payload
        )->assertStatus(409);
    }

    public function test_duplicate_checkout_cannot_create_second_order(): void
    {
        $f = $this->storeFixture();

        $payload = $this->storeCheckout($f);

        $this->post(
            route('academy.equipment.store.place'),
            $payload
        )->assertRedirect();

        $this->post(
            route('academy.equipment.store.place'),
            $payload
        )->assertStatus(409);

        $this->assertDatabaseCount('academy_equipment_preorders', 1);
    }

    public function test_price_change_requires_new_confirmation(): void
    {
        $f = $this->storeFixture();

        $payload = $this->storeCheckout($f);

        DB::table('academy_equipment_variants')
            ->where('id', $f['variant_id'])
            ->update(['price_minor' => 15000]);

        $this->post(
            route('academy.equipment.store.place'),
            $payload
        )->assertSessionHasErrors('cart');

        $this->assertDatabaseCount('academy_equipment_preorders', 0);
    }

    public function test_empty_cart_is_rejected(): void
    {
        $f = $this->storeFixture();

        $this->storePreview($f, 0)
            ->assertSessionHasErrors('cart');
    }

    public function test_negative_quantity_is_rejected(): void
    {
        $f = $this->storeFixture();

        $this->storePreview($f, -1)
            ->assertSessionHasErrors(
                'quantities.'.$f['variant_id']
            );
    }

    public function test_unlinked_student_is_rejected(): void
    {
        $f = $this->storeFixture();

        $other = $this->makeStudent();

        $this->post(
            route('academy.equipment.store.preview'),
            [
                'organization_id' => $this->org(),
                'student_id' => $other->id,
                'quantities' => [$f['variant_id'] => 1],
            ]
        )->assertForbidden();
    }

    public function test_revoked_guardian_cannot_checkout(): void
    {
        $f = $this->storeFixture();

        $payload = $this->storeCheckout($f);

        DB::table('guardian_student')
            ->where('guardian_id', $f['guardian'])
            ->update(['portal_access_enabled' => false]);

        $this->post(
            route('academy.equipment.store.place'),
            $payload
        )->assertForbidden();

        $this->assertDatabaseCount('academy_equipment_preorders', 0);
    }

    public function test_wrong_organization_is_rejected(): void
    {
        $f = $this->storeFixture();

        $this->post(
            route('academy.equipment.store.preview'),
            [
                'organization_id' => $this->org() + 999,
                'student_id' => $f['student_id'],
                'quantities' => [$f['variant_id'] => 1],
            ]
        )->assertForbidden();
    }

    public function test_parent_can_view_own_order(): void
    {
        $f = $this->storeFixture();

        $payload = $this->storeCheckout($f);

        $this->post(
            route('academy.equipment.store.place'),
            $payload
        )->assertRedirect();

        $this->get($this->storeUrl())
            ->assertOk()
            ->assertSee('Awaiting invoice')
            ->assertSee('Cancel order');
    }

    public function test_other_parent_cannot_see_order_history(): void
    {
        $f = $this->storeFixture();

        $payload = $this->storeCheckout($f);

        $this->post(
            route('academy.equipment.store.place'),
            $payload
        )->assertRedirect();

        $this->loginAs('parent');

        $this->get($this->storeUrl())
            ->assertOk()
            ->assertViewHas(
                'storeOrders',
                fn ($orders) => $orders->total() === 0
            );
    }

    public function test_parent_can_cancel_uninvoiced_order(): void
    {
        $f = $this->storeFixture();

        $payload = $this->storeCheckout($f);

        $this->post(
            route('academy.equipment.store.place'),
            $payload
        )->assertRedirect();

        $id = DB::table('academy_equipment_preorders')->value('id');

        $this->post(
            route('academy.equipment.store.cancel', $id),
            [
                'organization_id' => $this->org(),
                'confirmation' => '1',
            ]
        )->assertRedirect();

        $this->assertDatabaseHas('academy_equipment_preorders', [
            'id' => $id,
            'status' => 'cancelled',
        ]);
    }

    public function test_supplier_cost_is_not_exposed(): void
    {
        $f = $this->storeFixture();

        $this->get($this->storeUrl())
            ->assertOk()
            ->assertDontSee('cost_minor')
            ->assertDontSee('stock_reserved')
            ->assertViewHas(
                'storeVariants',
                fn ($variants) => ! property_exists($variants->first()->first(), 'cost_minor')
            );
    }

    public function test_storefront_does_not_reserve_stock(): void
    {
        $f = $this->storeFixture();

        $payload = $this->storeCheckout($f);

        $this->post(
            route('academy.equipment.store.place'),
            $payload
        )->assertRedirect();

        $this->assertDatabaseHas('academy_equipment_variants', [
            'id' => $f['variant_id'],
            'stock_on_hand' => 0,
            'stock_reserved' => 0,
        ]);
    }

    private function saveEquipmentCart(
        array $f,
        int $quantity = 2,
        array $changes = []
    ) {
        return $this->post(
            route('academy.equipment.store.preview'),
            array_replace([
                'organization_id' => $this->org(),
                'student_id' => $f['student_id'],
                'quantities' => [$f['variant_id'] => $quantity],
                'intent' => 'save',
            ], $changes)
        );
    }

    private function equipmentSavedKey(array $f): string
    {
        return 'equipment_saved_cart_'.$this->org().'_'.$f['parent']->id;
    }

    public function test_saved_cart_survives_store_reload(): void
    {
        $f = $this->storeFixture();

        $this->saveEquipmentCart($f)->assertRedirect();

        $response = $this->get($this->storeUrl())->assertOk();

        $response->assertSee('Shopping Cart');

        $this->assertSame(
            2,
            $response->viewData('storeSavedCart')['total_quantity']
        );
    }

    public function test_saved_cart_uses_catalog_total(): void
    {
        $f = $this->storeFixture();

        $this->saveEquipmentCart($f, 3)->assertRedirect();

        $this->assertSame(
            36000,
            session($this->equipmentSavedKey($f))['total_minor']
        );
    }

    public function test_saved_cart_quantity_can_be_updated(): void
    {
        $f = $this->storeFixture();

        $this->saveEquipmentCart($f, 2)->assertRedirect();
        $this->saveEquipmentCart($f, 4)->assertRedirect();

        $saved = session($this->equipmentSavedKey($f));

        $this->assertSame(4, $saved['total_quantity']);
        $this->assertSame(48000, $saved['total_minor']);
    }

    public function test_saved_cart_zero_quantity_removes_item(): void
    {
        $f = $this->storeFixture();

        $this->saveEquipmentCart($f)->assertRedirect();

        $this->saveEquipmentCart($f, 0)
            ->assertRedirect()
            ->assertSessionMissing($this->equipmentSavedKey($f));
    }

    public function test_saved_cart_can_be_cleared(): void
    {
        $f = $this->storeFixture();

        $this->saveEquipmentCart($f)->assertRedirect();

        $this->saveEquipmentCart($f, 2, [
            'intent' => 'clear',
        ])->assertRedirect()
            ->assertSessionMissing($this->equipmentSavedKey($f));
    }

    public function test_saved_cart_pagination_retains_selection(): void
    {
        $f = $this->storeFixture();

        $this->saveEquipmentCart($f, 3, [
            'go_page' => 2,
        ])->assertRedirect(
            route('academy.equipment.store', ['page' => 2])
        );

        $this->get($this->storeUrl().'?page=2')
            ->assertOk()
            ->assertSee('Shopping Cart');

        $this->assertSame(
            3,
            session($this->equipmentSavedKey($f))['total_quantity']
        );
    }

    public function test_saved_cart_missing_page_items_are_retained(): void
    {
        $f = $this->storeFixture();

        $this->saveEquipmentCart($f, 3)->assertRedirect();

        $this->saveEquipmentCart($f, 1, [
            'quantities' => [],
            'go_page' => 2,
        ])->assertRedirect();

        $this->assertSame(
            3,
            session($this->equipmentSavedKey($f))['total_quantity']
        );
    }

    public function test_saved_cart_expires_after_two_hours(): void
    {
        $f = $this->storeFixture();

        $this->saveEquipmentCart($f)->assertRedirect();

        $this->travel(121)->minutes();

        $this->get($this->storeUrl())
            ->assertOk()
            ->assertSessionMissing($this->equipmentSavedKey($f));

        $this->travelBack();
    }

    public function test_saved_cart_rejects_price_injection(): void
    {
        $f = $this->storeFixture();

        $this->saveEquipmentCart($f, 2, [
            'total_minor' => 1,
        ])->assertSessionHasErrors('total_minor');

        $this->assertNull(session($this->equipmentSavedKey($f)));
    }

    public function test_saved_cart_rejects_invalid_quantity(): void
    {
        $f = $this->storeFixture();

        $this->saveEquipmentCart($f, 1000)
            ->assertSessionHasErrors(
                'quantities.'.$f['variant_id']
            );
    }

    public function test_saved_cart_rejects_unlinked_student(): void
    {
        $f = $this->storeFixture();

        $other = $this->makeStudent();

        $this->saveEquipmentCart($f, 2, [
            'student_id' => $other->id,
        ])->assertForbidden();
    }

    public function test_saved_cart_rejects_foreign_organization(): void
    {
        $f = $this->storeFixture();

        $this->saveEquipmentCart($f, 2, [
            'organization_id' => 999999,
        ])->assertForbidden();
    }

    public function test_saved_cart_is_removed_after_guardian_revocation(): void
    {
        $f = $this->storeFixture();

        $this->saveEquipmentCart($f)->assertRedirect();

        DB::table('guardian_student')
            ->where('guardian_id', $f['guardian'])
            ->update(['portal_access_enabled' => false]);

        $response = $this->get($this->storeUrl());

        $this->assertContains($response->status(), [200, 403]);

        $response->assertDontSee('Shopping Cart');

        if ($response->status() === 200) {
            $response->assertSessionMissing(
                $this->equipmentSavedKey($f)
            );
        }
    }

    public function test_saved_cart_modification_invalidates_checkout(): void
    {
        $f = $this->storeFixture();

        $payload = $this->storeCheckout($f);

        $this->saveEquipmentCart($f, 3)->assertRedirect();

        $this->post(
            route('academy.equipment.store.place'),
            $payload
        )->assertStatus(409);

        $this->assertDatabaseCount('academy_equipment_preorders', 0);
    }

    public function test_saved_cart_clear_invalidates_checkout(): void
    {
        $f = $this->storeFixture();

        $payload = $this->storeCheckout($f);

        $this->saveEquipmentCart($f, 1, [
            'intent' => 'clear',
        ])->assertRedirect();

        $this->post(
            route('academy.equipment.store.place'),
            $payload
        )->assertStatus(409);

        $this->assertDatabaseCount('academy_equipment_preorders', 0);
    }

    public function test_saved_cart_cleared_after_checkout(): void
    {
        $f = $this->storeFixture();

        $payload = $this->storeCheckout($f);

        $this->post(
            route('academy.equipment.store.place'),
            $payload
        )->assertRedirect()
            ->assertSessionMissing($this->equipmentSavedKey($f));

        $this->assertDatabaseCount('academy_equipment_preorders', 1);
    }

    public function test_saved_cart_does_not_create_order_or_payment(): void
    {
        $f = $this->storeFixture();

        $this->saveEquipmentCart($f, 2)->assertRedirect();

        $this->assertDatabaseCount('academy_equipment_preorders', 0);
        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_saved_cart_contains_no_supplier_cost(): void
    {
        $f = $this->storeFixture();

        $this->saveEquipmentCart($f)->assertRedirect();

        $saved = session($this->equipmentSavedKey($f));

        $this->assertNotEmpty($saved['items']);

        foreach ($saved['items'] as $item) {
            $this->assertArrayNotHasKey('cost_minor', $item);
            $this->assertArrayNotHasKey('supplier_cost', $item);
        }
    }

    public function test_saved_cart_rechecks_current_price(): void
    {
        $f = $this->storeFixture();

        $this->saveEquipmentCart($f, 2)->assertRedirect();

        DB::table('academy_equipment_variants')
            ->where('id', $f['variant_id'])
            ->update(['price_minor' => 15000]);

        $response = $this->storePreview($f, 2)->assertOk();

        $this->assertSame(
            30000,
            $response->viewData('storeReview')['summary']['total_minor']
        );
    }

    public function test_saved_cart_does_not_reserve_stock(): void
    {
        $f = $this->storeFixture();

        $this->saveEquipmentCart($f, 5)->assertRedirect();

        $this->assertDatabaseHas('academy_equipment_variants', [
            'id' => $f['variant_id'],
            'stock_on_hand' => 0,
            'stock_reserved' => 0,
        ]);
    }

    private function multiPageEquipmentFixture(): array
    {
        $f = $this->storeFixture();

        $product = (array) DB::table('academy_equipment_products')
            ->where('organization_id', $this->org())
            ->where('id', $f['product']->id)
            ->first();

        $variant = (array) DB::table('academy_equipment_variants')
            ->where('organization_id', $this->org())
            ->where('id', $f['variant_id'])
            ->first();

        unset($product['id'], $variant['id']);

        DB::table('academy_equipment_products')
            ->where('id', $f['product']->id)
            ->where('organization_id', $this->org())
            ->update(['sort_order' => 0]);

        for ($number = 2; $number <= 13; $number++) {
            $productId = DB::table('academy_equipment_products')
                ->insertGetId(array_replace($product, [
                    'name' => 'Acceptance Product '.$number,
                    'sort_order' => $number,
                    'image_path' => null,
                    'status' => 'published',
                ]));

            $variantId = DB::table('academy_equipment_variants')
                ->insertGetId(array_replace($variant, [
                    'product_id' => $productId,
                    'sku' => 'ACCEPTANCE-'.$number,
                    'name' => 'Acceptance Size '.$number,
                    'price_minor' => 5000,
                    'stock_on_hand' => 0,
                    'stock_reserved' => 0,
                    'is_active' => true,
                ]));

            if ($number === 13) {
                $f['second_page_product'] = $productId;
                $f['second_page_variant'] = $variantId;
            }
        }

        return $f;
    }

    private function addSecondPageEquipment(array $f)
    {
        return $this->saveEquipmentCart($f, 1, [
            'quantities' => [
                $f['second_page_variant'] => 3,
            ],
        ]);
    }

    public function test_equipment_acceptance_real_second_page(): void
    {
        $f = $this->multiPageEquipmentFixture();

        $first = $this->get($this->storeUrl())
            ->assertOk();

        $this->assertSame(
            2,
            $first->viewData('storeProducts')->lastPage()
        );

        $this->assertCount(
            12,
            $first->viewData('storeProducts')->items()
        );

        $first->assertDontSee('Acceptance Product 13');

        $second = $this->get($this->storeUrl().'?page=2')
            ->assertOk()
            ->assertSee('Acceptance Product 13');

        $this->assertCount(
            1,
            $second->viewData('storeProducts')->items()
        );
    }

    public function test_equipment_acceptance_cross_page_cart(): void
    {
        $f = $this->multiPageEquipmentFixture();

        $this->saveEquipmentCart($f, 2, [
            'go_page' => 2,
        ])->assertRedirect();

        $this->get($this->storeUrl().'?page=2')
            ->assertOk()
            ->assertSee('Shopping Cart')
            ->assertSee('Acceptance Product 13');

        $this->addSecondPageEquipment($f)->assertRedirect();

        $saved = session($this->equipmentSavedKey($f));

        $this->assertCount(2, $saved['items']);
        $this->assertSame(5, $saved['total_quantity']);
        $this->assertSame(39000, $saved['total_minor']);

        $this->assertSame(
            2,
            $saved['quantities'][$f['variant_id']]
        );

        $this->assertSame(
            3,
            $saved['quantities'][$f['second_page_variant']]
        );
    }

    public function test_equipment_acceptance_update_only_one_page(): void
    {
        $f = $this->multiPageEquipmentFixture();

        $this->saveEquipmentCart($f, 2)->assertRedirect();
        $this->addSecondPageEquipment($f)->assertRedirect();

        $this->saveEquipmentCart($f, 1)->assertRedirect();

        $saved = session($this->equipmentSavedKey($f));

        $this->assertSame(4, $saved['total_quantity']);
        $this->assertSame(27000, $saved['total_minor']);

        $this->assertSame(
            3,
            $saved['quantities'][$f['second_page_variant']]
        );
    }

    public function test_equipment_acceptance_remove_one_of_two_products(): void
    {
        $f = $this->multiPageEquipmentFixture();

        $this->saveEquipmentCart($f, 2)->assertRedirect();
        $this->addSecondPageEquipment($f)->assertRedirect();

        $this->saveEquipmentCart($f, 0)->assertRedirect();

        $saved = session($this->equipmentSavedKey($f));

        $this->assertCount(1, $saved['items']);
        $this->assertSame(15000, $saved['total_minor']);
        $this->assertSame(3, $saved['total_quantity']);

        $this->assertArrayNotHasKey(
            $f['variant_id'],
            $saved['quantities']
        );
    }

    public function test_equipment_acceptance_combined_checkout(): void
    {
        $f = $this->multiPageEquipmentFixture();

        $this->saveEquipmentCart($f, 2)->assertRedirect();
        $this->addSecondPageEquipment($f)->assertRedirect();

        $response = $this->post(
            route('academy.equipment.store.preview'),
            [
                'organization_id' => $this->org(),
                'student_id' => $f['student_id'],
                'intent' => 'review',
            ]
        )->assertOk();

        $review = $response->viewData('storeReview');

        $this->assertCount(2, $review['cart']);

        $this->assertSame(
            39000,
            $review['summary']['total_minor']
        );

        $this->post(
            route('academy.equipment.store.place'),
            [
                'organization_id' => $this->org(),
                'request_key' => $review['request_key'],
                'confirmation' => '1',
            ]
        )->assertRedirect()
            ->assertSessionMissing($this->equipmentSavedKey($f));

        $this->assertDatabaseCount(
            'academy_equipment_preorders',
            1
        );

        $this->assertDatabaseCount(
            'academy_equipment_preorder_items',
            2
        );

        $this->assertDatabaseHas('academy_equipment_preorders', [
            'organization_id' => $this->org(),
            'student_id' => $f['student_id'],
            'ordered_by' => $f['parent']->id,
            'total_minor' => 39000,
            'status' => 'pending_payment',
        ]);

        $this->assertDatabaseHas('academy_equipment_preorder_items', [
            'organization_id' => $this->org(),
            'variant_id' => $f['variant_id'],
            'quantity' => 2,
            'unit_price_minor' => 12000,
            'line_total_minor' => 24000,
        ]);

        $this->assertDatabaseHas('academy_equipment_preorder_items', [
            'organization_id' => $this->org(),
            'variant_id' => $f['second_page_variant'],
            'quantity' => 3,
            'unit_price_minor' => 5000,
            'line_total_minor' => 15000,
        ]);

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_equipment_acceptance_combined_price_change(): void
    {
        $f = $this->multiPageEquipmentFixture();

        $this->saveEquipmentCart($f, 2)->assertRedirect();
        $this->addSecondPageEquipment($f)->assertRedirect();

        $review = $this->storePreview($f, 2)
            ->assertOk()
            ->viewData('storeReview');

        DB::table('academy_equipment_variants')
            ->where('organization_id', $this->org())
            ->where('id', $f['second_page_variant'])
            ->update(['price_minor' => 6500]);

        $this->post(
            route('academy.equipment.store.place'),
            [
                'organization_id' => $this->org(),
                'request_key' => $review['request_key'],
                'confirmation' => '1',
            ]
        )->assertSessionHasErrors('cart');

        $this->assertDatabaseCount(
            'academy_equipment_preorders',
            0
        );

        $updated = $this->storePreview($f, 2)
            ->assertOk()
            ->viewData('storeReview');

        $this->assertSame(
            43500,
            $updated['summary']['total_minor']
        );
    }

    public function test_equipment_acceptance_two_linked_students_cannot_mix(): void
    {
        $f = $this->storeFixture();

        $other = $this->makeStudent();

        DB::table('guardian_student')->insert([
            'organization_id' => $this->org(),
            'guardian_id' => $f['guardian'],
            'student_id' => $other->id,
            'relationship' => 'parent',
            'is_primary_contact' => true,
            'is_emergency_contact' => false,
            'portal_access_enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->saveEquipmentCart($f, 2)->assertRedirect();

        $this->saveEquipmentCart($f, 3, [
            'student_id' => $other->id,
        ])->assertSessionHasErrors('cart');

        $saved = session($this->equipmentSavedKey($f));

        $this->assertSame(
            $f['student_id'],
            $saved['student_id']
        );

        $this->assertSame(2, $saved['total_quantity']);

        $this->saveEquipmentCart($f, 1, [
            'intent' => 'clear',
        ])->assertRedirect();

        $this->saveEquipmentCart($f, 3, [
            'student_id' => $other->id,
        ])->assertRedirect();

        $this->assertSame(
            (int) $other->id,
            session($this->equipmentSavedKey($f))['student_id']
        );
    }

    public function test_equipment_acceptance_multi_product_zero_stock(): void
    {
        $f = $this->multiPageEquipmentFixture();

        $this->saveEquipmentCart($f, 2)->assertRedirect();
        $this->addSecondPageEquipment($f)->assertRedirect();

        foreach (
            [$f['variant_id'], $f['second_page_variant']] as $variant
        ) {
            $this->assertDatabaseHas(
                'academy_equipment_variants',
                [
                    'organization_id' => $this->org(),
                    'id' => $variant,
                    'stock_on_hand' => 0,
                    'stock_reserved' => 0,
                ]
            );
        }

        $this->assertDatabaseCount(
            'academy_equipment_preorders',
            0
        );

        $this->assertDatabaseCount('academy_payments', 0);
    }
}
