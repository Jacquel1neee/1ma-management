<?php

namespace Tests\Feature\Authorization;

use App\Models\AcademyDeveloperGrant;
use App\Models\AcademyInvitation;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\User;
use App\Services\AcademyDeveloperGrantService;
use App\Services\AuditLogService;
use App\Services\OrganizationContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AcademyDelegationHttpTest extends TestCase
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

    private function targetAccount(): User
    {
        return User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);
    }

    private function createInvitation(
        User $target,
        string $role = 'owner'
    ): AcademyInvitation {
        $this->post(route('academy.ownership.invite'), [
            'organization_id' => $this->academy->id,
            'target_user_id' => $target->id,
            'role' => $role,
            'password' => 'password',
        ])->assertRedirect()
            ->assertSessionHasNoErrors();

        return AcademyInvitation::query()
            ->where('target_user_id', $target->id)
            ->latest('id')
            ->firstOrFail();
    }

    private function loginTarget(User $target): void
    {
        $this->flushSession();
        $this->actingAs($target);
    }

    public function test_owner_can_open_ownership_page(): void
    {
        $this->loginAs();

        $this->get(route('academy.ownership.show'))
            ->assertOk()
            ->assertSee('Academy Ownership');
    }

    public function test_admin_cannot_manage_ownership(): void
    {
        $this->loginAs('admin');

        $this->get(route('academy.ownership.show'))
            ->assertForbidden();
    }

    public function test_disabled_feature_denies_ownership_page(): void
    {
        $this->loginAs();

        config(['organization.authorization_enabled' => false]);

        $this->get(route('academy.ownership.show'))
            ->assertNotFound();
    }

    public function test_owner_invitation_does_not_assign_role_before_acceptance(): void
    {
        $this->loginAs();

        $target = $this->targetAccount();

        $invitation = $this->createInvitation($target);

        $this->assertTrue($invitation->isPending());

        $this->assertDatabaseMissing(
            'organization_memberships',
            [
                'organization_id' => $this->academy->id,
                'user_id' => $target->id,
            ]
        );
    }

    public function test_invited_account_can_accept_owner_role(): void
    {
        $this->loginAs();

        $target = $this->targetAccount();

        $invitation = $this->createInvitation($target);

        $this->loginTarget($target);

        $this->post(
            route('academy.invitations.accept', $invitation->id),
            ['password' => 'password']
        )->assertRedirect('/dashboard');

        $this->assertNotNull(
            $invitation->fresh()->accepted_at
        );

        $membership = OrganizationMembership::query()
            ->where('organization_id', $this->academy->id)
            ->where('user_id', $target->id)
            ->firstOrFail();

        $this->assertTrue(
            $membership->assignedRoles()
                ->whereHas('role', fn ($query) => $query
                    ->where('name', 'owner'))
                ->exists()
        );

        $this->assertFalse($target->fresh()->hasRole('owner'));
    }

    public function test_coach_invitation_can_be_accepted(): void
    {
        $this->loginAs();

        $target = $this->targetAccount();

        $invitation = $this->createInvitation($target, 'coach');

        $this->loginTarget($target);

        $this->post(
            route('academy.invitations.accept', $invitation->id),
            ['password' => 'password']
        )->assertRedirect('/dashboard');

        $this->assertNotNull(
            $invitation->fresh()->accepted_at
        );
    }

    public function test_unrelated_account_cannot_accept_invitation(): void
    {
        $this->loginAs();

        $invitation = $this->createInvitation(
            $this->targetAccount()
        );

        $this->loginTarget($this->targetAccount());

        $this->post(
            route('academy.invitations.accept', $invitation->id),
            ['password' => 'password']
        )->assertNotFound();

        $this->assertNull(
            $invitation->fresh()->accepted_at
        );
    }

    public function test_expired_invitation_cannot_be_accepted(): void
    {
        $this->loginAs();

        $target = $this->targetAccount();

        $invitation = $this->createInvitation($target);

        $invitation->forceFill([
            'expires_at' => now()->subSecond(),
        ])->saveOrFail();

        $this->loginTarget($target);

        $this->post(
            route('academy.invitations.accept', $invitation->id),
            ['password' => 'password']
        )->assertStatus(409);
    }

    public function test_revoked_invitation_cannot_be_accepted(): void
    {
        $this->loginAs();

        $target = $this->targetAccount();

        $invitation = $this->createInvitation($target);

        $this->post(
            route('academy.invitations.revoke', $invitation->id),
            [
                'organization_id' => $this->academy->id,
                'password' => 'password',
            ]
        )->assertRedirect();

        $this->assertNotNull(
            $invitation->fresh()->revoked_at
        );

        $this->loginTarget($target);

        $this->post(
            route('academy.invitations.accept', $invitation->id),
            ['password' => 'password']
        )->assertStatus(409);
    }

    public function test_duplicate_pending_invitation_is_rejected(): void
    {
        $this->loginAs();

        $target = $this->targetAccount();

        $this->createInvitation($target);

        $this->post(route('academy.ownership.invite'), [
            'organization_id' => $this->academy->id,
            'target_user_id' => $target->id,
            'role' => 'owner',
            'password' => 'password',
        ])->assertStatus(409);
    }

    public function test_wrong_password_prevents_invitation(): void
    {
        $this->loginAs();

        $this->postJson(route('academy.ownership.invite'), [
            'organization_id' => $this->academy->id,
            'target_user_id' => $this->targetAccount()->id,
            'role' => 'owner',
            'password' => 'incorrect',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('password');

        $this->assertDatabaseCount('academy_invitations', 0);
    }

    public function test_developer_cannot_receive_ordinary_invitation(): void
    {
        $this->loginAs();

        $developer = $this->targetAccount();
        $developer->assignRole('developer');

        $this->post(route('academy.ownership.invite'), [
            'organization_id' => $this->academy->id,
            'target_user_id' => $developer->id,
            'role' => 'admin',
            'password' => 'password',
        ])->assertUnprocessable();
    }

    private function createGrant(
        User $developer,
        string $permission = 'academy.finance.read'
    ): AcademyDeveloperGrant {
        $this->post(route('academy.developer-grants.create'), [
            'organization_id' => $this->academy->id,
            'developer_user_id' => $developer->id,
            'permissions' => [$permission],
            'hours' => 24,
            'reason' => 'Approved financial investigation',
            'password' => 'password',
        ])->assertRedirect()
            ->assertSessionHasNoErrors();

        return AcademyDeveloperGrant::query()
            ->where('developer_user_id', $developer->id)
            ->firstOrFail();
    }

    public function test_developer_has_no_default_business_grant(): void
    {
        $developer = $this->targetAccount();
        $developer->assignRole('developer');

        $this->assertFalse(
            app(AcademyDeveloperGrantService::class)
                ->hasEffectiveGrant(
                    $developer,
                    $this->academy->id,
                    'academy.finance.read'
                )
        );
    }

    public function test_owner_can_record_scoped_developer_grant(): void
    {
        $this->loginAs();

        $developer = $this->targetAccount();
        $developer->assignRole('developer');

        $grant = $this->createGrant($developer);

        $this->assertTrue($grant->isEffective());

        $service = app(
            AcademyDeveloperGrantService::class
        );

        $this->assertTrue(
            $service->hasEffectiveGrant(
                $developer,
                $this->academy->id,
                'academy.finance.read'
            )
        );

        $this->assertFalse(
            $service->hasEffectiveGrant(
                $developer,
                $this->academy->id,
                'academy.finance.write'
            )
        );

        $this->assertDatabaseMissing(
            'organization_memberships',
            [
                'organization_id' => $this->academy->id,
                'user_id' => $developer->id,
            ]
        );
    }

    public function test_grant_does_not_cross_academies(): void
    {
        $this->loginAs();

        $developer = $this->targetAccount();
        $developer->assignRole('developer');

        $this->createGrant($developer);

        $external = $this->externalAcademy();

        $this->assertFalse(
            app(AcademyDeveloperGrantService::class)
                ->hasEffectiveGrant(
                    $developer,
                    $external->id,
                    'academy.finance.read'
                )
        );
    }

    public function test_expired_grant_is_not_effective(): void
    {
        $this->loginAs();

        $developer = $this->targetAccount();
        $developer->assignRole('developer');

        $grant = $this->createGrant($developer);

        $grant->forceFill([
            'expires_at' => now()->subSecond(),
        ])->saveOrFail();

        $this->assertFalse(
            app(AcademyDeveloperGrantService::class)
                ->hasEffectiveGrant(
                    $developer,
                    $this->academy->id,
                    'academy.finance.read'
                )
        );
    }

    public function test_revoked_grant_is_not_effective(): void
    {
        $this->loginAs();

        $developer = $this->targetAccount();
        $developer->assignRole('developer');

        $grant = $this->createGrant($developer);

        $this->post(
            route('academy.developer-grants.revoke', $grant->id),
            [
                'organization_id' => $this->academy->id,
                'password' => 'password',
            ]
        )->assertRedirect();

        $this->assertFalse(
            app(AcademyDeveloperGrantService::class)
                ->hasEffectiveGrant(
                    $developer,
                    $this->academy->id,
                    'academy.finance.read'
                )
        );
    }

    public function test_admin_cannot_create_developer_grant(): void
    {
        $this->loginAs('admin');

        $developer = $this->targetAccount();
        $developer->assignRole('developer');

        $this->post(route('academy.developer-grants.create'), [
            'organization_id' => $this->academy->id,
            'developer_user_id' => $developer->id,
            'permissions' => ['academy.finance.read'],
            'hours' => 24,
            'reason' => 'Unauthorized request',
            'password' => 'password',
        ])->assertForbidden();
    }

    public function test_unknown_developer_scope_is_rejected(): void
    {
        $this->loginAs();

        $developer = $this->targetAccount();
        $developer->assignRole('developer');

        $this->postJson(route('academy.developer-grants.create'), [
            'organization_id' => $this->academy->id,
            'developer_user_id' => $developer->id,
            'permissions' => ['*'],
            'hours' => 24,
            'reason' => 'Invalid wildcard',
            'password' => 'password',
        ])->assertUnprocessable();
    }

    public function test_grant_does_not_unlock_owner_settings(): void
    {
        $this->loginAs();

        $developer = $this->targetAccount();
        $developer->assignRole('developer');

        $this->createGrant($developer);

        $this->loginTarget($developer);

        $this->get(route('academy.settings.show'))
            ->assertForbidden();
    }

    private function authorizedProfileDeveloper(): array
    {
        $owner = $this->loginAs();

        $developer = $this->targetAccount();
        $developer->assignRole('developer');

        $grant = $this->createGrant(
            $developer,
            'academy.profile.read'
        );

        $this->loginTarget($developer);

        return [$owner, $developer, $grant];
    }

    private function businessProfileUrl(
        ?Organization $academy = null
    ): string {
        return route(
            'developer.business.profile',
            ($academy ?? $this->academy)->id
        );
    }

    public function test_developer_business_profile_requires_authentication(): void
    {
        $this->getJson($this->businessProfileUrl())
            ->assertUnauthorized();
    }

    public function test_developer_profile_scope_allows_only_local_profile(): void
    {
        [$owner, $developer, $grant] =
            $this->authorizedProfileDeveloper();

        $response = $this->getJson(
            $this->businessProfileUrl()
        );

        $response->assertOk()
            ->assertExactJson([
                'academy' => [
                    'id' => $this->academy->id,
                    'name' => $this->academy->name,
                    'slug' => $this->academy->slug,
                    'locale' => $this->academy->locale,
                    'timezone' => $this->academy->timezone,
                    'currency' => $this->academy->currency,
                ],
            ]);

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->academy->id,
            'actor_id' => $developer->id,
            'module' => 'developer_business',
            'action' => 'accessed',
            'subject_id' => $grant->id,
        ]);

        $this->assertDatabaseMissing(
            'organization_memberships',
            [
                'organization_id' => $this->academy->id,
                'user_id' => $developer->id,
            ]
        );

        $response->assertSessionMissing(
            OrganizationContext::SESSION_KEY
        );

        $response->assertSessionMissing(
            config('active-role.session_key')
        );
    }

    public function test_developer_profile_denies_missing_grant(): void
    {
        $developer = $this->targetAccount();
        $developer->assignRole('developer');

        $this->loginTarget($developer);

        $this->getJson($this->businessProfileUrl())
            ->assertForbidden();

        $this->assertDatabaseMissing('audit_logs', [
            'module' => 'developer_business',
        ]);
    }

    public function test_finance_grant_does_not_allow_profile(): void
    {
        $this->loginAs();

        $developer = $this->targetAccount();
        $developer->assignRole('developer');

        $this->createGrant($developer);

        $this->loginTarget($developer);

        $this->getJson($this->businessProfileUrl())
            ->assertForbidden();
    }

    public function test_developer_profile_cannot_cross_academies(): void
    {
        $this->authorizedProfileDeveloper();

        $external = $this->externalAcademy();

        $this->getJson(
            $this->businessProfileUrl($external)
        )->assertForbidden();
    }

    public function test_developer_profile_denies_forged_tenant_session(): void
    {
        [, $developer] =
            $this->authorizedProfileDeveloper();

        $this->withSession([
            OrganizationContext::SESSION_KEY => [
                'user_id' => $developer->id,
                'organization_id' => $this->academy->id,
            ],
        ])->getJson($this->businessProfileUrl())
            ->assertForbidden();
    }

    public function test_developer_profile_denies_forged_owner_role(): void
    {
        [, $developer] =
            $this->authorizedProfileDeveloper();

        $this->withSession([
            config('active-role.session_key') => [
                'user_id' => $developer->id,
                'role' => 'owner',
            ],
        ])->getJson($this->businessProfileUrl())
            ->assertForbidden();
    }

    public function test_developer_profile_denies_platform_context(): void
    {
        [, $developer] =
            $this->authorizedProfileDeveloper();

        $this->withSession([
            config('platform.session_key') => [
                'user_id' => $developer->id,
                'role' => 'developer',
            ],
        ])->getJson($this->businessProfileUrl())
            ->assertForbidden();
    }

    public function test_developer_profile_denies_expired_grant_immediately(): void
    {
        [, , $grant] =
            $this->authorizedProfileDeveloper();

        $this->getJson($this->businessProfileUrl())
            ->assertOk();

        $grant->forceFill([
            'expires_at' => now()->subSecond(),
        ])->saveOrFail();

        $this->getJson($this->businessProfileUrl())
            ->assertForbidden();
    }

    public function test_developer_profile_denies_revoked_grant_immediately(): void
    {
        [$owner, , $grant] =
            $this->authorizedProfileDeveloper();

        $this->getJson($this->businessProfileUrl())
            ->assertOk();

        $grant->forceFill([
            'revoked_at' => now(),
            'revoked_by' => $owner->id,
        ])->saveOrFail();

        $this->getJson($this->businessProfileUrl())
            ->assertForbidden();

        $this->assertDatabaseCount(
            'academy_developer_grants',
            1
        );
    }

    public function test_developer_profile_denies_inactive_issuer(): void
    {
        [$owner] =
            $this->authorizedProfileDeveloper();

        $owner->forceFill([
            'is_active' => false,
        ])->saveOrFail();

        $this->getJson($this->businessProfileUrl())
            ->assertForbidden();
    }

    public function test_developer_profile_denies_removed_owner_assignment(): void
    {
        [$owner] =
            $this->authorizedProfileDeveloper();

        $membership = OrganizationMembership::query()
            ->where('organization_id', $this->academy->id)
            ->where('user_id', $owner->id)
            ->firstOrFail();

        $membership->assignedRoles()->delete();

        $this->getJson($this->businessProfileUrl())
            ->assertForbidden();
    }

    public function test_developer_profile_denies_removed_developer_role(): void
    {
        [, $developer] =
            $this->authorizedProfileDeveloper();

        $developer->removeRole('developer');

        $this->getJson($this->businessProfileUrl())
            ->assertForbidden();
    }

    public function test_developer_profile_denies_overlapping_grants(): void
    {
        [, , $grant] =
            $this->authorizedProfileDeveloper();

        $duplicate = $grant->replicate();
        $duplicate->saveOrFail();

        $this->getJson($this->businessProfileUrl())
            ->assertForbidden();
    }

    public function test_developer_profile_cannot_use_stored_wildcard(): void
    {
        [, , $grant] =
            $this->authorizedProfileDeveloper();

        $grant->forceFill([
            'permissions' => [
                'academy.profile.read',
                '*',
            ],
        ])->saveOrFail();

        $this->getJson($this->businessProfileUrl())
            ->assertForbidden();
    }

    public function test_developer_profile_remains_feature_locked(): void
    {
        $this->authorizedProfileDeveloper();

        config([
            'organization.authorization_enabled' => false,
        ]);

        $this->getJson($this->businessProfileUrl())
            ->assertNotFound();
    }

    public function test_owner_role_does_not_open_developer_endpoint(): void
    {
        $this->loginAs();

        $this->getJson($this->businessProfileUrl())
            ->assertForbidden();
    }

    public function test_profile_grant_does_not_open_management_dashboard(): void
    {
        $this->authorizedProfileDeveloper();

        $this->getJson(route('admin.dashboard'))
            ->assertForbidden();
    }

    public function test_developer_business_access_requires_successful_audit(): void
    {
        $this->authorizedProfileDeveloper();

        $this->mock(
            AuditLogService::class,
            function ($mock): void {
                $mock->shouldReceive('record')
                    ->once()
                    ->andThrow(
                        new \RuntimeException(
                            'Simulated audit failure'
                        )
                    );
            }
        );

        $this->getJson($this->businessProfileUrl())
            ->assertStatus(500);

        $this->assertDatabaseMissing('audit_logs', [
            'module' => 'developer_business',
        ]);
    }

    public function test_invitation_cannot_be_accepted_twice(): void
    {
        $this->loginAs();

        $target = $this->targetAccount();

        $invitation = $this->createInvitation(
            $target,
            'coach'
        );

        $this->loginTarget($target);

        $url = route(
            'academy.invitations.accept',
            $invitation->id
        );

        $this->post($url, [
            'password' => 'password',
        ])->assertRedirect('/dashboard');

        $this->post($url, [
            'password' => 'password',
        ])->assertStatus(409);
    }

    public function test_invitation_denies_inactive_issuer(): void
    {
        $owner = $this->loginAs();

        $target = $this->targetAccount();

        $invitation = $this->createInvitation($target);

        $owner->forceFill([
            'is_active' => false,
        ])->saveOrFail();

        $this->loginTarget($target);

        $this->post(
            route(
                'academy.invitations.accept',
                $invitation->id
            ),
            ['password' => 'password']
        )->assertForbidden();

        $this->assertNull(
            $invitation->fresh()->accepted_at
        );
    }

    public function test_owner_can_invite_registered_email(): void
    {
        $this->loginAs();

        $target = $this->targetAccount();

        $this->post(route('academy.ownership.invite'), [
            'organization_id' => $this->academy->id,
            'target_email' => strtoupper($target->email),
            'role' => 'coach',
            'password' => 'password',
        ])->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas(
            'academy_invitations',
            [
                'organization_id' => $this->academy->id,
                'target_user_id' => $target->id,
                'role' => 'coach',
            ]
        );
    }

    public function test_email_invitation_rejects_unknown_account(): void
    {
        $this->loginAs();

        $this->postJson(
            route('academy.ownership.invite'),
            [
                'organization_id' => $this->academy->id,
                'target_email' => 'missing@example.invalid',
                'role' => 'coach',
                'password' => 'password',
            ]
        )->assertUnprocessable()
            ->assertJsonValidationErrors('target_email');

        $this->assertDatabaseCount(
            'academy_invitations',
            0
        );
    }

    public function test_email_invitation_requires_owner(): void
    {
        $this->loginAs('admin');

        $target = $this->targetAccount();

        $this->postJson(
            route('academy.ownership.invite'),
            [
                'organization_id' => $this->academy->id,
                'target_email' => $target->email,
                'role' => 'coach',
                'password' => 'password',
            ]
        )->assertForbidden();

        $this->assertDatabaseCount(
            'academy_invitations',
            0
        );
    }

    public function test_email_invitation_denies_wrong_password(): void
    {
        $this->loginAs();

        $target = $this->targetAccount();

        $this->postJson(
            route('academy.ownership.invite'),
            [
                'organization_id' => $this->academy->id,
                'target_email' => $target->email,
                'role' => 'coach',
                'password' => 'wrong-password',
            ]
        )->assertUnprocessable()
            ->assertJsonValidationErrors('password');

        $this->assertDatabaseCount(
            'academy_invitations',
            0
        );
    }

    public function test_email_invitation_rejects_developer(): void
    {
        $this->loginAs();

        $target = $this->targetAccount();
        $target->assignRole('developer');

        $this->postJson(
            route('academy.ownership.invite'),
            [
                'organization_id' => $this->academy->id,
                'target_email' => $target->email,
                'role' => 'coach',
                'password' => 'password',
            ]
        )->assertUnprocessable()
            ->assertJsonValidationErrors('target_email');

        $this->assertDatabaseCount(
            'academy_invitations',
            0
        );
    }

    public function test_email_and_user_id_cannot_be_combined(): void
    {
        $this->loginAs();

        $target = $this->targetAccount();

        $this->postJson(
            route('academy.ownership.invite'),
            [
                'organization_id' => $this->academy->id,
                'target_email' => $target->email,
                'target_user_id' => $target->id,
                'role' => 'coach',
                'password' => 'password',
            ]
        )->assertUnprocessable();

        $this->assertDatabaseCount(
            'academy_invitations',
            0
        );
    }

    public function test_invitation_inbox_displays_academy_name(): void
    {
        $this->loginAs();

        $target = $this->targetAccount();

        $this->createInvitation($target);

        $this->loginTarget($target);

        $response = $this->get(
            route('academy.invitations.inbox')
        );

        $response->assertOk()
            ->assertSee($this->academy->name)
            ->assertSee('Accept invitation')
            ->assertViewHas(
                'invitations',
                fn ($items) => $items->total() === 1
            );

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );
    }

    public function test_invitation_inbox_never_exposes_other_recipients(): void
    {
        $this->loginAs();

        $this->createInvitation(
            $this->targetAccount()
        );

        $this->loginTarget(
            $this->targetAccount()
        );

        $this->get(route('academy.invitations.inbox'))
            ->assertOk()
            ->assertSee('No pending invitations')
            ->assertViewHas(
                'invitations',
                fn ($items) => $items->total() === 0
            );
    }

    public function test_invitation_inbox_hides_invalid_issuer(): void
    {
        $owner = $this->loginAs();

        $target = $this->targetAccount();

        $this->createInvitation($target);

        $owner->forceFill([
            'is_active' => false,
        ])->saveOrFail();

        $this->loginTarget($target);

        $this->get(route('academy.invitations.inbox'))
            ->assertOk()
            ->assertViewHas(
                'invitations',
                fn ($items) => $items->total() === 0
            );
    }

    public function test_invitation_inbox_hides_expired_invitation(): void
    {
        $this->loginAs();

        $target = $this->targetAccount();

        $invitation = $this->createInvitation($target);

        $invitation->forceFill([
            'expires_at' => now()->subSecond(),
        ])->saveOrFail();

        $this->loginTarget($target);

        $this->get(route('academy.invitations.inbox'))
            ->assertOk()
            ->assertViewHas(
                'invitations',
                fn ($items) => $items->total() === 0
            );
    }

    public function test_pending_invitation_is_discoverable_from_dashboard(): void
    {
        $this->loginAs();

        $target = $this->targetAccount();

        $this->createInvitation($target);

        $this->loginTarget($target);

        $this->get(route('dashboard'))
            ->assertRedirect(
                route('academy.invitations.inbox')
            );
    }

    public function test_developer_cannot_open_invitation_inbox(): void
    {
        $developer = $this->targetAccount();
        $developer->assignRole('developer');

        $this->loginTarget($developer);

        $this->getJson(
            route('academy.invitations.inbox')
        )->assertForbidden();
    }

    public function test_invitation_inbox_remains_feature_locked(): void
    {
        $this->loginTarget(
            $this->targetAccount()
        );

        config([
            'organization.authorization_enabled' => false,
        ]);

        $this->getJson(
            route('academy.invitations.inbox')
        )->assertNotFound();
    }
}
