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
use App\Services\AcademyModuleRuntime;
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

class AcademyEquipmentNavigationHttpTest extends TestCase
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

    public function test_owner_dashboard_has_product_management(): void
    {
        $this->equipmentEnabled();
        $this->loginAs('owner');

        $this->get('/admin')
            ->assertOk()
            ->assertSee('data-ui="equipment-owner-entry"', false)
            ->assertSee('data-ui="equipment-catalog-shortcut"', false)
            ->assertSee(route('academy.equipment.catalog'), false);
    }

    public function test_owner_dashboard_has_equipment_orders(): void
    {
        $this->equipmentEnabled();
        $this->loginAs('owner');

        $this->get('/admin')
            ->assertOk()
            ->assertSee('data-ui="equipment-orders-shortcut"', false)
            ->assertSee(route('academy.equipment.index'), false);
    }

    public function test_owner_dashboard_has_purchase_list(): void
    {
        $this->equipmentEnabled();
        $this->loginAs('owner');

        $this->get('/admin')
            ->assertOk()
            ->assertSee('data-ui="equipment-purchase-shortcut"', false)
            ->assertSee(
                route('academy.equipment.index', ['status' => 'paid']),
                false
            );
    }

    public function test_owner_sidebar_and_mobile_navigation(): void
    {
        $this->equipmentEnabled();
        $this->loginAs('owner');

        $response = $this->get('/admin');

        $response->assertOk();

        $html = $response->getContent();

        $this->assertGreaterThanOrEqual(
            3,
            substr_count(
                $html,
                'href="'.route('academy.equipment.index').'"'
            )
        );
    }

    public function test_admin_does_not_receive_owner_shortcuts(): void
    {
        $this->equipmentEnabled();
        $this->loginAs('admin');

        $this->get('/admin')
            ->assertOk()
            ->assertDontSee('data-ui="equipment-owner-entry"', false)
            ->assertDontSee(route('academy.equipment.catalog'), false);
    }

    public function test_coach_does_not_receive_owner_shortcuts(): void
    {
        $this->equipmentEnabled();
        $this->loginAs('coach');

        $this->get('/admin')
            ->assertOk()
            ->assertDontSee('data-ui="equipment-owner-entry"', false);
    }

    public function test_parent_member_portal_has_store(): void
    {
        $this->storeFixture();

        $this->get('/member')
            ->assertOk()
            ->assertSee('data-ui="equipment-parent-entry"', false)
            ->assertSee(route('academy.equipment.store'), false)
            ->assertSee('Equipment Store');
    }

    public function test_parent_member_portal_has_order_history(): void
    {
        $this->storeFixture();

        $this->get('/member')
            ->assertOk()
            ->assertSee(
                route('academy.equipment.store').'#my-orders',
                false
            )
            ->assertSee('My equipment orders');
    }

    public function test_parent_does_not_receive_catalog_management(): void
    {
        $this->storeFixture();

        $this->get('/member')
            ->assertOk()
            ->assertDontSee(
                route('academy.equipment.catalog'),
                false
            );
    }

    public function test_public_home_has_store_entry(): void
    {
        $this->equipmentEnabled();

        $this->get('/')
            ->assertOk()
            ->assertSee('data-ui="equipment-public-entry"', false)
            ->assertSee(route('academy.equipment.store'), false);
    }

    public function test_guest_store_remains_protected(): void
    {
        $this->equipmentEnabled();

        $this->get(route('academy.equipment.store'))
            ->assertRedirect(route('login'));
    }

    public function test_guest_catalog_remains_protected(): void
    {
        $this->equipmentEnabled();

        $this->get(route('academy.equipment.catalog'))
            ->assertRedirect(route('login'));
    }

    public function test_disabled_store_hides_public_entry(): void
    {
        $this->equipmentEnabled();

        config(['equipment.store_enabled' => false]);

        $this->get('/')
            ->assertOk()
            ->assertDontSee('data-ui="equipment-public-entry"', false);
    }

    public function test_disabled_management_hides_owner_entry(): void
    {
        $this->equipmentEnabled();
        $this->loginAs('owner');

        config(['equipment.management_enabled' => false]);

        $this->get('/admin')
            ->assertOk()
            ->assertDontSee('data-ui="equipment-owner-entry"', false);
    }

    public function test_disabled_store_hides_member_entry(): void
    {
        $this->storeFixture();

        config(['equipment.store_enabled' => false]);

        $this->get('/member')
            ->assertOk()
            ->assertDontSee('data-ui="equipment-parent-entry"', false);
    }

    private function configureModuleSecurity(
        array $modules,
        ?int $organizationId = null
    ): void {
        $organizationId ??= (int) $this->academy->id;

        $this->assertSame(
            'sqlite',
            DB::connection()->getDriverName()
        );

        $this->assertSame(
            ':memory:',
            DB::connection()->getDatabaseName()
        );

        $actor = auth()->user();

        $this->assertNotNull($actor);

        $modules = app(
            AcademyModuleRuntime::class
        )->validateDependencies($modules);

        $previous = DB::table('academy_module_revisions')
            ->where('organization_id', $organizationId)
            ->orderByDesc('version')
            ->first();

        $before = $previous
            ? json_decode(
                $previous->enabled_modules,
                true,
                512,
                JSON_THROW_ON_ERROR
            )
            : [];

        DB::table('academy_module_revisions')->insert([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $organizationId,
            'changed_by' => $actor->id,
            'version' => (int) ($previous->version ?? 0) + 1,
            'enabled_modules' => json_encode(
                $modules,
                JSON_THROW_ON_ERROR
            ),
            'added_modules' => json_encode(
                array_values(array_diff($modules, $before)),
                JSON_THROW_ON_ERROR
            ),
            'removed_modules' => json_encode(
                array_values(array_diff($before, $modules)),
                JSON_THROW_ON_ERROR
            ),
            'created_at' => now(),
        ]);

        config([
            'organization.authorization_enabled' => true,
            'academy-modules.enforcement_enabled' => true,
            'academy-modules.legacy_unconfigured_enabled' => false,
        ]);
    }

    public function test_module_security_owner_disabled_catalog_returns_403(): void
    {
        $this->equipmentEnabled();
        $this->loginAs('owner');

        $this->configureModuleSecurity(['students']);

        $this->get(route('academy.equipment.catalog'))
            ->assertForbidden();
    }

    public function test_module_security_owner_enabled_catalog_returns_200(): void
    {
        $this->equipmentEnabled();
        $this->loginAs('owner');

        $this->configureModuleSecurity([
            'students',
            'equipment',
        ]);

        $this->get(route('academy.equipment.catalog'))
            ->assertOk();
    }

    public function test_module_security_parent_cannot_access_owner_catalog(): void
    {
        $this->equipmentEnabled();
        $this->loginAs('parent');

        $this->configureModuleSecurity([
            'students',
            'equipment',
            'member_portal',
        ]);

        $this->get(route('academy.equipment.catalog'))
            ->assertForbidden();
    }

    public function test_module_security_disabled_post_is_forbidden(): void
    {
        $this->equipmentEnabled();
        $this->loginAs('owner');

        $this->configureModuleSecurity(['students']);

        $this->post(
            route('academy.equipment.category'),
            []
        )->assertForbidden();
    }

    public function test_module_security_disabled_post_does_not_mutate_revision(): void
    {
        $this->equipmentEnabled();
        $this->loginAs('owner');

        $this->configureModuleSecurity(['students']);

        $before = DB::table('academy_module_revisions')
            ->where('organization_id', $this->academy->id)
            ->orderBy('id')
            ->get()
            ->toJson();

        $this->post(
            route('academy.equipment.category'),
            ['name' => 'Unauthorized test category']
        )->assertForbidden();

        $after = DB::table('academy_module_revisions')
            ->where('organization_id', $this->academy->id)
            ->orderBy('id')
            ->get()
            ->toJson();

        $this->assertSame($before, $after);
    }

    public function test_module_security_disabled_store_returns_403(): void
    {
        $this->storeFixture();

        $this->configureModuleSecurity([
            'students',
            'member_portal',
        ]);

        $this->get(route('academy.equipment.store'))
            ->assertForbidden();
    }

    public function test_module_security_enabled_store_returns_200(): void
    {
        $this->storeFixture();

        $this->configureModuleSecurity([
            'students',
            'member_portal',
            'equipment',
        ]);

        $this->get(route('academy.equipment.store'))
            ->assertOk();
    }

    public function test_module_security_disabled_store_preview_returns_403(): void
    {
        $this->storeFixture();

        $this->configureModuleSecurity([
            'students',
            'member_portal',
        ]);

        $this->post(
            route('academy.equipment.store.preview'),
            []
        )->assertForbidden();
    }

    public function test_module_security_owner_dashboard_hides_equipment(): void
    {
        $this->equipmentEnabled();
        $this->loginAs('owner');

        $this->configureModuleSecurity(['students']);

        $this->get('/admin')
            ->assertOk()
            ->assertDontSee(
                'data-ui="equipment-owner-entry"',
                false
            )
            ->assertDontSee(
                'href="'.route('academy.equipment.catalog').'"',
                false
            )
            ->assertDontSee(
                'href="'.route('academy.equipment.index').'"',
                false
            );
    }

    public function test_module_security_owner_dashboard_keeps_enabled_equipment(): void
    {
        $this->equipmentEnabled();
        $this->loginAs('owner');

        $this->configureModuleSecurity([
            'students',
            'equipment',
        ]);

        $this->get('/admin')
            ->assertOk()
            ->assertSee(
                'data-ui="equipment-owner-entry"',
                false
            )
            ->assertSee(
                route('academy.equipment.catalog'),
                false
            );
    }

    public function test_module_security_member_dashboard_hides_disabled_equipment(): void
    {
        $this->storeFixture();

        $this->configureModuleSecurity([
            'students',
            'member_portal',
        ]);

        $this->get('/member')
            ->assertOk()
            ->assertDontSee(
                'data-ui="equipment-parent-entry"',
                false
            )
            ->assertDontSee(
                route('academy.equipment.store').'#my-orders',
                false
            );
    }

    public function test_module_security_member_dashboard_keeps_enabled_equipment(): void
    {
        $this->storeFixture();

        $this->configureModuleSecurity([
            'students',
            'member_portal',
            'equipment',
        ]);

        $this->get('/member')
            ->assertOk()
            ->assertSee(
                'data-ui="equipment-parent-entry"',
                false
            );
    }

    public function test_module_security_latest_revision_takes_effect(): void
    {
        $this->equipmentEnabled();
        $this->loginAs('owner');

        $this->configureModuleSecurity([
            'students',
            'equipment',
        ]);

        $this->get(route('academy.equipment.catalog'))
            ->assertOk();

        $this->configureModuleSecurity(['students']);

        $this->get(route('academy.equipment.catalog'))
            ->assertForbidden();
    }

    public function test_module_security_forged_tenant_session_is_denied(): void
    {
        $this->equipmentEnabled();

        $user = $this->loginAs('owner');

        $this->configureModuleSecurity([
            'students',
            'equipment',
        ]);

        $invalidOrganizationId = (int) DB::table(
            'organizations'
        )->max('id') + 1000;

        $this->withSession([
            OrganizationContext::SESSION_KEY => [
                'user_id' => $user->id,
                'organization_id' => $invalidOrganizationId,
            ],
        ]);

        $this->get(route('academy.equipment.catalog'))
            ->assertForbidden();
    }

    public function test_module_security_disabled_membership_is_denied(): void
    {
        $this->equipmentEnabled();

        $user = $this->loginAs('owner');

        $this->configureModuleSecurity([
            'students',
            'equipment',
        ]);

        OrganizationMembership::query()
            ->where('organization_id', $this->academy->id)
            ->where('user_id', $user->id)
            ->update(['is_active' => false]);

        $this->get(route('academy.equipment.catalog'))
            ->assertForbidden();
    }

    public function test_module_security_disabled_organization_is_denied(): void
    {
        $this->equipmentEnabled();
        $this->loginAs('owner');

        $this->configureModuleSecurity([
            'students',
            'equipment',
        ]);

        $this->academy->forceFill([
            'is_active' => false,
        ])->saveOrFail();

        $this->get(route('academy.equipment.catalog'))
            ->assertForbidden();
    }

    public function test_module_security_portal_disable_blocks_member_dashboard(): void
    {
        $this->storeFixture();

        $this->configureModuleSecurity([
            'students',
            'equipment',
        ]);

        $this->get('/member')
            ->assertForbidden();
    }

    public function test_module_security_enforcement_off_restores_legacy_access(): void
    {
        $this->equipmentEnabled();
        $this->loginAs('owner');

        $this->configureModuleSecurity(['students']);

        $this->get(route('academy.equipment.catalog'))
            ->assertForbidden();

        config([
            'academy-modules.enforcement_enabled' => false,
        ]);

        $this->get(route('academy.equipment.catalog'))
            ->assertOk();
    }
}
