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

class AcademyEquipmentCatalogHttpTest extends TestCase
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

    private function catalogUrl(): string
    {
        return route('academy.equipment.catalog');
    }

    private function catalogOwner()
    {
        $this->equipmentEnabled();

        return $this->loginAs('owner');
    }

    private function catalogProduct(): array
    {
        $this->equipmentEnabled();

        [$request, $category, $product] = $this->productFixture();

        $this->equipmentActor($request->user());

        return [$category, $product];
    }

    private function catalogOption(): array
    {
        $this->equipmentEnabled();

        [$request, $category, $product, $variant]
            = $this->variantFixture();

        $this->equipmentActor($request->user());

        return [$category, $product, $variant];
    }

    public function test_guest_cannot_open_catalog(): void
    {
        $this->equipmentEnabled();

        $this->get($this->catalogUrl())->assertRedirect();
    }

    public function test_owner_can_open_empty_catalog(): void
    {
        $this->catalogOwner();

        $this->get($this->catalogUrl())
            ->assertOk()
            ->assertSee('Product catalog')
            ->assertSee('No products found.');
    }

    public function test_owner_creates_category(): void
    {
        $this->catalogOwner();

        $this->post(route('academy.equipment.category'), [
            'organization_id' => $this->org(),
            'name' => 'Sparring equipment',
            'code' => 'SPARRING',
        ])->assertRedirect($this->catalogUrl());

        $this->assertDatabaseHas('academy_equipment_categories', [
            'organization_id' => $this->org(),
            'code' => 'sparring',
        ]);
    }

    public function test_owner_creates_product_draft(): void
    {
        [$category, $product] = $this->catalogProduct();

        $this->post(route('academy.equipment.product'), [
            'organization_id' => $this->org(),
            'category_id' => $category->id,
            'name' => 'GTF Sparring Gloves',
            'name_zh' => '对打手套',
        ])->assertRedirect($this->catalogUrl());

        $this->assertDatabaseHas('academy_equipment_products', [
            'organization_id' => $this->org(),
            'name' => 'GTF Sparring Gloves',
            'status' => 'draft',
        ]);
    }

    public function test_owner_creates_zero_stock_variant(): void
    {
        [$category, $product] = $this->catalogProduct();

        $this->post(
            route('academy.equipment.variant', $product->id),
            [
                'organization_id' => $this->org(),
                'name' => 'Size 150',
                'sku' => 'GTF-150',
                'size' => '150',
                'color' => 'White',
                'price' => '125.50',
            ]
        )->assertRedirect($this->catalogUrl());

        $this->assertDatabaseHas('academy_equipment_variants', [
            'organization_id' => $this->org(),
            'price_minor' => 12550,
            'stock_on_hand' => 0,
            'stock_reserved' => 0,
        ]);
    }

    public function test_owner_updates_price_in_ringgit(): void
    {
        [$category, $product, $variant] = $this->catalogOption();

        $this->post(
            route('academy.equipment.pricing', $variant->id),
            [
                'organization_id' => $this->org(),
                'price' => '139.90',
            ]
        )->assertRedirect($this->catalogUrl());

        $this->assertSame(13990, (int) $variant->fresh()->price_minor);
        $this->assertSame(7000, (int) $variant->fresh()->cost_minor);
    }

    public function test_one_decimal_price_is_supported(): void
    {
        [$category, $product, $variant] = $this->catalogOption();

        $this->post(
            route('academy.equipment.pricing', $variant->id),
            [
                'organization_id' => $this->org(),
                'price' => '9.5',
            ]
        )->assertRedirect($this->catalogUrl());

        $this->assertSame(950, (int) $variant->fresh()->price_minor);
    }

    public function test_zero_price_is_rejected(): void
    {
        [$category, $product, $variant] = $this->catalogOption();

        $this->post(
            route('academy.equipment.pricing', $variant->id),
            [
                'organization_id' => $this->org(),
                'price' => '0.00',
            ]
        )->assertSessionHasErrors('price');

        $this->assertSame(12000, (int) $variant->fresh()->price_minor);
    }

    public function test_invalid_decimal_precision_is_rejected(): void
    {
        [$category, $product, $variant] = $this->catalogOption();

        $this->post(
            route('academy.equipment.pricing', $variant->id),
            [
                'organization_id' => $this->org(),
                'price' => '120.999',
            ]
        )->assertSessionHasErrors('price');
    }

    public function test_supplier_cost_injection_is_rejected(): void
    {
        [$category, $product, $variant] = $this->catalogOption();

        $this->post(
            route('academy.equipment.pricing', $variant->id),
            [
                'organization_id' => $this->org(),
                'price' => '100.00',
                'cost_minor' => 1,
            ]
        )->assertSessionHasErrors('cost_minor');

        $this->assertSame(7000, (int) $variant->fresh()->cost_minor);
    }

    public function test_stock_injection_is_rejected(): void
    {
        [$category, $product] = $this->catalogProduct();

        $this->post(
            route('academy.equipment.variant', $product->id),
            [
                'organization_id' => $this->org(),
                'name' => 'Size 160',
                'sku' => 'GTF-160',
                'price' => '120.00',
                'stock_on_hand' => 500,
            ]
        )->assertSessionHasErrors('stock_on_hand');

        $this->assertDatabaseCount('academy_equipment_variants', 0);
    }

    public function test_owner_can_publish_product(): void
    {
        [$category, $product, $variant] = $this->catalogOption();

        $this->post(
            route('academy.equipment.publish', $product->id),
            ['organization_id' => $this->org()]
        )->assertRedirect($this->catalogUrl());

        $this->assertSame('published', $product->fresh()->status);
    }

    public function test_product_without_variant_cannot_publish(): void
    {
        [$category, $product] = $this->catalogProduct();

        $this->post(
            route('academy.equipment.publish', $product->id),
            ['organization_id' => $this->org()]
        )->assertSessionHasErrors('variant');

        $this->assertSame('draft', $product->fresh()->status);
    }

    public function test_archiving_requires_confirmation(): void
    {
        [$category, $product, $variant] = $this->catalogOption();

        $this->post(
            route('academy.equipment.archive', $product->id),
            ['organization_id' => $this->org()]
        )->assertSessionHasErrors('confirmation');
    }

    public function test_owner_can_archive_published_product(): void
    {
        [$category, $product, $variant] = $this->catalogOption();

        $this->post(
            route('academy.equipment.publish', $product->id),
            ['organization_id' => $this->org()]
        )->assertRedirect();

        $this->post(
            route('academy.equipment.archive', $product->id),
            [
                'organization_id' => $this->org(),
                'confirmation' => '1',
            ]
        )->assertRedirect($this->catalogUrl());

        $this->assertSame('archived', $product->fresh()->status);
        $this->assertDatabaseCount('academy_equipment_products', 1);
    }

    public function test_admin_cannot_access_owner_catalog(): void
    {
        $this->equipmentEnabled();
        $this->loginAs('admin');

        $this->get($this->catalogUrl())->assertForbidden();
    }

    public function test_parent_cannot_access_owner_catalog(): void
    {
        $this->equipmentEnabled();
        $this->loginAs('parent');

        $this->get($this->catalogUrl())->assertForbidden();
    }

    public function test_coach_cannot_access_owner_catalog(): void
    {
        $this->equipmentEnabled();
        $this->loginAs('coach');

        $this->get($this->catalogUrl())->assertForbidden();
    }

    public function test_stale_organization_rejected(): void
    {
        $this->catalogOwner();

        $this->post(route('academy.equipment.category'), [
            'organization_id' => $this->org() + 1000,
            'name' => 'Wrong academy',
            'code' => 'WRONG',
        ])->assertForbidden();

        $this->assertDatabaseCount('academy_equipment_categories', 0);
    }

    public function test_product_name_is_escaped(): void
    {
        [$category, $product] = $this->catalogProduct();

        DB::table('academy_equipment_products')
            ->where('id', $product->id)
            ->update(['name' => '<script>unsafeCatalog()</script>']);

        $this->get($this->catalogUrl())
            ->assertOk()
            ->assertDontSee('<script>unsafeCatalog()</script>', false)
            ->assertSee('&lt;script&gt;unsafeCatalog()', false);
    }

    public function test_owner_can_upload_private_photo(): void
    {
        [$category, $product] = $this->catalogProduct();

        $this->post(
            route('academy.equipment.upload', $product->id),
            [
                'organization_id' => $this->org(),
                'image' => $this->proofFile(),
            ]
        )->assertRedirect($this->catalogUrl());

        $path = $product->fresh()->image_path;

        $this->assertNotNull($path);

        Storage::disk('local')->assertExists($path);

        $this->assertStringStartsWith(
            'equipment/'.$this->org().'/'.$product->id.'/',
            $path
        );

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'equipment',
            'action' => 'product_image_updated',
            'organization_id' => $this->org(),
        ]);

        $this->get(route('academy.equipment.image', $product->id))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_parent_cannot_access_management_photo(): void
    {
        [$category, $product] = $this->catalogProduct();

        $this->post(
            route('academy.equipment.upload', $product->id),
            [
                'organization_id' => $this->org(),
                'image' => $this->proofFile(),
            ]
        )->assertRedirect();

        $this->loginAs('parent');

        $this->get(route('academy.equipment.image', $product->id))
            ->assertForbidden();
    }

    public function test_invalid_image_is_rejected(): void
    {
        [$category, $product] = $this->catalogProduct();

        $file = UploadedFile::fake()
            ->createWithContent('unsafe.png', 'Not a valid image');

        $this->post(
            route('academy.equipment.upload', $product->id),
            [
                'organization_id' => $this->org(),
                'image' => $file,
            ]
        )->assertSessionHasErrors('image');

        $this->assertNull($product->fresh()->image_path);
    }

    public function test_private_image_path_cannot_be_injected(): void
    {
        [$category, $product] = $this->catalogProduct();

        $this->post(
            route('academy.equipment.upload', $product->id),
            [
                'organization_id' => $this->org(),
                'image_path' => '../private-file',
                'image' => $this->proofFile(),
            ]
        )->assertSessionHasErrors('image_path');

        $this->assertNull($product->fresh()->image_path);
    }

    public function test_catalog_does_not_expose_supplier_cost(): void
    {
        [$category, $product, $variant] = $this->catalogOption();

        $this->get($this->catalogUrl())
            ->assertOk()
            ->assertSee('120.00')
            ->assertDontSee('cost_minor')
            ->assertViewHas(
                'catalogVariants',
                fn ($variants) => ! property_exists($variants->first()->first(), 'cost_minor')
            );
    }

    public function test_catalog_feature_lock(): void
    {
        $this->catalogOwner();

        config(['equipment.management_enabled' => false]);

        $this->get($this->catalogUrl())->assertNotFound();
    }
}
