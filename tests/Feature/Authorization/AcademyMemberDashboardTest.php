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
use Carbon\Carbon;
use Carbon\CarbonImmutable;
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

class AcademyMemberDashboardTest extends TestCase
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

    private function memberFamily(): array
    {
        $f = $this->storeFixture();

        $f['student']->forceFill([
            'name' => 'Family Alpha',
            'belt_rank' => 'yellow',
        ])->saveOrFail();

        return $f;
    }

    private function secondMemberChild(array $f): Student
    {
        $student = $this->makeStudent();

        $student->forceFill([
            'name' => 'Family Beta',
        ])->saveOrFail();

        DB::table('guardian_student')->insert([
            'organization_id' => $this->org(),
            'guardian_id' => $f['guardian'],
            'student_id' => $student->id,
            'relationship' => 'parent',
            'is_primary_contact' => true,
            'is_emergency_contact' => false,
            'portal_access_enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $student;
    }

    private function memberAttendance(
        array $f,
        string $status = 'present',
        string $sessionStatus = 'scheduled',
        ?string $start = null,
        string $title = 'Member Training'
    ): void {
        $profile = DB::table('academy_coach_profiles')
            ->where('organization_id', $this->org())
            ->where('user_id', $f['parent']->id)
            ->value('id');

        if (! $profile) {
            $profile = DB::table('academy_coach_profiles')
                ->insertGetId([
                    'organization_id' => $this->org(),
                    'user_id' => $f['parent']->id,
                    'currency' => 'MYR',
                    'rate_minor' => 987654,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
        }

        $begin = $start
            ? CarbonImmutable::parse($start, 'UTC')
            : CarbonImmutable::now('UTC')->subHours(4);

        $session = DB::table('academy_class_sessions')
            ->insertGetId([
                'organization_id' => $this->org(),
                'coach_profile_id' => $profile,
                'title' => $title,
                'starts_at_utc' => $begin->toDateTimeString(),
                'ends_at_utc' => $begin->addHour()->toDateTimeString(),
                'rate_snapshot_minor' => 987654,
                'currency' => 'MYR',
                'status' => $sessionStatus,
                'created_by' => $f['parent']->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        DB::table('academy_student_attendance')->insert([
            'organization_id' => $this->org(),
            'class_session_id' => $session,
            'student_id' => $f['student_id'],
            'status' => $status,
            'recorded_by' => $f['parent']->id,
            'updated_by' => $f['parent']->id,
            'correction_reason' => 'PRIVATE INTERNAL NOTE',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function memberTime(): void
    {
        $this->travelTo(
            Carbon::parse(
                '2026-12-20 12:00:00',
                'Asia/Kuala_Lumpur'
            )
        );
    }

    public function test_parent_can_view_own_child_profile(): void
    {
        $f = $this->memberFamily();

        $this->get('/member')
            ->assertOk()
            ->assertSee('My Children')
            ->assertSee('Family Alpha')
            ->assertSee($f['student']->student_code)
            ->assertSee('Yellow Belt');
    }

    public function test_parent_can_switch_between_children(): void
    {
        $f = $this->memberFamily();

        $other = $this->secondMemberChild($f);

        $response = $this->get('/member?child='.$other->id)
            ->assertOk();

        $data = $response->viewData('memberDashboard');

        $this->assertCount(2, $data['students']);
        $this->assertSame('Family Beta', $data['selected']['name']);
    }

    public function test_parent_cannot_request_unlinked_student(): void
    {
        $this->memberFamily();

        $other = $this->makeStudent();

        $this->get('/member?child='.$other->id)
            ->assertNotFound();
    }

    public function test_revoked_guardian_cannot_view_child(): void
    {
        $f = $this->memberFamily();

        DB::table('guardian_student')
            ->where('guardian_id', $f['guardian'])
            ->update(['portal_access_enabled' => false]);

        $this->get('/member?child='.$f['student_id'])
            ->assertNotFound();
    }

    public function test_inactive_guardian_is_excluded(): void
    {
        $f = $this->memberFamily();

        DB::table('guardians')
            ->where('id', $f['guardian'])
            ->update(['is_active' => false]);

        $this->get('/member')
            ->assertOk()
            ->assertDontSee('Family Alpha');
    }

    public function test_paused_student_is_excluded(): void
    {
        $f = $this->memberFamily();

        DB::table('students')
            ->where('id', $f['student_id'])
            ->update(['status' => 'paused']);

        $this->get('/member')
            ->assertOk()
            ->assertDontSee('Family Alpha');
    }

    public function test_deleted_student_is_excluded(): void
    {
        $f = $this->memberFamily();

        $f['student']->delete();

        $this->get('/member')
            ->assertOk()
            ->assertDontSee('Family Alpha');
    }

    public function test_own_student_account_can_view_profile(): void
    {
        $student = $this->makeStudent();
        $user = $this->loginAs('student');

        $student->forceFill([
            'user_id' => $user->id,
            'name' => 'Self Profile Student',
        ])->saveOrFail();

        $this->get('/member')
            ->assertOk()
            ->assertSee('My Student Profile')
            ->assertSee('Self Profile Student');
    }

    public function test_student_cannot_request_another_student(): void
    {
        $own = $this->makeStudent();
        $other = $this->makeStudent();

        $user = $this->loginAs('student');

        $own->forceFill([
            'user_id' => $user->id,
        ])->saveOrFail();

        $this->get('/member?child='.$other->id)
            ->assertNotFound();
    }

    public function test_guest_cannot_access_student_panel(): void
    {
        $this->get('/member')
            ->assertRedirect();
    }

    public function test_member_profile_escapes_student_name(): void
    {
        $f = $this->memberFamily();

        $f['student']->forceFill([
            'name' => '<script>alert(999)</script>',
        ])->saveOrFail();

        $this->get('/member')
            ->assertOk()
            ->assertDontSee('<script>alert(999)</script>', false);
    }

    public function test_member_current_month_has_empty_state(): void
    {
        $this->memberFamily();

        $response = $this->get('/member')
            ->assertOk()
            ->assertSee('No attendance records for this month.');

        $this->assertNull(
            $response->viewData('memberDashboard')['attendance']['rate']
        );
    }

    public function test_member_attendance_present_late_absent(): void
    {
        $this->memberTime();

        $f = $this->memberFamily();

        $this->memberAttendance($f, 'present');
        $this->memberAttendance($f, 'late');
        $this->memberAttendance($f, 'absent');

        $response = $this->get('/member')->assertOk();

        $attendance = $response->viewData(
            'memberDashboard'
        )['attendance'];

        $this->assertSame(1, $attendance['present']);
        $this->assertSame(1, $attendance['late']);
        $this->assertSame(1, $attendance['absent']);
        $this->assertSame(2, $attendance['attended']);
        $this->assertSame(3, $attendance['total']);
        $this->assertSame(67, $attendance['rate']);
    }

    public function test_member_cancelled_class_is_excluded(): void
    {
        $this->memberTime();
        $f = $this->memberFamily();

        $this->memberAttendance($f, 'present', 'cancelled');

        $response = $this->get('/member')->assertOk();

        $this->assertSame(
            0,
            $response->viewData('memberDashboard')['attendance']['total']
        );
    }

    public function test_member_void_attendance_is_excluded(): void
    {
        $this->memberTime();
        $f = $this->memberFamily();

        $this->memberAttendance($f, 'void');

        $response = $this->get('/member')->assertOk();

        $this->assertSame(
            0,
            $response->viewData('memberDashboard')['attendance']['total']
        );
    }

    public function test_member_future_class_is_excluded(): void
    {
        $this->memberTime();
        $f = $this->memberFamily();

        $this->memberAttendance(
            $f,
            'present',
            'scheduled',
            '2026-12-25 08:00:00'
        );

        $response = $this->get('/member')->assertOk();

        $this->assertSame(
            0,
            $response->viewData('memberDashboard')['attendance']['total']
        );
    }

    public function test_member_attendance_respects_local_month_boundary(): void
    {
        $this->memberTime();
        $f = $this->memberFamily();

        $this->memberAttendance(
            $f,
            'present',
            'scheduled',
            '2026-11-30 17:00:00'
        );

        $response = $this->get('/member?month=2026-12')->assertOk();

        $this->assertSame(
            1,
            $response->viewData('memberDashboard')['attendance']['total']
        );

        $response = $this->get('/member?month=2026-11')->assertOk();

        $this->assertSame(
            0,
            $response->viewData('memberDashboard')['attendance']['total']
        );
    }

    public function test_member_attendance_excludes_other_child(): void
    {
        $this->memberTime();
        $f = $this->memberFamily();

        $other = $this->secondMemberChild($f);

        $this->memberAttendance($f);

        $response = $this->get('/member?child='.$other->id)->assertOk();

        $this->assertSame(
            0,
            $response->viewData('memberDashboard')['attendance']['total']
        );
    }

    public function test_member_salary_and_internal_notes_are_private(): void
    {
        $this->memberTime();
        $f = $this->memberFamily();

        $this->memberAttendance($f);

        $this->get('/member')
            ->assertOk()
            ->assertSee('Member Training')
            ->assertDontSee('987654')
            ->assertDontSee('PRIVATE INTERNAL NOTE');
    }

    public function test_member_future_month_is_rejected(): void
    {
        $this->memberTime();
        $this->memberFamily();

        $this->get('/member?month=2027-01')
            ->assertNotFound();
    }

    public function test_member_other_academy_student_is_rejected(): void
    {
        $this->memberFamily();

        $external = new Organization;

        $external->forceFill([
            'name' => 'Other Academy',
            'slug' => 'other-member-academy',
            'student_code_prefix' => 'OTH',
            'is_active' => true,
        ])->saveOrFail();

        $other = $this->makeStudent($external);

        $this->get('/member?child='.$other->id)
            ->assertNotFound();
    }

    public function test_member_dashboard_is_not_publicly_cacheable(): void
    {
        $this->memberFamily();

        $response = $this->get('/member')->assertOk();

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );
    }

    public function test_member_existing_equipment_navigation_preserved(): void
    {
        $this->memberFamily();

        $this->get('/member')
            ->assertOk()
            ->assertSee('Equipment Store')
            ->assertSee('My equipment orders')
            ->assertSee(route('logout'), false);
    }

    public function test_member_dan_rank_is_displayed(): void
    {
        $f = $this->memberFamily();

        $f['student']->forceFill([
            'belt_rank' => 'black',
            'dan' => 2,
        ])->saveOrFail();

        $this->get('/member')
            ->assertOk()
            ->assertSee('Black Belt')
            ->assertSee('2 Dan');
    }

    private function memberBillingPage(array $f)
    {
        $this->equipmentActor($f['parent'], 'parent');

        return $this->get('/member?child='.$f['student_id'])
            ->assertOk();
    }

    private function memberBillingData(array $f): array
    {
        return $this->memberBillingPage($f)
            ->viewData('memberDashboard')['billing'];
    }

    public function test_member_billing_empty_membership(): void
    {
        $f = $this->memberFamily();

        $billing = $this->memberBillingData($f);

        $this->assertNull($billing['membership']);
        $this->assertSame([], $billing['invoices']);
    }

    public function test_member_billing_shows_current_plan(): void
    {
        [$f] = $this->billable();

        $this->memberBillingPage($f)
            ->assertSee('Equipment fixture')
            ->assertSee('Monthly fee')
            ->assertSee('RM 130.00');
    }

    public function test_member_billing_uses_membership_price_snapshot(): void
    {
        [$f] = $this->billable();

        DB::table('academy_membership_plans')
            ->where('organization_id', $this->org())
            ->update(['monthly_fee_minor' => 99900]);

        $billing = $this->memberBillingData($f);

        $this->assertSame(
            13000,
            $billing['membership']['monthly_fee_minor']
        );
    }

    public function test_member_billing_next_date_visible(): void
    {
        [$f] = $this->billable();

        $day = now()->startOfMonth()->toDateString();

        $billing = $this->memberBillingData($f);

        $this->assertSame(
            $day,
            $billing['membership']['next_billing_on']
        );
    }

    public function test_member_billing_expired_membership(): void
    {
        [$f] = $this->billable();

        DB::table('academy_student_memberships')
            ->where('student_id', $f['student_id'])
            ->update([
                'starts_on' => now()->subMonths(2)->toDateString(),
                'ends_on' => now()->subDays(3)->toDateString(),
            ]);

        $billing = $this->memberBillingData($f);

        $this->assertSame('expired', $billing['membership']['status']);
    }

    public function test_member_billing_future_membership(): void
    {
        [$f] = $this->billable();

        DB::table('academy_student_memberships')
            ->where('student_id', $f['student_id'])
            ->update([
                'starts_on' => now()->addDays(5)->toDateString(),
            ]);

        $billing = $this->memberBillingData($f);

        $this->assertSame('upcoming', $billing['membership']['status']);
    }

    public function test_member_billing_authorized_invoice(): void
    {
        [$f] = $this->payable();

        $billing = $this->memberBillingData($f);

        $this->assertTrue($billing['finance_allowed']);
        $this->assertCount(1, $billing['invoices']);
        $this->assertSame(24000, $billing['outstanding_minor']);
    }

    public function test_member_billing_does_not_expose_bank_number(): void
    {
        [$f] = $this->payable();

        $this->memberBillingPage($f)
            ->assertDontSee('0000001234')
            ->assertDontSee('account_number');
    }

    public function test_member_billing_expired_grant_hidden(): void
    {
        [$f, , , , , , $grant] = $this->payable();

        DB::table('academy_payment_authorizations')
            ->where('id', $grant)
            ->update([
                'expires_at_utc' => now('UTC')->subDay(),
            ]);

        $billing = $this->memberBillingData($f);

        $this->assertSame([], $billing['invoices']);
        $this->assertSame(0, $billing['outstanding_minor']);
    }

    public function test_member_billing_revoked_grant_hidden(): void
    {
        [$f, , , , , , $grant] = $this->payable();

        DB::table('academy_payment_authorizations')
            ->where('id', $grant)
            ->update([
                'is_active' => false,
                'revoked_at_utc' => now('UTC'),
            ]);

        $billing = $this->memberBillingData($f);

        $this->assertSame([], $billing['invoices']);
    }

    public function test_member_billing_inactive_bank_hidden(): void
    {
        [$f, , , , , , , $bank] = $this->payable();

        DB::table('receiving_bank_accounts')
            ->where('id', $bank->id)
            ->update(['is_active' => false]);

        $billing = $this->memberBillingData($f);

        $this->assertSame(0, $billing['outstanding_minor']);
    }

    public function test_member_billing_inactive_recipient_hidden(): void
    {
        [$f, , $owner] = $this->payable();

        DB::table('users')
            ->where('id', $owner->id)
            ->update(['is_active' => false]);

        $billing = $this->memberBillingData($f);

        $this->assertSame([], $billing['invoices']);
    }

    public function test_member_billing_pending_proof_does_not_reduce_balance(): void
    {
        [$f] = $this->submitted();

        $billing = $this->memberBillingData($f);

        $this->assertSame(24000, $billing['outstanding_minor']);
        $this->assertSame(1, $billing['pending_count']);
        $this->assertSame('pending', $billing['invoices'][0]['status']);

        $this->assertDatabaseCount('academy_payments', 0);
    }

    public function test_member_billing_partial_receipt(): void
    {
        [$f] = $this->paid(10000);

        $billing = $this->memberBillingData($f);

        $this->assertSame(14000, $billing['outstanding_minor']);
        $this->assertSame('partial', $billing['invoices'][0]['status']);
        $this->assertSame(
            10000,
            $billing['invoices'][0]['received_minor']
        );
    }

    public function test_member_billing_confirmed_payment_clears_balance(): void
    {
        [$f] = $this->paid();

        $billing = $this->memberBillingData($f);

        $this->assertSame(0, $billing['outstanding_minor']);
        $this->assertSame([], $billing['invoices']);
    }

    public function test_member_billing_overdue_invoice(): void
    {
        [$f, , , , , $invoice] = $this->payable();

        DB::table('academy_invoices')
            ->where('id', $invoice)
            ->update([
                'due_on' => now('Asia/Kuala_Lumpur')
                    ->subDays(5)->toDateString(),
            ]);

        $billing = $this->memberBillingData($f);

        $this->assertSame(24000, $billing['overdue_minor']);
        $this->assertSame('overdue', $billing['invoices'][0]['status']);
    }

    public function test_member_billing_due_today_not_overdue(): void
    {
        [$f, , , , , $invoice] = $this->payable();

        DB::table('academy_invoices')
            ->where('id', $invoice)
            ->update([
                'due_on' => now('Asia/Kuala_Lumpur')->toDateString(),
            ]);

        $billing = $this->memberBillingData($f);

        $this->assertSame(0, $billing['overdue_minor']);
        $this->assertSame(24000, $billing['outstanding_minor']);
    }

    public function test_member_billing_sibling_isolation(): void
    {
        [$f] = $this->payable();

        $other = $this->secondMemberChild($f);

        $this->equipmentActor($f['parent'], 'parent');

        $response = $this->get('/member?child='.$other->id)
            ->assertOk();

        $billing = $response->viewData('memberDashboard')['billing'];

        $this->assertNull($billing['membership']);
        $this->assertSame([], $billing['invoices']);
        $this->assertSame(0, $billing['outstanding_minor']);
    }

    public function test_member_billing_revoked_family_blocked(): void
    {
        [$f] = $this->payable();

        DB::table('guardian_student')
            ->where('guardian_id', $f['guardian'])
            ->update(['portal_access_enabled' => false]);

        $this->equipmentActor($f['parent'], 'parent');

        $this->get('/member?child='.$f['student_id'])
            ->assertNotFound();
    }

    public function test_member_billing_student_financial_privacy(): void
    {
        [$f] = $this->payable();

        $student = $this->loginAs('student');

        DB::table('students')
            ->where('id', $f['student_id'])
            ->update(['user_id' => $student->id]);

        $response = $this->get('/member')
            ->assertOk()
            ->assertSee('Equipment fixture')
            ->assertDontSee('Monthly fee')
            ->assertDontSee('RM 130.00')
            ->assertDontSee('RM 240.00')
            ->assertDontSee('Outstanding balance');

        $billing = $response->viewData('memberDashboard')['billing'];

        $this->assertFalse($billing['finance_allowed']);

        $this->assertArrayNotHasKey(
            'monthly_fee_minor',
            $billing['membership']
        );

        $this->assertSame([], $billing['invoices']);
    }

    public function test_member_billing_preserves_payment_center(): void
    {
        [$f] = $this->payable();

        $this->memberBillingPage($f)
            ->assertSee('Open My Payments')
            ->assertSee(route('academy.payer.index'), false);
    }

    public function test_member_billing_read_does_not_create_payment(): void
    {
        [$f] = $this->payable();

        $this->memberBillingPage($f);
        $this->memberBillingPage($f);

        $this->assertDatabaseCount('academy_payments', 0);
        $this->assertDatabaseCount('academy_payment_submissions', 0);
    }

    private function enableMemberAchievements(): void
    {
        config([
            'grading.parent_enabled' => true,
            'grading.workflow_enabled' => true,
            'competitions.registration_enabled' => true,
            'competitions.results_enabled' => true,
            'competitions.teams_enabled' => true,
        ]);
    }

    private function achievementPage(array $f)
    {
        $this->equipmentActor($f['parent'], 'parent');

        return $this->get('/member?child='.$f['student_id'])
            ->assertOk();
    }

    private function achievementExam(
        array $f,
        ?string $result = 'passed',
        bool $promote = false
    ): int {
        $org = $this->org();
        $owner = $this->loginAs('owner');

        $event = DB::table('academy_grading_events')
            ->insertGetId([
                'organization_id' => $org,
                'title' => 'Member Grading Examination',
                'starts_at_utc' => '2026-12-12 03:00:00',
                'registration_closes_at_utc' => '2026-12-10 03:00:00',
                'status' => 'registration_closed',
                'created_by' => $owner->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        $rule = DB::table('academy_grading_rules')
            ->insertGetId([
                'organization_id' => $org,
                'grading_event_id' => $event,
                'from_belt_rank' => 'white',
                'from_dan' => 0,
                'to_belt_rank' => 'yellow_tips',
                'to_dan' => 0,
                'fee_minor' => 0,
                'currency' => 'MYR',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        $application = DB::table('academy_grading_applications')
            ->insertGetId([
                'organization_id' => $org,
                'grading_event_id' => $event,
                'grading_rule_id' => $rule,
                'student_id' => $f['student_id'],
                'guardian_id' => $f['guardian'],
                'submitted_by' => $f['parent']->id,
                'status' => 'approved',
                'from_belt_rank' => 'white',
                'from_dan' => 0,
                'to_belt_rank' => 'yellow_tips',
                'to_dan' => 0,
                'fee_minor' => 0,
                'currency' => 'MYR',
                'result' => $result,
                'result_recorded_by' => $result ? $owner->id : null,
                'result_recorded_at' => $result
                    ? '2026-12-12 05:00:00'
                    : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        if ($promote) {
            DB::table('academy_belt_promotions')->insert([
                'organization_id' => $org,
                'grading_application_id' => $application,
                'student_id' => $f['student_id'],
                'from_belt_rank' => 'white',
                'from_dan' => 0,
                'to_belt_rank' => 'yellow_tips',
                'to_dan' => 0,
                'promoted_by' => $owner->id,
                'promoted_at' => '2026-12-12 05:30:00',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $application;
    }

    public function test_member_achievement_parent_dashboard(): void
    {
        $this->enableMemberAchievements();

        $f = $this->memberFamily();

        $this->achievementPage($f)
            ->assertSee('My Progress')
            ->assertSee('My Achievements')
            ->assertSee('Competition history');
    }

    public function test_member_achievement_empty_medals(): void
    {
        $this->enableMemberAchievements();

        $f = $this->memberFamily();

        $data = $this->achievementPage($f)
            ->viewData('memberDashboard')['achievements'];

        $this->assertSame(0, $data['medals']['gold']);
        $this->assertSame(0, $data['medals']['silver']);
        $this->assertSame(0, $data['medals']['bronze']);
        $this->assertSame(0, $data['medals']['total']);
    }

    public function test_member_achievement_grading_feature_lock(): void
    {
        $this->enableMemberAchievements();

        config(['grading.parent_enabled' => false]);

        $f = $this->memberFamily();

        $this->achievementPage($f)
            ->assertDontSee('data-ui="member-grading-history"', false)
            ->assertSee('My Achievements');
    }

    public function test_member_achievement_workflow_feature_lock(): void
    {
        $this->enableMemberAchievements();

        config(['grading.workflow_enabled' => false]);

        $f = $this->memberFamily();

        $this->achievementPage($f)
            ->assertDontSee('data-ui="member-grading-history"', false);
    }

    public function test_member_achievement_results_feature_lock(): void
    {
        $this->enableMemberAchievements();

        config(['competitions.results_enabled' => false]);

        $f = $this->memberFamily();

        $this->achievementPage($f)
            ->assertDontSee('data-ui="member-achievements"', false)
            ->assertSee('My Progress');
    }

    public function test_member_achievement_registration_feature_lock(): void
    {
        $this->enableMemberAchievements();

        config(['competitions.registration_enabled' => false]);

        $f = $this->memberFamily();

        $this->achievementPage($f)
            ->assertDontSee('data-ui="member-achievements"', false);
    }

    public function test_member_achievement_official_promotion(): void
    {
        $this->enableMemberAchievements();

        $f = $this->memberFamily();

        $this->achievementExam($f, 'passed', true);

        $response = $this->achievementPage($f);

        $response->assertSee('White Belt')
            ->assertSee('Yellow Tips')
            ->assertSee('Member Grading Examination')
            ->assertSee('12 Dec 2026');

        $data = $response->viewData('memberDashboard')['achievements'];

        $this->assertCount(1, $data['promotions']);
        $this->assertCount(1, $data['examinations']);
    }

    public function test_member_achievement_pass_does_not_invent_promotion(): void
    {
        $this->enableMemberAchievements();

        $f = $this->memberFamily();

        $this->achievementExam($f);

        $data = $this->achievementPage($f)
            ->viewData('memberDashboard')['achievements'];

        $this->assertCount(1, $data['examinations']);
        $this->assertCount(0, $data['promotions']);

        $this->assertSame(
            'passed',
            $data['examinations'][0]['result']
        );
    }

    public function test_member_achievement_failed_exam(): void
    {
        $this->enableMemberAchievements();

        $f = $this->memberFamily();

        $this->achievementExam($f, 'failed');

        $response = $this->achievementPage($f);

        $response->assertSee('Not passed');

        $this->assertSame(
            [],
            $response->viewData('memberDashboard')['achievements']['promotions']
        );
    }

    public function test_member_achievement_pending_result(): void
    {
        $this->enableMemberAchievements();

        $f = $this->memberFamily();

        $this->achievementExam($f, null);

        $data = $this->achievementPage($f)
            ->viewData('memberDashboard')['achievements'];

        $this->assertNull($data['examinations'][0]['result']);
        $this->assertSame([], $data['promotions']);
    }

    public function test_member_achievement_sibling_isolation(): void
    {
        $this->enableMemberAchievements();

        $f = $this->memberFamily();

        $other = $this->secondMemberChild($f);

        $this->achievementExam($f, 'passed', true);

        $this->equipmentActor($f['parent'], 'parent');

        $response = $this->get('/member?child='.$other->id)
            ->assertOk()
            ->assertDontSee('Member Grading Examination');

        $data = $response->viewData('memberDashboard')['achievements'];

        $this->assertSame([], $data['examinations']);
        $this->assertSame([], $data['promotions']);
    }

    public function test_member_achievement_revoked_guardian(): void
    {
        $this->enableMemberAchievements();

        $f = $this->memberFamily();

        $this->achievementExam($f, 'passed', true);

        DB::table('guardian_student')
            ->where('guardian_id', $f['guardian'])
            ->update(['portal_access_enabled' => false]);

        $this->equipmentActor($f['parent'], 'parent');

        $this->get('/member?child='.$f['student_id'])
            ->assertNotFound();
    }

    public function test_member_achievement_student_can_view_own_result(): void
    {
        $this->enableMemberAchievements();

        $f = $this->memberFamily();

        $this->achievementExam($f, 'passed', true);

        $user = $this->loginAs('student');

        DB::table('students')
            ->where('id', $f['student_id'])
            ->update(['user_id' => $user->id]);

        $this->get('/member')
            ->assertOk()
            ->assertSee('Member Grading Examination')
            ->assertSee('Yellow Tips')
            ->assertDontSee('Outstanding balance');
    }

    public function test_member_achievement_student_pending_review_hidden(): void
    {
        $this->enableMemberAchievements();

        $f = $this->memberFamily();

        $this->achievementExam($f, null);

        $user = $this->loginAs('student');

        DB::table('students')
            ->where('id', $f['student_id'])
            ->update(['user_id' => $user->id]);

        $this->get('/member')
            ->assertOk()
            ->assertDontSee('Member Grading Examination');
    }

    public function test_member_achievement_exam_title_escaped(): void
    {
        $this->enableMemberAchievements();

        $f = $this->memberFamily();

        $this->achievementExam($f);

        DB::table('academy_grading_events')
            ->where('organization_id', $this->org())
            ->update(['title' => '<script>alert(555)</script>']);

        $this->achievementPage($f)
            ->assertDontSee('<script>alert(555)</script>', false);
    }

    public function test_member_achievement_does_not_change_belt(): void
    {
        $this->enableMemberAchievements();

        $f = $this->memberFamily();

        $this->achievementExam($f);

        $before = $f['student']->fresh()->belt_rank;

        $this->achievementPage($f);
        $this->achievementPage($f);

        $this->assertSame(
            $before,
            $f['student']->fresh()->belt_rank
        );

        $this->assertDatabaseCount('academy_belt_promotions', 0);
    }

    public function test_member_achievement_gtf_names_preserved(): void
    {
        $this->assertSame(
            'Sparring',
            config('competitions.disciplines.sparring.en')
        );

        $this->assertSame(
            'Pattern',
            config('competitions.disciplines.pattern.en')
        );

        $this->assertSame(
            'Team Sparring',
            config('competitions.disciplines.team_sparring.en')
        );

        $this->assertSame(
            'Team Pattern',
            config('competitions.disciplines.team_pattern.en')
        );

        $this->assertArrayNotHasKey(
            'brown',
            config('academy.belts')
        );
    }

    public function test_member_achievement_other_services_preserved(): void
    {
        $this->enableMemberAchievements();

        $f = $this->memberFamily();

        $this->achievementPage($f)
            ->assertSee('Equipment Store')
            ->assertSee('My equipment orders')
            ->assertSee('Attendance')
            ->assertSee('Membership');
    }

    private function d4eNoticeFixture(): array
    {
        $this->enableMemberAchievements();

        $f = $this->memberFamily();

        $application = $this->achievementExam(
            $f,
            'passed',
            true
        );

        $notice = DB::table('academy_notifications')
            ->insertGetId([
                'organization_id' => $this->org(),
                'user_id' => $f['parent']->id,
                'module' => 'grading',
                'event_type' => 'grading_result',
                'event_key' => 'grading:'.$application.':grading_result',
                'title' => 'Private D4E Notification',
                'message' => 'Private D4E Content',
                'read_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        return [$f, $notice];
    }

    public function test_d4e_parent_unread_count(): void
    {
        [$f] = $this->d4eNoticeFixture();

        $response = $this->achievementPage($f)
            ->assertSee('data-member-notifications', false);

        $this->assertSame(
            1,
            $response->viewData('memberDashboard')['member_notices']['grading']
        );
    }

    public function test_d4e_read_notification_is_excluded(): void
    {
        [$f, $notice] = $this->d4eNoticeFixture();

        DB::table('academy_notifications')
            ->where('id', $notice)
            ->update(['read_at' => now()]);

        $data = $this->achievementPage($f)
            ->viewData('memberDashboard');

        $this->assertSame(0, $data['member_notices']['grading']);
    }

    public function test_d4e_other_child_has_no_unread_notice(): void
    {
        [$f] = $this->d4eNoticeFixture();

        $other = $this->secondMemberChild($f);

        $this->equipmentActor($f['parent'], 'parent');

        $data = $this->get('/member?child='.$other->id)
            ->assertOk()
            ->viewData('memberDashboard');

        $this->assertSame(0, $data['member_notices']['grading']);
    }

    public function test_d4e_other_recipient_is_excluded(): void
    {
        [$f, $notice] = $this->d4eNoticeFixture();

        $other = User::factory()->create();

        DB::table('academy_notifications')
            ->where('id', $notice)
            ->update(['user_id' => $other->id]);

        $data = $this->achievementPage($f)
            ->viewData('memberDashboard');

        $this->assertSame(0, $data['member_notices']['grading']);
    }

    public function test_d4e_unrelated_event_key_is_excluded(): void
    {
        [$f, $notice] = $this->d4eNoticeFixture();

        DB::table('academy_notifications')
            ->where('id', $notice)
            ->update([
                'event_key' => 'grading:99999999:grading_result',
            ]);

        $data = $this->achievementPage($f)
            ->viewData('memberDashboard');

        $this->assertSame(0, $data['member_notices']['grading']);
    }

    public function test_d4e_notification_content_is_not_exposed(): void
    {
        [$f] = $this->d4eNoticeFixture();

        $this->achievementPage($f)
            ->assertDontSee('Private D4E Notification')
            ->assertDontSee('Private D4E Content');
    }

    public function test_d4e_viewing_dashboard_does_not_mark_read(): void
    {
        [$f, $notice] = $this->d4eNoticeFixture();

        $this->achievementPage($f);

        $this->assertDatabaseHas('academy_notifications', [
            'id' => $notice,
            'read_at' => null,
        ]);
    }

    public function test_d4e_grading_feature_lock(): void
    {
        [$f] = $this->d4eNoticeFixture();

        config(['grading.parent_enabled' => false]);

        $data = $this->achievementPage($f)
            ->viewData('memberDashboard');

        $this->assertArrayNotHasKey(
            'grading',
            $data['member_notices']
        );
    }

    public function test_d4e_competition_feature_lock(): void
    {
        [$f] = $this->d4eNoticeFixture();

        config(['competitions.registration_enabled' => false]);

        $data = $this->achievementPage($f)
            ->viewData('memberDashboard');

        $this->assertArrayNotHasKey(
            'competitions',
            $data['member_notices']
        );
    }

    public function test_d4e_student_has_no_parent_notifications(): void
    {
        [$f] = $this->d4eNoticeFixture();

        $user = $this->loginAs('student');

        DB::table('students')
            ->where('id', $f['student_id'])
            ->update(['user_id' => $user->id]);

        $response = $this->get('/member')
            ->assertOk()
            ->assertDontSee('data-member-notifications', false);

        $this->assertSame(
            [],
            $response->viewData('memberDashboard')['member_notices']
        );
    }

    public function test_d4e_revoked_guardian_loses_access(): void
    {
        [$f] = $this->d4eNoticeFixture();

        DB::table('guardian_student')
            ->where('guardian_id', $f['guardian'])
            ->update(['portal_access_enabled' => false]);

        $this->equipmentActor($f['parent'], 'parent');

        $this->get('/member?child='.$f['student_id'])
            ->assertNotFound();
    }

    public function test_d4e_existing_notification_routes(): void
    {
        [$f] = $this->d4eNoticeFixture();

        $this->achievementPage($f)
            ->assertSee(route('academy.grading.parent'), false)
            ->assertSee(
                route('academy.competitions.payments.index'),
                false
            );
    }

    public function test_d4f_parent_mobile_navigation(): void
    {
        $f = $this->memberFamily();

        $response = $this->achievementPage($f);

        $tabs = $this->d4fNavigationTabs($response);

        $this->assertSame('#member-home', $tabs['home']);
        $this->assertSame('#member-services', $tabs['services']);
        $this->assertSame('#member-account', $tabs['account']);
    }

    public function test_d4f_parent_store_navigation(): void
    {
        $f = $this->memberFamily();

        $tabs = $this->d4fNavigationTabs(
            $this->achievementPage($f)
        );

        $this->assertSame(
            route('academy.equipment.store'),
            $tabs['store']
        );
    }

    public function test_d4f_store_feature_lock(): void
    {
        $f = $this->memberFamily();

        $before = $this->d4fNavigationTabs(
            $this->achievementPage($f)
        );

        $this->assertArrayHasKey('store', $before);

        config(['equipment.store_enabled' => false]);

        $after = $this->d4fNavigationTabs(
            $this->achievementPage($f)
        );

        $this->assertArrayNotHasKey('store', $after);
    }

    public function test_d4f_preorder_feature_lock(): void
    {
        $f = $this->memberFamily();

        config(['equipment.preorders_enabled' => false]);

        $tabs = $this->d4fNavigationTabs(
            $this->achievementPage($f)
        );

        $this->assertArrayNotHasKey('store', $tabs);
    }

    public function test_d4f_parent_navigation_targets(): void
    {
        $f = $this->memberFamily();

        $this->achievementPage($f)
            ->assertSee('id="member-home"', false)
            ->assertSee('id="member-services"', false)
            ->assertSee('id="member-account"', false)
            ->assertSee('href="#member-services"', false)
            ->assertSee('href="#member-account"', false);
    }

    public function test_d4f_student_navigation_privacy(): void
    {
        $student = $this->makeStudent();

        $user = $this->loginAs('student');

        $student->forceFill([
            'user_id' => $user->id,
        ])->saveOrFail();

        $tabs = $this->d4fNavigationTabs(
            $this->get('/member')->assertOk()
        );

        $this->assertSame('#my-children', $tabs['profile']);
        $this->assertSame('#member-account', $tabs['account']);

        $this->assertArrayNotHasKey('store', $tabs);
        $this->assertArrayNotHasKey('payments', $tabs);
        $this->assertArrayNotHasKey('services', $tabs);
    }

    public function test_d4f_student_progress_navigation(): void
    {
        $this->enableMemberAchievements();

        $student = $this->makeStudent();

        $user = $this->loginAs('student');

        $student->forceFill([
            'user_id' => $user->id,
        ])->saveOrFail();

        $response = $this->get('/member')->assertOk();

        $data = $response->viewData('memberDashboard');

        $this->assertTrue(
            $data['achievements']['grading_enabled']
            || $data['achievements']['competitions_enabled']
        );

        $tabs = $this->d4fNavigationTabs($response);

        $this->assertArrayHasKey('progress', $tabs);

        $this->assertContains(
            $tabs['progress'],
            ['#my-progress', '#my-achievements']
        );
    }

    public function test_d4f_student_progress_feature_lock(): void
    {
        $this->enableMemberAchievements();

        $student = $this->makeStudent();

        $user = $this->loginAs('student');

        $student->forceFill([
            'user_id' => $user->id,
        ])->saveOrFail();

        $enabled = $this->d4fNavigationTabs(
            $this->get('/member')->assertOk()
        );

        $this->assertArrayHasKey('progress', $enabled);

        config([
            'grading.parent_enabled' => false,
            'grading.workflow_enabled' => false,
            'competitions.registration_enabled' => false,
            'competitions.results_enabled' => false,
        ]);

        $response = $this->get('/member')->assertOk();

        $data = $response->viewData('memberDashboard');

        $this->assertFalse(
            $data['achievements']['grading_enabled']
        );

        $this->assertFalse(
            $data['achievements']['competitions_enabled']
        );

        $disabled = $this->d4fNavigationTabs($response);

        $this->assertArrayNotHasKey('progress', $disabled);

        $this->assertArrayHasKey('home', $disabled);
        $this->assertArrayHasKey('profile', $disabled);
        $this->assertArrayHasKey('account', $disabled);
    }

    public function test_d4f_guest_cannot_open_member_navigation(): void
    {
        auth()->logout();

        $this->get('/member')
            ->assertRedirect()
            ->assertDontSee('data-ui="member-mobile-navigation"', false);
    }

    public function test_d4f_language_and_safe_area(): void
    {
        $f = $this->memberFamily();

        $this->achievementPage($f)
            ->assertSee('data-zh="首页"', false)
            ->assertSee('data-zh="账户"', false)
            ->assertSee('safe-area-inset-bottom', false)
            ->assertSee('Member navigation');
    }

    public function test_d4f_existing_account_actions_preserved(): void
    {
        $f = $this->memberFamily();

        $this->achievementPage($f)
            ->assertSee(route('logout'), false)
            ->assertSee(route('account.role.select'), false)
            ->assertSee('Switch role')
            ->assertSee('Sign out');
    }

    public function test_d4f_existing_notifications_preserved(): void
    {
        [$f] = $this->d4eNoticeFixture();

        $response = $this->achievementPage($f)
            ->assertSee('data-member-notifications', false)
            ->assertSee('data-ui="member-mobile-navigation"', false);

        $this->assertSame(
            1,
            $response->viewData('memberDashboard')['member_notices']['grading']
        );
    }

    public function test_d4f_existing_child_selection_preserved(): void
    {
        $f = $this->memberFamily();

        $other = $this->secondMemberChild($f);

        $this->equipmentActor($f['parent'], 'parent');

        $response = $this->get('/member?child='.$other->id)
            ->assertOk()
            ->assertSee('data-ui="member-mobile-navigation"', false);

        $this->assertSame(
            $other->id,
            $response->viewData('memberDashboard')['selected']['id']
        );
    }

    private function d4fNavigationTabs($response): array
    {
        $html = $response->getContent();

        $this->assertIsString($html);

        $document = new \DOMDocument;

        $previous = libxml_use_internal_errors(true);

        try {
            $loaded = $document->loadHTML(
                '<?xml encoding="UTF-8">'.$html,
                LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
            );

            $this->assertTrue($loaded);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $xpath = new \DOMXPath($document);

        $navigation = $xpath->query(
            '//nav[@data-ui="member-mobile-navigation"]'
        );

        $this->assertSame(1, $navigation->length);

        $links = $xpath->query(
            '//nav[@data-ui="member-mobile-navigation"]//a[@data-member-tab]'
        );

        $tabs = [];

        foreach ($links as $link) {
            $key = $link->getAttribute('data-member-tab');
            $url = $link->getAttribute('href');

            $this->assertNotSame('', $key);
            $this->assertNotSame('', $url);
            $this->assertArrayNotHasKey($key, $tabs);

            if (str_starts_with($url, '#')) {
                $target = substr($url, 1);

                $this->assertMatchesRegularExpression(
                    '/^[a-z0-9-]+$/',
                    $target
                );

                $this->assertSame(
                    1,
                    $xpath->query(
                        '//*[@id="'.$target.'"]'
                    )->length,
                    'Missing or duplicated navigation target: '.$target
                );
            }

            $tabs[$key] = $url;
        }

        $this->assertNotEmpty($tabs);

        return $tabs;
    }
}
