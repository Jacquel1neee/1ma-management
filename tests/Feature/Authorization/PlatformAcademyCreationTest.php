<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use App\Services\PlatformAcademyCreation;
use App\Services\PlatformContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class PlatformAcademyCreationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function service(): PlatformAcademyCreation
    {
        return app(PlatformAcademyCreation::class);
    }

    private function payload(): array
    {
        return [
            'name' => 'Example Martial Arts Academy',
            'slug' => 'example-martial-arts',
            'student_code_prefix' => 'XMA99',
            'owner_email' => 'owner@example.test',
        ];
    }

    private function fixture(): array
    {
        $user = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
            'password' => Hash::make('PlatformTest123!'),
        ]);

        $user->assignRole('developer');

        config([
            'platform.monitoring_enabled' => true,
            'provisioning.enabled' => true,
            'provisioning.authorized_user_ids' => [
                (int) $user->id,
            ],
        ]);

        $session = new Store(
            'platform-provisioning-test',
            new ArraySessionHandler(120)
        );

        $session->start();

        app(PlatformContext::class)->enter(
            $user,
            $session,
            'PlatformTest123!'
        );

        $request = app('request');

        $request->setLaravelSession($session);

        $request->setUserResolver(
            fn () => $user
        );

        $request->attributes->set('platform_active', true);

        return [$user, $request];
    }

    private function createAcademy(
        Request $request,
        array $changes = []
    ): array {
        return $this->service()->create(
            $request,
            array_replace($this->payload(), $changes),
            'PlatformTest123!'
        );
    }

    private function creationDenied(
        Request $request,
        int $status = 403
    ): void {
        $count = DB::table('organizations')->count();

        try {
            $this->createAcademy($request);

            $this->fail('Expected authorization denial.');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(
                $status,
                $e->getStatusCode()
            );
        }

        $this->assertSame(
            $count,
            DB::table('organizations')->count()
        );
    }

    public function test_authorized_developer_creates_academy(): void
    {
        [$actor, $request] = $this->fixture();

        $result = $this->createAcademy($request);

        $this->assertDatabaseHas('organizations', [
            'id' => $result['organization_id'],
            'name' => 'Example Martial Arts Academy',
            'slug' => 'example-martial-arts',
            'student_code_prefix' => 'XMA99',
            'is_active' => false,
        ]);

        $this->assertDatabaseHas('platform_academy_setups', [
            'organization_id' => $result['organization_id'],
            'created_by' => $actor->id,
            'status' => 'pending_owner',
        ]);
    }

    public function test_new_academy_is_inactive(): void
    {
        [, $request] = $this->fixture();

        $result = $this->createAcademy($request);

        $this->assertFalse(
            (bool) DB::table('organizations')
                ->where('id', $result['organization_id'])
                ->value('is_active')
        );

        $this->assertSame(
            'pending_owner',
            $result['status']
        );
    }

    public function test_new_academy_has_unique_uuid(): void
    {
        [, $request] = $this->fixture();

        $first = $this->createAcademy($request);

        $second = $this->createAcademy($request, [
            'name' => 'Second Academy',
            'slug' => 'second-academy',
            'student_code_prefix' => 'XT99',
        ]);

        $this->assertNotSame(
            $first['uuid'],
            $second['uuid']
        );

        $this->assertNotSame(
            $first['setup_uuid'],
            $second['setup_uuid']
        );

        $this->assertNotSame(
            $first['organization_id'],
            $second['organization_id']
        );
    }

    public function test_student_prefix_is_registered(): void
    {
        [, $request] = $this->fixture();

        $result = $this->createAcademy($request);

        $this->assertDatabaseHas('student_prefix_registry', [
            'organization_id' => $result['organization_id'],
            'prefix' => 'XMA99',
        ]);
    }

    public function test_developer_does_not_become_member(): void
    {
        [$actor, $request] = $this->fixture();

        $result = $this->createAcademy($request);

        $this->assertDatabaseMissing('organization_memberships', [
            'organization_id' => $result['organization_id'],
            'user_id' => $actor->id,
        ]);
    }

    public function test_no_automatic_owner_or_staff(): void
    {
        [, $request] = $this->fixture();

        $result = $this->createAcademy($request);

        $this->assertSame(
            0,
            DB::table('organization_memberships')
                ->where(
                    'organization_id',
                    $result['organization_id']
                )
                ->count()
        );
    }

    public function test_owner_email_is_encrypted(): void
    {
        [, $request] = $this->fixture();

        $result = $this->createAcademy($request);

        $encrypted = DB::table('platform_academy_setups')
            ->where('organization_id', $result['organization_id'])
            ->value('owner_email_encrypted');

        $this->assertNotSame(
            'owner@example.test',
            $encrypted
        );

        $this->assertSame(
            'owner@example.test',
            Crypt::decryptString(
                $encrypted
            )
        );
    }

    public function test_creation_response_hides_private_email(): void
    {
        [, $request] = $this->fixture();

        $result = $this->createAcademy($request);

        $this->assertArrayNotHasKey(
            'owner_email',
            $result
        );

        $this->assertStringNotContainsString(
            'owner@example.test',
            json_encode($result)
        );

        $this->assertArrayNotHasKey(
            'password',
            $result
        );
    }

    public function test_new_academy_uses_malaysia_defaults(): void
    {
        [, $request] = $this->fixture();

        $result = $this->createAcademy($request);

        $this->assertDatabaseHas('organizations', [
            'id' => $result['organization_id'],
            'timezone' => 'Asia/Kuala_Lumpur',
            'currency' => 'MYR',
            'locale' => 'en',
        ]);
    }

    public function test_creation_does_not_create_owner_account(): void
    {
        [, $request] = $this->fixture();

        $before = DB::table('users')->count();

        $this->createAcademy($request);

        $this->assertSame(
            $before,
            DB::table('users')->count()
        );
    }

    public function test_developer_cannot_assign_self_as_owner(): void
    {
        [$actor, $request] = $this->fixture();

        $this->expectException(ValidationException::class);

        $this->createAcademy($request, [
            'owner_email' => $actor->email,
        ]);
    }

    public function test_incorrect_password_is_rejected(): void
    {
        [, $request] = $this->fixture();

        $before = DB::table('organizations')->count();

        try {
            $this->service()->create(
                $request,
                $this->payload(),
                'WrongPassword123!'
            );

            $this->fail('Expected password denial.');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->assertSame(
            $before,
            DB::table('organizations')->count()
        );
    }

    public function test_duplicate_slug_is_rejected(): void
    {
        [, $request] = $this->fixture();

        $this->createAcademy($request);

        $this->expectException(ValidationException::class);

        $this->createAcademy($request, [
            'student_code_prefix' => 'XX77',
        ]);
    }

    public function test_duplicate_prefix_is_rejected(): void
    {
        [, $request] = $this->fixture();

        $this->createAcademy($request);

        $this->expectException(ValidationException::class);

        $this->createAcademy($request, [
            'slug' => 'different-academy',
        ]);
    }

    public function test_business_configuration_injection_is_blocked(): void
    {
        [, $request] = $this->fixture();

        $this->expectException(ValidationException::class);

        $this->createAcademy($request, [
            'is_active' => true,
            'monthly_fee_minor' => 50000,
        ]);
    }

    public function test_provisioning_feature_lock(): void
    {
        [, $request] = $this->fixture();

        config(['provisioning.enabled' => false]);

        $this->creationDenied($request, 404);
    }

    public function test_unauthorized_developer_is_rejected(): void
    {
        [, $request] = $this->fixture();

        config(['provisioning.authorized_user_ids' => []]);

        $this->creationDenied($request);
    }

    public function test_revoked_developer_cannot_create(): void
    {
        [$actor, $request] = $this->fixture();

        $actor->removeRole('developer');

        $this->creationDenied($request);
    }

    public function test_inactive_developer_cannot_create(): void
    {
        [$actor, $request] = $this->fixture();

        DB::table('users')
            ->where('id', $actor->id)
            ->update(['is_active' => false]);

        $this->creationDenied($request);
    }

    public function test_academy_session_is_rejected(): void
    {
        [, $request] = $this->fixture();

        $request->session()->put(
            config('organization.session_key'),
            ['organization_id' => 1]
        );

        $this->creationDenied($request);
    }

    public function test_existing_academy_is_unchanged(): void
    {
        [, $request] = $this->fixture();

        $original = DB::table('organizations')
            ->orderBy('id')
            ->first();

        $this->assertNotNull($original);

        $this->createAcademy($request);

        $current = DB::table('organizations')
            ->where('id', $original->id)
            ->first();

        $this->assertEquals($original, $current);
    }

    public function test_setup_failure_rolls_back_academy_and_prefix(): void
    {
        [, $request] = $this->fixture();

        $this->assertSame('sqlite', DB::getDriverName());

        $before = DB::table('organizations')->count();

        DB::unprepared(
            "CREATE TRIGGER platform_setup_failure
             BEFORE INSERT ON platform_academy_setups
             BEGIN
             SELECT RAISE(ABORT, 'Intentional setup failure');
             END"
        );

        try {
            $this->createAcademy($request);

            $this->fail('Expected setup failure.');
        } catch (QueryException $e) {
            $this->assertStringContainsString(
                'Intentional setup failure',
                $e->getMessage()
            );
        } finally {
            DB::unprepared(
                'DROP TRIGGER IF EXISTS platform_setup_failure'
            );
        }

        $this->assertSame(
            $before,
            DB::table('organizations')->count()
        );

        $this->assertDatabaseMissing(
            'student_prefix_registry',
            ['prefix' => 'XMA99']
        );

        $this->assertDatabaseMissing(
            'platform_academy_setups',
            ['status' => 'pending_owner']
        );
    }
}
