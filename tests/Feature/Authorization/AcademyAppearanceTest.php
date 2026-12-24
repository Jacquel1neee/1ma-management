<?php

namespace Tests\Feature\Authorization;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationSetting;
use App\Models\OrganizationUserRole;
use App\Models\User;
use App\Services\AcademyAppearanceService;
use App\Services\OrganizationContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AcademyAppearanceTest extends TestCase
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

    private function appearance(): array
    {
        return app(
            AcademyAppearanceService::class
        )->resolve(app('request'));
    }

    private function setAppearance(
        Organization $organization,
        array $value
    ): void {
        $setting = new OrganizationSetting;

        $setting->forceFill([
            'organization_id' => $organization->id,
            'key' => 'branding_contact',
            'value' => $value,
        ])->saveOrFail();
    }

    public function test_legacy_academy_retains_brand_color(): void
    {
        $owner = User::factory()->create();

        $this->assign($owner, $this->academy, 'owner');
        $this->context($owner, $this->academy);

        $appearance = $this->appearance();

        $this->assertSame(
            '#df2029',
            $appearance['primary_color']
        );

        $this->assertSame(
            $this->academy->name,
            $appearance['name']
        );
    }

    public function test_external_academy_uses_neutral_defaults(): void
    {
        $owner = User::factory()->create();
        $external = $this->academy();

        $this->assign($owner, $external, 'owner');
        $this->context($owner, $external);

        $appearance = $this->appearance();

        $this->assertSame(
            '#334155',
            $appearance['primary_color']
        );

        $this->assertNull($appearance['tagline']);

        $this->assertSame(
            $external->name,
            $appearance['footer_name']
        );
    }

    public function test_valid_custom_colors_are_applied(): void
    {
        $owner = User::factory()->create();

        $this->assign($owner, $this->academy, 'owner');
        $this->context($owner, $this->academy);

        $this->setAppearance($this->academy, [
            'primary_color' => '#123ABC',
            'secondary_color' => '#654321',
        ]);

        $appearance = $this->appearance();

        $this->assertSame(
            '#123abc',
            $appearance['primary_color']
        );

        $this->assertSame(
            '#654321',
            $appearance['secondary_color']
        );

        $this->assertMatchesRegularExpression(
            '/\A#[0-9a-f]{6}\z/',
            $appearance['hover_color']
        );
    }

    public function test_invalid_persisted_colors_are_not_rendered(): void
    {
        $owner = User::factory()->create();

        $this->assign($owner, $this->academy, 'owner');
        $this->context($owner, $this->academy);

        $this->setAppearance($this->academy, [
            'primary_color' => 'red;display:none',
            'secondary_color' => ['invalid'],
        ]);

        $appearance = $this->appearance();

        $this->assertSame(
            '#df2029',
            $appearance['primary_color']
        );

        $this->assertSame(
            '#64748b',
            $appearance['secondary_color']
        );
    }

    public function test_academy_colors_do_not_cross_tenants(): void
    {
        $owner = User::factory()->create();
        $external = $this->academy();

        $this->assign($owner, $this->academy, 'owner');
        $this->assign($owner, $external, 'owner');

        $this->setAppearance($this->academy, [
            'primary_color' => '#ff0000',
        ]);

        $this->setAppearance($external, [
            'primary_color' => '#0000ff',
        ]);

        $this->context($owner, $this->academy);

        $this->assertSame(
            '#ff0000',
            $this->appearance()['primary_color']
        );

        $this->context($owner, $external);

        $this->assertSame(
            '#0000ff',
            $this->appearance()['primary_color']
        );
    }

    public function test_academy_locale_is_resolved(): void
    {
        $owner = User::factory()->create();

        $this->academy->forceFill([
            'locale' => 'zh',
        ])->saveOrFail();

        $this->assign($owner, $this->academy, 'owner');
        $this->context($owner, $this->academy);

        $this->assertSame(
            'zh',
            $this->appearance()['locale']
        );
    }

    public function test_disabled_flag_preserves_legacy_appearance(): void
    {
        $owner = User::factory()->create();

        $this->assign($owner, $this->academy, 'owner');
        $this->context($owner, $this->academy);

        config(['organization.authorization_enabled' => false]);

        $appearance = $this->appearance();

        $this->assertNull(
            $appearance['organization_id']
        );

        $this->assertSame(
            '1MA Digital',
            $appearance['name']
        );
    }

    public function test_platform_context_cannot_resolve_tenant_appearance(): void
    {
        $owner = User::factory()->create();

        $this->assign($owner, $this->academy, 'owner');
        $this->context($owner, $this->academy);

        app('request')->session()->put(
            config('platform.session_key'),
            ['user_id' => $owner->id]
        );

        $this->assertNull(
            $this->appearance()['organization_id']
        );
    }
}
