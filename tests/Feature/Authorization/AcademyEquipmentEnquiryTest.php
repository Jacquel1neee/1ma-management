<?php

namespace Tests\Feature\Authorization;

use App\Models\AcademyEquipmentEnquiry;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademyEquipmentCatalogService;
use App\Services\AcademyEquipmentEnquiryService;
use App\Services\AcademyEquipmentInventoryService;
use App\Services\AcademyEquipmentOrderService;
use App\Services\OrganizationContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class AcademyEquipmentEnquiryTest extends TestCase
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
            'equipment.enquiries_enabled' => true,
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

    public function test_zero_stock_enquiry_is_allowed(): void
    {
        $f = $this->enquiryFixture();
        $e = $this->submitEnquiry($f);

        $this->assertSame('submitted', $e->status);
        $this->assertSame(2, $e->quantity);
        $this->assertNull($e->quoted_total_minor);
    }

    public function test_enquiry_does_not_reserve_inventory(): void
    {
        $f = $this->enquiryFixture();

        $before = DB::table(
            'academy_equipment_stock_movements'
        )->count();

        $this->submitEnquiry($f);

        $this->assertDatabaseHas('academy_equipment_variants', [
            'id' => $f['variant_id'],
            'stock_on_hand' => 0,
            'stock_reserved' => 0,
        ]);

        $this->assertDatabaseCount(
            'academy_equipment_stock_movements',
            $before
        );
    }

    public function test_enquiry_does_not_create_stock_order(): void
    {
        $f = $this->enquiryFixture();

        $before = DB::table(
            'academy_equipment_orders'
        )->count();

        $this->submitEnquiry($f);

        $this->assertDatabaseCount('academy_equipment_orders', $before);
    }

    public function test_duplicate_enquiry_is_idempotent(): void
    {
        $f = $this->enquiryFixture();

        $first = $this->submitEnquiry($f);
        $second = $this->submitEnquiry($f);

        $this->assertSame($first->id, $second->id);

        $this->assertDatabaseCount('academy_equipment_enquiries', 1);
    }

    public function test_changed_quantity_replay_is_blocked(): void
    {
        $f = $this->enquiryFixture();

        $this->submitEnquiry($f);

        $this->blocked(
            fn () => $this->submitEnquiry($f, 3),
            409
        );
    }

    public function test_invalid_quantity_is_rejected(): void
    {
        $f = $this->enquiryFixture();

        $this->expectException(
            ValidationException::class
        );

        $this->submitEnquiry($f, 0);
    }

    public function test_missing_variant_is_rejected(): void
    {
        $f = $this->enquiryFixture();

        $f['variant_id'] = 99999999;

        $this->blocked(fn () => $this->submitEnquiry($f), 404);
    }

    public function test_unlinked_student_is_rejected(): void
    {
        $f = $this->enquiryFixture();

        $f['student_id'] = 99999999;

        $this->blocked(fn () => $this->submitEnquiry($f), 403);
    }

    public function test_revoked_guardian_cannot_view_enquiry(): void
    {
        $f = $this->enquiryFixture();

        $e = $this->submitEnquiry($f);

        DB::table('guardian_student')
            ->where('organization_id', $this->org())
            ->where('student_id', $f['student_id'])
            ->update(['portal_access_enabled' => false]);

        $this->blocked(
            fn () => $this->enquiryService()->detail(
                $this->enquiryParent($f),
                $this->org(),
                $e->id
            ),
            403
        );
    }

    public function test_owner_can_quote_zero_stock_item(): void
    {
        $f = $this->enquiryFixture();

        $e = $this->submitEnquiry($f);

        $quoted = $this->quoteEnquiry($e->id);

        $this->assertSame('quoted', $quoted->status);
        $this->assertSame(8500, $quoted->quoted_unit_minor);
        $this->assertSame(17000, $quoted->quoted_total_minor);
        $this->assertSame(1, $quoted->quote_version);
    }

    public function test_admin_cannot_authorize_financial_quote(): void
    {
        $f = $this->enquiryFixture();

        $e = $this->submitEnquiry($f);

        $this->actorRequest('admin');

        $this->blocked(
            fn () => $this->enquiryService()->quote(
                app('request'),
                $this->org(),
                $e->id,
                8500,
                now('Asia/Kuala_Lumpur')->addDays(7)->toDateString(),
                0
            ),
            403
        );
    }

    public function test_negative_quote_is_rejected(): void
    {
        $f = $this->enquiryFixture();

        $e = $this->submitEnquiry($f);

        $this->expectException(
            ValidationException::class
        );

        $this->quoteEnquiry($e->id, 0, -100);
    }

    public function test_parent_can_accept_quote(): void
    {
        $f = $this->enquiryFixture();

        $e = $this->submitEnquiry($f);

        $this->quoteEnquiry($e->id);

        $accepted = $this->enquiryService()->respond(
            $this->enquiryParent($f),
            $this->org(),
            $e->id,
            1,
            'accepted'
        );

        $this->assertSame('accepted', $accepted->status);
        $this->assertSame(17000, $accepted->quoted_total_minor);
    }

    public function test_parent_can_decline_quote(): void
    {
        $f = $this->enquiryFixture();

        $e = $this->submitEnquiry($f);

        $this->quoteEnquiry($e->id);

        $result = $this->enquiryService()->respond(
            $this->enquiryParent($f),
            $this->org(),
            $e->id,
            1,
            'declined'
        );

        $this->assertSame('declined', $result->status);
    }

    public function test_expired_quote_cannot_be_accepted(): void
    {
        $f = $this->enquiryFixture();

        $e = $this->submitEnquiry($f);

        $this->quoteEnquiry($e->id);

        DB::table(
            'academy_equipment_enquiries'
        )->where('id', $e->id)->update([
            'quote_valid_until' => '2000-01-01',
        ]);

        $this->blocked(
            fn () => $this->enquiryService()->respond(
                $this->enquiryParent($f),
                $this->org(),
                $e->id,
                1,
                'accepted'
            ),
            409
        );
    }

    public function test_old_quote_version_cannot_be_accepted(): void
    {
        $f = $this->enquiryFixture();

        $e = $this->submitEnquiry($f);

        $this->quoteEnquiry($e->id);

        $this->quoteEnquiry($e->id, 1, 9200);

        $this->blocked(
            fn () => $this->enquiryService()->respond(
                $this->enquiryParent($f),
                $this->org(),
                $e->id,
                1,
                'accepted'
            ),
            409
        );

        $this->assertSame(18400, $e->fresh()->quoted_total_minor);
    }

    public function test_parent_can_cancel_pending_enquiry(): void
    {
        $f = $this->enquiryFixture();

        $e = $this->submitEnquiry($f);

        $result = $this->enquiryService()->cancel(
            $this->enquiryParent($f),
            $this->org(),
            $e->id
        );

        $this->assertSame('cancelled', $result->status);
    }

    public function test_accepted_enquiry_cannot_be_cancelled_directly(): void
    {
        $f = $this->enquiryFixture();

        $e = $this->submitEnquiry($f);

        $this->quoteEnquiry($e->id);

        $this->enquiryService()->respond(
            $this->enquiryParent($f),
            $this->org(),
            $e->id,
            1,
            'accepted'
        );

        $this->blocked(
            fn () => $this->enquiryService()->cancel(
                $this->enquiryParent($f),
                $this->org(),
                $e->id
            ),
            409
        );
    }

    public function test_acceptance_does_not_post_payment(): void
    {
        $f = $this->enquiryFixture();

        $before = DB::table(
            'academy_payments'
        )->count();

        $e = $this->submitEnquiry($f);

        $this->quoteEnquiry($e->id);

        $this->enquiryService()->respond(
            $this->enquiryParent($f),
            $this->org(),
            $e->id,
            1,
            'accepted'
        );

        $this->assertDatabaseCount('academy_payments', $before);
    }

    public function test_enquiry_submission_is_audited(): void
    {
        $f = $this->enquiryFixture();

        $this->submitEnquiry($f);

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->org(),
            'module' => 'equipment_enquiry',
            'action' => 'submitted',
        ]);
    }

    public function test_enquiries_remain_feature_locked(): void
    {
        $f = $this->enquiryFixture();

        config(['equipment.enquiries_enabled' => false]);

        $this->blocked(
            fn () => $this->submitEnquiry($f),
            404
        );
    }
}
