<?php

namespace Tests\Feature\Authorization;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\User;
use App\Services\OrganizationContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ManagementUiIntegrationTest extends TestCase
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

    public function test_owner_dashboard_has_live_payment_card(): void
    {
        $this->loginAs();

        $this->get('/admin')
            ->assertOk()
            ->assertSee('data-ui="pending-payments"', false)
            ->assertSee(route('academy.payments.index'), false)
            ->assertSee('Awaiting your review');
    }

    public function test_owner_pending_count_starts_at_zero(): void
    {
        $this->loginAs();

        $this->get('/admin')
            ->assertOk()
            ->assertViewHas('dashboardMetrics', fn ($metrics) => $metrics['pending_payments'] === 0
            );
    }

    public function test_admin_cannot_see_owner_payment_count(): void
    {
        $this->loginAs('admin');

        $this->get('/admin')
            ->assertOk()
            ->assertDontSee('data-ui="pending-payments"', false)
            ->assertViewHas('dashboardMetrics', fn ($metrics) => $metrics['pending_payments'] === null
            );
    }

    public function test_coach_cannot_see_owner_payment_count(): void
    {
        $this->loginAs('coach');

        $this->get('/admin')
            ->assertOk()
            ->assertDontSee('data-ui="pending-payments"', false);
    }

    public function test_dashboard_renders_notification_inbox(): void
    {
        $this->loginAs();

        $this->get('/admin')
            ->assertOk()
            ->assertSee('data-ui="notification-inbox"', false)
            ->assertSee(route('academy.notifications.index'), false);
    }

    private function createUiNotification(
        int $organizationId,
        int $userId,
        string $title,
        bool $read = false
    ): void {
        DB::table('academy_notifications')
            ->insert([
                'organization_id' => $organizationId,
                'user_id' => $userId,
                'module' => 'payment',
                'event_type' => 'ui_test',
                'event_key' => (string) Str::uuid(),
                'title' => $title,
                'message' => 'Private notification body',
                'read_at' => $read ? now() : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
    }

    public function test_dashboard_displays_own_notification(): void
    {
        $user = $this->loginAs();

        $this->createUiNotification(
            $this->academy->id,
            $user->id,
            'Equipment enquiry received'
        );

        $this->get('/admin')
            ->assertOk()
            ->assertSee('Equipment enquiry received')
            ->assertDontSee('Private notification body')
            ->assertViewHas('dashboardMetrics', fn ($metrics) => $metrics['notification_unread'] === 1
            );
    }

    public function test_other_user_notification_is_hidden(): void
    {
        $this->loginAs();

        $other = User::factory()->create();

        $this->createUiNotification(
            $this->academy->id,
            $other->id,
            'Confidential external recipient'
        );

        $this->get('/admin')
            ->assertOk()
            ->assertDontSee('Confidential external recipient');
    }

    public function test_other_academy_notification_is_hidden(): void
    {
        $user = $this->loginAs();

        $external = $this->externalAcademy();

        $this->createUiNotification(
            $external->id,
            $user->id,
            'External organization private record'
        );

        $this->get('/admin')
            ->assertOk()
            ->assertDontSee('External organization private record')
            ->assertViewHas('dashboardMetrics', fn ($metrics) => $metrics['notification_unread'] === 0
            );
    }

    public function test_read_notification_is_not_counted_as_unread(): void
    {
        $user = $this->loginAs();

        $this->createUiNotification(
            $this->academy->id,
            $user->id,
            'Already read notification',
            true
        );

        $this->get('/admin')
            ->assertOk()
            ->assertViewHas('dashboardMetrics', fn ($metrics) => $metrics['notification_unread'] === 0
            );
    }

    public function test_dashboard_escapes_notification_titles(): void
    {
        $user = $this->loginAs();

        $this->createUiNotification(
            $this->academy->id,
            $user->id,
            '<script>unsafeTitle()</script>'
        );

        $this->get('/admin')
            ->assertOk()
            ->assertDontSee('<script>unsafeTitle()</script>', false)
            ->assertSee('&lt;script&gt;unsafeTitle()', false);
    }

    public function test_settings_contains_grouped_navigation(): void
    {
        $this->loginAs();

        $this->get('/academy/settings')
            ->assertOk()
            ->assertSee('data-ui="academy-settings"', false)
            ->assertSee('href="#academy-profile"', false)
            ->assertSee('href="#academy-branding"', false)
            ->assertSee('href="#academy-logos"', false);
    }

    public function test_settings_retains_academy_banking(): void
    {
        $this->loginAs();

        $this->get('/academy/settings')
            ->assertOk()
            ->assertSee(route('bank.accounts.show', 'academy'), false)
            ->assertSee(route('bank.accounts.show', 'personal'), false);
    }

    public function test_settings_retains_ownership(): void
    {
        $this->loginAs();

        $this->get('/academy/settings')
            ->assertOk()
            ->assertSee(route('academy.ownership.show'), false);
    }

    public function test_settings_retains_original_form_actions(): void
    {
        $this->loginAs();

        $this->get('/academy/settings')
            ->assertOk()
            ->assertSee(route('academy.settings.profile'), false)
            ->assertSee(route('academy.settings.branding'), false)
            ->assertSee(route('academy.settings.logo', 'light'), false)
            ->assertSee(route('academy.settings.logo', 'dark'), false)
            ->assertSee('name="organization_id"', false)
            ->assertSee('name="_token"', false);
    }

    public function test_guest_cannot_access_management_dashboard(): void
    {
        $this->get('/admin')->assertRedirect();
    }

    public function test_settings_feature_lock_remains_enforced(): void
    {
        $this->loginAs();

        config(['organization.authorization_enabled' => false]);

        $this->get('/academy/settings')->assertNotFound();
    }
}
