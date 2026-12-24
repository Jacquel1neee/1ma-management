<?php

namespace Tests\Feature\Authorization;

use App\Http\Controllers\Auth\OrganizationSwitchController;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\User;
use App\Services\OrganizationContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AcademySettingsHttpTest extends TestCase
{
    use RefreshDatabase;

    private Organization $academy;

    protected function setUp(): void
    {
        parent::setUp();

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

    private function externalAcademy(): Organization
    {
        $academy = new Organization;

        $academy->forceFill([
            'name' => 'External Academy',
            'slug' => 'external-'.Str::lower(Str::random(8)),
            'student_code_prefix' => Str::upper(Str::random(8)),
            'timezone' => 'Asia/Kuala_Lumpur',
            'currency' => 'MYR',
            'locale' => 'en',
            'is_active' => true,
        ])->saveOrFail();

        return $academy;
    }

    public function test_disabled_settings_route_returns_404(): void
    {
        $this->loginAs();

        config([
            'organization.authorization_enabled' => false,
        ]);

        $this->get('/academy/settings')
            ->assertNotFound();
    }

    public function test_guest_cannot_read_settings(): void
    {
        $this->get('/academy/settings')
            ->assertRedirect(route('login'));
    }

    public function test_owner_can_open_settings_page(): void
    {
        $this->loginAs();

        $this->get('/academy/settings')
            ->assertOk()
            ->assertSee('Academy Settings')
            ->assertSee($this->academy->name);
    }

    public function test_owner_can_update_profile_over_http(): void
    {
        $this->loginAs();

        $this->post('/academy/settings/profile', [
            'organization_id' => $this->academy->id,
            'name' => 'Updated Academy',
            'locale' => 'zh',
        ])->assertRedirect(
            route('academy.settings.show')
        );

        $this->assertDatabaseHas('organizations', [
            'id' => $this->academy->id,
            'name' => 'Updated Academy',
            'locale' => 'zh',
        ]);
    }

    public function test_owner_can_update_branding_over_http(): void
    {
        $this->loginAs();

        $this->post('/academy/settings/branding', [
            'organization_id' => $this->academy->id,
            'tagline' => 'One Team',
            'primary_color' => '#df2029',
        ])->assertRedirect(
            route('academy.settings.show')
        );

        $this->assertDatabaseHas('organization_settings', [
            'organization_id' => $this->academy->id,
            'key' => 'branding_contact',
        ]);
    }

    public function test_admin_cannot_open_owner_settings(): void
    {
        $this->loginAs('admin');

        $this->get('/academy/settings')
            ->assertForbidden();
    }

    public function test_admin_cannot_update_profile(): void
    {
        $this->loginAs('admin');

        $before = $this->academy->name;

        $this->post('/academy/settings/profile', [
            'organization_id' => $this->academy->id,
            'name' => 'Unauthorized change',
            'locale' => 'en',
        ])->assertForbidden();

        $this->assertSame(
            $before,
            $this->academy->fresh()->name
        );
    }

    public function test_stale_academy_update_is_rejected(): void
    {
        $owner = $this->loginAs();

        $external = $this->externalAcademy();

        $this->assign($owner, $external, 'owner');

        $this->post('/academy/settings/profile', [
            'organization_id' => $external->id,
            'name' => 'Wrong Academy',
            'locale' => 'en',
        ])->assertStatus(409);

        $this->assertSame(
            'External Academy',
            $external->fresh()->name
        );
    }

    public function test_protected_profile_fields_are_rejected(): void
    {
        $this->loginAs();

        $this->postJson('/academy/settings/profile', [
            'organization_id' => $this->academy->id,
            'name' => 'Protected field test',
            'locale' => 'en',
            'student_code_prefix' => 'OTHER',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('profile');
    }

    public function test_owner_can_upload_and_read_private_logo(): void
    {
        Storage::fake('local');

        $this->loginAs();

        $this->post('/academy/settings/logo/light', [
            'organization_id' => $this->academy->id,
            'logo' => UploadedFile::fake()
                ->image('logo.png', 128, 128),
        ])->assertRedirect(
            route('academy.settings.show')
        );

        $path = $this->academy->fresh()->logo_light;

        Storage::disk('local')->assertExists($path);

        $this->get(
            '/academy/branding/'.$this->academy->id.'/light'
        )->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_cross_academy_logo_read_is_rejected(): void
    {
        Storage::fake('local');

        $this->loginAs();

        $external = $this->externalAcademy();

        $path = 'academy-logos/'.$external->id.'/'
            .Str::uuid().'.png';

        Storage::disk('local')->put($path, 'test');

        $external->forceFill([
            'logo_light' => $path,
        ])->saveOrFail();

        $this->get(
            '/academy/branding/'.$external->id.'/light'
        )->assertNotFound();
    }

    public function test_owner_can_remove_logo(): void
    {
        Storage::fake('local');

        $this->loginAs();

        $this->delete('/academy/settings/logo/light', [
            'organization_id' => $this->academy->id,
        ])->assertRedirect(
            route('academy.settings.show')
        );

        $this->assertNull(
            $this->academy->fresh()->logo_light
        );

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->academy->id,
            'module' => 'academy_logo',
            'action' => 'updated',
        ]);
    }

    public function test_admin_cannot_remove_logo(): void
    {
        $this->loginAs('admin');

        $before = $this->academy->fresh()->logo_light;

        $this->delete('/academy/settings/logo/light', [
            'organization_id' => $this->academy->id,
        ])->assertForbidden();

        $this->assertSame(
            $before,
            $this->academy->fresh()->logo_light
        );
    }

    public function test_removed_logo_file_is_retained_safely(): void
    {
        Storage::fake('local');

        $this->loginAs();

        $this->post('/academy/settings/logo/light', [
            'organization_id' => $this->academy->id,
            'logo' => UploadedFile::fake()
                ->image('logo.png', 128, 128),
        ])->assertRedirect(
            route('academy.settings.show')
        );

        $path = $this->academy->fresh()->logo_light;

        $this->delete('/academy/settings/logo/light', [
            'organization_id' => $this->academy->id,
        ])->assertRedirect(
            route('academy.settings.show')
        );

        Storage::disk('local')->assertExists($path);

        $this->get(
            '/academy/branding/'.$this->academy->id.'/light'
        )->assertNotFound();
    }

    public function test_settings_uses_management_layout(): void
    {
        $this->loginAs();

        $this->get('/academy/settings')
            ->assertOk()
            ->assertSee('management-shell', false)
            ->assertSee('management-footer', false);
    }

    public function test_settings_renders_validated_brand_color(): void
    {
        $this->loginAs();

        $this->post('/academy/settings/branding', [
            'organization_id' => $this->academy->id,
            'primary_color' => '#123456',
        ])->assertRedirect(route('academy.settings.show'));

        $this->get('/academy/settings')
            ->assertOk()
            ->assertSee('--brand: #123456', false);
    }

    public function test_settings_renders_academy_document_language(): void
    {
        $this->loginAs();

        $this->post('/academy/settings/profile', [
            'organization_id' => $this->academy->id,
            'name' => $this->academy->name,
            'locale' => 'zh',
        ])->assertRedirect(route('academy.settings.show'));

        $this->get('/academy/settings')
            ->assertOk()
            ->assertSee('lang="zh-CN"', false);
    }

    private function switchRouteName(): string
    {
        foreach (
            Route::getRoutes() as $route
        ) {
            if (
                $route->getActionName()
                    === OrganizationSwitchController::class.'@store'
                && in_array('POST', $route->methods(), true)
                && $route->getName()
            ) {
                return $route->getName();
            }
        }

        $this->fail('Existing named organization switch route missing.');
    }

    public function test_switcher_hidden_when_switching_disabled(): void
    {
        $owner = $this->loginAs();
        $external = $this->externalAcademy();

        $this->assign($owner, $external, 'owner');

        $this->get('/academy/settings')
            ->assertOk()
            ->assertDontSee('id="management-academy-switch"', false);
    }

    public function test_switcher_lists_only_accessible_academies(): void
    {
        $owner = $this->loginAs();

        config(['organization.switching_enabled' => true]);

        $external = $this->externalAcademy();

        $external->forceFill([
            'name' => 'Accessible Second Academy',
        ])->saveOrFail();

        $unrelated = $this->externalAcademy();

        $unrelated->forceFill([
            'name' => 'Unrelated Private Academy',
        ])->saveOrFail();

        $this->assign($owner, $external, 'owner');

        $this->get('/academy/settings')
            ->assertOk()
            ->assertSee('id="management-academy-switch"', false)
            ->assertSee('Accessible Second Academy')
            ->assertDontSee('Unrelated Private Academy');
    }

    public function test_switch_to_another_academy_over_http(): void
    {
        $owner = $this->loginAs();

        config(['organization.switching_enabled' => true]);

        $external = $this->externalAcademy();

        $this->assign($owner, $external, 'owner');

        $this->post(route($this->switchRouteName()), [
            'organization_id' => $external->id,
        ])->assertRedirect('/dashboard')
            ->assertSessionHas(
                OrganizationContext::SESSION_KEY.'.organization_id',
                $external->id
            )
            ->assertSessionMissing(
                config('active-role.session_key')
            );

        $this->get('/academy/settings')
            ->assertOk()
            ->assertSee($external->name);
    }

    public function test_unrelated_academy_switch_is_denied(): void
    {
        $this->loginAs();

        config(['organization.switching_enabled' => true]);

        $external = $this->externalAcademy();

        $this->post(route($this->switchRouteName()), [
            'organization_id' => $external->id,
        ])->assertForbidden()
            ->assertSessionHas(
                OrganizationContext::SESSION_KEY.'.organization_id',
                $this->academy->id
            );
    }
}
