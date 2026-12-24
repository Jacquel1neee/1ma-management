<?php

namespace Tests\Feature\Authorization;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\User;
use App\Services\AcademyBrandingService;
use App\Services\AcademyLogoService;
use App\Services\AuditLogService;
use App\Services\OrganizationContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AcademyBrandingIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $academy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        config([
            'organization.authorization_enabled' => true,
            'organization.switching_enabled' => true,
            'organization.staff_routes_enabled' => false,
            'platform.monitoring_enabled' => false,
        ]);

        $this->academy = Organization::query()
            ->where('slug', config('organization.default_slug'))
            ->firstOrFail();
    }

    private function academy(): Organization
    {
        $organization = new Organization;

        $organization->forceFill([
            'name' => 'Test Academy',
            'slug' => 'academy-'.Str::lower(Str::random(12)),
            'student_code_prefix' => 'T'.Str::upper(Str::random(8)),
            'timezone' => 'Asia/Kuala_Lumpur',
            'currency' => 'MYR',
            'locale' => 'en',
            'is_active' => true,
        ])->saveOrFail();

        return $organization;
    }

    private function assign(
        User $user,
        Organization $organization,
        string $role,
        bool $active = true
    ): OrganizationMembership {
        $membership = OrganizationMembership::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $user->id)
            ->first() ?? new OrganizationMembership;

        $membership->forceFill([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'is_active' => $active,
        ])->saveOrFail();

        $assignment = new OrganizationUserRole;

        $assignment->forceFill([
            'membership_id' => $membership->id,
            'role_id' => Role::findByName($role, 'web')->id,
        ])->saveOrFail();

        return $membership;
    }

    private function context(
        User $user,
        Organization $organization,
        string $role = 'owner'
    ): void {
        $this->actingAs($user);

        $session = app('session.store');
        $session->flush();

        $session->put(OrganizationContext::SESSION_KEY, [
            'user_id' => $user->id,
            'organization_id' => $organization->id,
        ]);

        $session->put(config('active-role.session_key'), [
            'user_id' => $user->id,
            'role' => $role,
        ]);

        $request = Request::create('/ownership-test', 'GET');
        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => $user);
        $request->attributes->set(
            'organization_id',
            $organization->id
        );

        app()->instance('request', $request);
    }

    private function brandingOwner(): User
    {
        $owner = User::factory()->create();

        $this->assign($owner, $this->academy, 'owner');
        $this->context($owner, $this->academy);

        return $owner;
    }

    private function logoFile()
    {
        return UploadedFile::fake()
            ->image('logo.png', 128, 128);
    }

    private function uploadLogo(
        User $owner,
        string $variant = 'light',
        ?int $organizationId = null
    ): void {
        app(AcademyLogoService::class)->replace(
            $owner,
            $organizationId ?? $this->academy->id,
            $variant,
            $this->logoFile(),
            app('request')
        );
    }

    public function test_owner_can_upload_private_logo(): void
    {
        Storage::fake('local');

        $owner = $this->brandingOwner();

        $this->uploadLogo($owner);

        $path = $this->academy->fresh()->logo_light;

        $this->assertTrue(
            AcademyLogoService::validPath(
                $this->academy->id,
                $path
            )
        );

        Storage::disk('local')
            ->assertExists($path);

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->academy->id,
            'module' => 'academy_logo',
            'action' => 'updated',
        ]);
    }

    public function test_light_and_dark_logos_are_independent(): void
    {
        Storage::fake('local');

        $owner = $this->brandingOwner();

        $this->uploadLogo($owner, 'light');
        $this->uploadLogo($owner, 'dark');

        $organization = $this->academy->fresh();

        $this->assertNotNull($organization->logo_light);
        $this->assertNotNull($organization->logo_dark);

        $this->assertNotSame(
            $organization->logo_light,
            $organization->logo_dark
        );
    }

    public function test_logo_replacement_preserves_old_file(): void
    {
        Storage::fake('local');

        $owner = $this->brandingOwner();

        $this->uploadLogo($owner);

        $old = $this->academy->fresh()->logo_light;

        $this->uploadLogo($owner);

        $new = $this->academy->fresh()->logo_light;

        $this->assertNotSame($old, $new);

        Storage::disk('local')
            ->assertExists([$old, $new]);
    }

    public function test_logo_upload_rejects_stale_context(): void
    {
        Storage::fake('local');

        $owner = $this->brandingOwner();
        $external = $this->academy();

        $this->assign($owner, $external, 'owner');

        try {
            $this->uploadLogo($owner, 'light', $external->id);

            $this->fail('Cross-academy upload accepted.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->assertNull($external->fresh()->logo_light);
    }

    public function test_admin_cannot_upload_logo(): void
    {
        $before = $this->academy->fresh()->logo_light;

        Storage::fake('local');

        $admin = User::factory()->create();

        $this->assign($admin, $this->academy, 'admin');
        $this->context($admin, $this->academy, 'admin');

        try {
            $this->uploadLogo($admin);

            $this->fail('Admin uploaded a protected logo.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertSame(
            $before,
            $this->academy->fresh()->logo_light
        );

        $this->assertSame(
            [],
            Storage::disk('local')
                ->allFiles('academy-logos')
        );
    }

    public function test_svg_upload_is_rejected(): void
    {
        Storage::fake('local');

        $owner = $this->brandingOwner();

        $file = UploadedFile::fake()
            ->createWithContent(
                'logo.svg',
                '<svg xmlns="http://www.w3.org/2000/svg"></svg>'
            );

        $this->expectException(ValidationException::class);

        app(AcademyLogoService::class)->replace(
            $owner,
            $this->academy->id,
            'light',
            $file,
            app('request')
        );
    }

    public function test_logo_audit_failure_rolls_back_database(): void
    {
        $before = $this->academy->fresh()->logo_light;

        Storage::fake('local');

        $owner = $this->brandingOwner();

        $this->mock(
            AuditLogService::class,
            function ($mock) {
                $mock->shouldReceive('record')
                    ->once()
                    ->andThrow(
                        new \RuntimeException('Audit unavailable')
                    );
            }
        );

        try {
            $this->uploadLogo($owner);

            $this->fail('Audit failure ignored.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'Audit unavailable',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            $before,
            $this->academy->fresh()->logo_light
        );

        $this->assertSame(
            [],
            Storage::disk('local')
                ->allFiles('academy-logos')
        );
    }

    public function test_logo_paths_cannot_cross_academies(): void
    {
        $this->assertFalse(
            AcademyLogoService::validPath(
                1,
                'academy-logos/2/'.Str::uuid().'.png'
            )
        );

        $this->assertFalse(
            AcademyLogoService::validPath(
                1,
                'academy-logos/1/../../payment-proof.png'
            )
        );
    }

    public function test_runtime_branding_resolves_local_academy(): void
    {
        $this->brandingOwner();

        $organization = app(
            AcademyBrandingService::class
        )->organization(app('request'));

        $this->assertSame(
            $this->academy->id,
            $organization?->id
        );
    }

    public function test_disabled_flag_preserves_legacy_branding(): void
    {
        $this->brandingOwner();

        config(['organization.authorization_enabled' => false]);

        $this->assertNull(
            app(AcademyBrandingService::class)
                ->organization(app('request'))
        );
    }

    public function test_platform_context_has_no_academy_branding(): void
    {
        $owner = $this->brandingOwner();

        app('request')->session()->put(
            config('platform.session_key'),
            ['user_id' => $owner->id]
        );

        $this->assertNull(
            app(AcademyBrandingService::class)
                ->organization(app('request'))
        );
    }

    public function test_runtime_branding_rejects_forged_context(): void
    {
        $this->brandingOwner();

        $external = $this->academy();

        app('request')->attributes->set(
            'organization_id',
            $external->id
        );

        $this->assertNull(
            app(AcademyBrandingService::class)
                ->organization(app('request'))
        );
    }

    public function test_runtime_branding_rejects_external_logo_path(): void
    {
        $this->brandingOwner();

        $external = $this->academy();

        $this->academy->forceFill([
            'logo_light' => 'academy-logos/'
                .$external->id.'/'
                .Str::uuid().'.png',
        ])->saveOrFail();

        $this->assertNull(
            app(AcademyBrandingService::class)
                ->logoUrl(app('request'), 'light')
        );
    }
}
