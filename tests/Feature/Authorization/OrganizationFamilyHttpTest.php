<?php

namespace Tests\Feature\Authorization;

use App\Models\Guardian;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\Student;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrganizationFamilyHttpTest extends TestCase
{
    use RefreshDatabase;

    private Organization $local;

    private Organization $external;

    private User $admin;

    private Student $localStudent;

    private Student $externalStudent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        config([
            'organization.authorization_enabled' => true,
            'organization.switching_enabled' => false,
            'organization.staff_routes_enabled' => false,
        ]);

        $this->local = Organization::query()
            ->where('slug', config('organization.default_slug'))
            ->firstOrFail();

        $this->external = new Organization;

        $this->external->forceFill([
            'name' => 'BSK Test Academy',
            'slug' => 'bsk-http-test',
            'student_code_prefix' => 'BSK',
            'is_active' => true,
        ])->saveOrFail();

        $this->admin = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $membership = new OrganizationMembership;

        $membership->forceFill([
            'organization_id' => $this->local->id,
            'user_id' => $this->admin->id,
            'is_active' => true,
        ])->saveOrFail();

        $assignment = new OrganizationUserRole;

        $assignment->forceFill([
            'membership_id' => $membership->id,
            'role_id' => Role::findByName('admin', 'web')->id,
        ])->saveOrFail();

        $this->localStudent = $this->makeStudent(
            $this->local,
            'LOCAL-TEST-001',
            'Local Test Student'
        );

        $this->externalStudent = $this->makeStudent(
            $this->external,
            'BSK-TEST-001',
            'External Test Student'
        );

        $this->actingAs($this->admin)->withSession([
            config('organization.session_key') => [
                'user_id' => $this->admin->id,
                'organization_id' => $this->local->id,
            ],
            config('active-role.session_key') => [
                'user_id' => $this->admin->id,
                'role' => 'admin',
            ],
        ]);
    }

    private function makeStudent(
        Organization $organization,
        string $code,
        string $name
    ): Student {
        $student = new Student;

        $student->forceFill([
            'organization_id' => $organization->id,
            'student_code' => $code,
            'name' => $name,
            'belt_rank' => 'white',
            'status' => 'active',
            'joined_at' => '2026-12-01',
        ])->saveOrFail();

        return $student;
    }

    private function guardian(
        Organization $organization,
        string $name
    ): Guardian {
        $guardian = new Guardian([
            'name' => $name,
            'phone' => '0123456789',
        ]);

        $guardian->forceFill([
            'organization_id' => $organization->id,
            'is_active' => true,
        ])->saveOrFail();

        return $guardian;
    }

    private function link(
        Student $student,
        Guardian $guardian,
        Organization $organization
    ): void {
        $student->guardians()->attach($guardian->id, [
            'organization_id' => $organization->id,
            'relationship' => 'father',
            'is_primary_contact' => true,
            'is_emergency_contact' => true,
            'portal_access_enabled' => false,
        ]);
    }

    private function familyUrl(
        string $action,
        ?Student $student = null,
        ?Guardian $guardian = null
    ): string {
        $parameters = [
            'student' => $student ?? $this->localStudent,
        ];

        if ($guardian !== null) {
            $parameters['guardian'] = $guardian;
        }

        return route(
            'admin.students.family.'.$action,
            $parameters
        );
    }

    private function payload(array $overrides = []): array
    {
        return array_replace([
            'organization_id' => $this->local->id,
            'mode' => 'new',
            'name' => 'New Local Guardian',
            'phone' => '0191234567',
            'relationship' => 'mother',
            'is_primary_contact' => true,
            'is_emergency_contact' => true,
        ], $overrides);
    }

    public function test_local_family_can_be_viewed(): void
    {
        $guardian = $this->guardian(
            $this->local,
            'Local Family Contact'
        );

        $this->link(
            $this->localStudent,
            $guardian,
            $this->local
        );

        $this->get($this->familyUrl('index'))
            ->assertOk()
            ->assertSee('Local Family Contact')
            ->assertViewHas('canManage', true);
    }

    public function test_external_family_cannot_be_viewed(): void
    {
        $this->get(
            $this->familyUrl('index', $this->externalStudent)
        )->assertNotFound();
    }

    public function test_guardian_search_is_organization_scoped(): void
    {
        $this->guardian($this->local, 'Shared Local Guardian');
        $this->guardian($this->external, 'Shared BSK Guardian');

        $this->get(route('admin.students.family.index', [
            'student' => $this->localStudent,
            'search' => 'Shared',
        ]))
            ->assertOk()
            ->assertSee('Shared Local Guardian')
            ->assertDontSee('Shared BSK Guardian');
    }

    public function test_new_guardian_and_pivot_use_local_organization(): void
    {
        $this->post(
            $this->familyUrl('store'),
            $this->payload([
                'portal_access_enabled' => true,
                'user_id' => $this->admin->id,
            ])
        )->assertRedirect($this->familyUrl('index'));

        $guardian = Guardian::query()
            ->where('name', 'New Local Guardian')
            ->firstOrFail();

        $this->assertDatabaseHas('guardians', [
            'id' => $guardian->id,
            'organization_id' => $this->local->id,
            'user_id' => null,
        ]);

        $this->assertDatabaseHas('guardian_student', [
            'student_id' => $this->localStudent->id,
            'guardian_id' => $guardian->id,
            'organization_id' => $this->local->id,
            'portal_access_enabled' => false,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->local->id,
            'module' => 'family',
            'action' => 'linked',
        ]);
    }

    public function test_existing_local_guardian_can_be_linked(): void
    {
        $guardian = $this->guardian($this->local, 'Local Guardian');

        $this->post(
            $this->familyUrl('store'),
            $this->payload([
                'mode' => 'existing',
                'guardian_id' => $guardian->id,
            ])
        )->assertRedirect($this->familyUrl('index'));

        $this->assertDatabaseHas('guardian_student', [
            'student_id' => $this->localStudent->id,
            'guardian_id' => $guardian->id,
            'organization_id' => $this->local->id,
        ]);
    }

    public function test_external_guardian_cannot_be_linked(): void
    {
        $guardian = $this->guardian(
            $this->external,
            'External Guardian'
        );

        $this->post(
            $this->familyUrl('store'),
            $this->payload([
                'mode' => 'existing',
                'guardian_id' => $guardian->id,
            ])
        )->assertNotFound();

        $this->assertDatabaseCount('guardian_student', 0);
    }

    public function test_guardian_cannot_be_created_for_external_student(): void
    {
        $this->post(
            $this->familyUrl('store', $this->externalStudent),
            $this->payload()
        )->assertNotFound();

        $this->assertDatabaseCount('guardians', 0);
        $this->assertDatabaseCount('guardian_student', 0);
    }

    public function test_missing_write_context_is_denied(): void
    {
        $payload = $this->payload();

        unset($payload['organization_id']);

        $this->post(
            $this->familyUrl('store'),
            $payload
        )->assertForbidden();

        $this->assertDatabaseCount('guardians', 0);
    }

    public function test_forged_write_context_is_denied(): void
    {
        $this->post(
            $this->familyUrl('store'),
            $this->payload([
                'organization_id' => $this->external->id,
            ])
        )->assertForbidden();

        $this->assertDatabaseCount('guardians', 0);
    }

    public function test_local_relationship_can_be_updated(): void
    {
        $guardian = $this->guardian($this->local, 'Local Guardian');

        $this->link($this->localStudent, $guardian, $this->local);

        $this->patch(
            $this->familyUrl('update', $this->localStudent, $guardian),
            $this->payload(['relationship' => 'other'])
        )->assertRedirect($this->familyUrl('index'));

        $this->assertDatabaseHas('guardian_student', [
            'student_id' => $this->localStudent->id,
            'guardian_id' => $guardian->id,
            'organization_id' => $this->local->id,
            'relationship' => 'other',
        ]);
    }

    public function test_external_relationship_cannot_be_updated(): void
    {
        $guardian = $this->guardian(
            $this->external,
            'External Guardian'
        );

        $this->link(
            $this->externalStudent,
            $guardian,
            $this->external
        );

        $this->patch(
            $this->familyUrl('update', $this->externalStudent, $guardian),
            $this->payload(['relationship' => 'other'])
        )->assertNotFound();

        $this->assertDatabaseHas('guardian_student', [
            'guardian_id' => $guardian->id,
            'relationship' => 'father',
        ]);
    }

    public function test_local_guardian_can_be_unlinked(): void
    {
        $guardian = $this->guardian($this->local, 'Local Guardian');

        $this->link($this->localStudent, $guardian, $this->local);

        $this->delete(
            $this->familyUrl('destroy', $this->localStudent, $guardian),
            [
                'organization_id' => $this->local->id,
                'confirm_unlink' => '1',
            ]
        )->assertRedirect($this->familyUrl('index'));

        $this->assertDatabaseCount('guardian_student', 0);
        $this->assertDatabaseCount('guardians', 1);
    }

    public function test_external_guardian_cannot_be_unlinked(): void
    {
        $guardian = $this->guardian(
            $this->external,
            'External Guardian'
        );

        $this->link(
            $this->externalStudent,
            $guardian,
            $this->external
        );

        $this->delete(
            $this->familyUrl('destroy', $this->externalStudent, $guardian),
            [
                'organization_id' => $this->local->id,
                'confirm_unlink' => '1',
            ]
        )->assertNotFound();

        $this->assertDatabaseCount('guardian_student', 1);
    }

    private function assertDatabaseRejectsFamilyLink(
        Student $student,
        Guardian $guardian,
        Organization $organization
    ): void {
        try {
            $this->link($student, $guardian, $organization);
        } catch (QueryException $exception) {
            $this->assertSame(
                '23000',
                (string) $exception->errorInfo[0]
            );

            $this->assertStringContainsString(
                'FOREIGN KEY',
                strtoupper($exception->getMessage())
            );

            $this->assertDatabaseCount('guardian_student', 0);

            return;
        }

        $this->fail('Invalid family link was accepted.');
    }

    public function test_cross_organization_guardian_is_rejected_by_database(): void
    {
        $guardian = $this->guardian(
            $this->external,
            'External Contact'
        );

        $this->assertDatabaseRejectsFamilyLink(
            $this->localStudent,
            $guardian,
            $this->local
        );

        $this->get($this->familyUrl('index'))
            ->assertOk()
            ->assertDontSee('External Contact');

        $this->patch(
            $this->familyUrl('update', $this->localStudent, $guardian),
            $this->payload()
        )->assertNotFound();

        $this->delete(
            $this->familyUrl('destroy', $this->localStudent, $guardian),
            [
                'organization_id' => $this->local->id,
                'confirm_unlink' => '1',
            ]
        )->assertNotFound();
    }

    public function test_wrong_pivot_organization_is_rejected_by_database(): void
    {
        $guardian = $this->guardian(
            $this->local,
            'Local Contact'
        );

        $this->assertDatabaseRejectsFamilyLink(
            $this->localStudent,
            $guardian,
            $this->external
        );

        $this->get($this->familyUrl('index'))
            ->assertOk()
            ->assertDontSee('Local Contact');

        $this->patch(
            $this->familyUrl('update', $this->localStudent, $guardian),
            $this->payload()
        )->assertNotFound();
    }

    public function test_cross_organization_student_is_rejected_by_database(): void
    {
        $guardian = $this->guardian(
            $this->local,
            'Local Contact'
        );

        $this->assertDatabaseRejectsFamilyLink(
            $this->externalStudent,
            $guardian,
            $this->local
        );
    }

    public function test_valid_family_links_in_multiple_academies_are_supported(): void
    {
        $localGuardian = $this->guardian(
            $this->local,
            'Local Guardian'
        );

        $externalGuardian = $this->guardian(
            $this->external,
            'External Guardian'
        );

        $account = User::factory()->create();

        $localGuardian->forceFill([
            'user_id' => $account->id,
        ])->saveOrFail();

        $externalGuardian->forceFill([
            'user_id' => $account->id,
        ])->saveOrFail();

        $this->link(
            $this->localStudent,
            $localGuardian,
            $this->local
        );

        $this->link(
            $this->externalStudent,
            $externalGuardian,
            $this->external
        );

        $this->assertDatabaseCount('guardian_student', 2);

        $this->get($this->familyUrl('index'))
            ->assertOk()
            ->assertSee('Local Guardian')
            ->assertDontSee('External Guardian');
    }

    public function test_linked_student_cannot_change_organization_directly(): void
    {
        $guardian = $this->guardian(
            $this->local,
            'Local Guardian'
        );

        $this->link(
            $this->localStudent,
            $guardian,
            $this->local
        );

        $this->expectException(
            QueryException::class
        );

        $this->localStudent->forceFill([
            'organization_id' => $this->external->id,
        ])->saveOrFail();
    }

    public function test_linked_guardian_cannot_change_organization_directly(): void
    {
        $guardian = $this->guardian(
            $this->local,
            'Local Guardian'
        );

        $this->link(
            $this->localStudent,
            $guardian,
            $this->local
        );

        $this->expectException(
            QueryException::class
        );

        $guardian->forceFill([
            'organization_id' => $this->external->id,
        ])->saveOrFail();
    }

    public function test_stale_context_cannot_update_relationship(): void
    {
        $guardian = $this->guardian($this->local, 'Local Guardian');

        $this->link($this->localStudent, $guardian, $this->local);

        $this->patch(
            $this->familyUrl('update', $this->localStudent, $guardian),
            $this->payload([
                'organization_id' => $this->external->id,
            ])
        )->assertForbidden();

        $this->assertDatabaseHas('guardian_student', [
            'guardian_id' => $guardian->id,
            'relationship' => 'father',
        ]);
    }

    public function test_stale_context_cannot_unlink_guardian(): void
    {
        $guardian = $this->guardian($this->local, 'Local Guardian');

        $this->link($this->localStudent, $guardian, $this->local);

        $this->delete(
            $this->familyUrl('destroy', $this->localStudent, $guardian),
            [
                'organization_id' => $this->external->id,
                'confirm_unlink' => '1',
            ]
        )->assertForbidden();

        $this->assertDatabaseCount('guardian_student', 1);
    }

    public function test_primary_contact_change_preserves_external_family(): void
    {
        $external = $this->guardian(
            $this->external,
            'External Primary'
        );

        $this->link(
            $this->externalStudent,
            $external,
            $this->external
        );

        $this->post(
            $this->familyUrl('store'),
            $this->payload()
        )->assertRedirect($this->familyUrl('index'));

        $this->assertDatabaseHas('guardian_student', [
            'student_id' => $this->externalStudent->id,
            'guardian_id' => $external->id,
            'organization_id' => $this->external->id,
            'is_primary_contact' => true,
        ]);
    }

    public function test_forged_organization_session_is_denied(): void
    {
        $this->withSession([
            config('organization.session_key') => [
                'user_id' => $this->admin->id,
                'organization_id' => $this->external->id,
            ],
        ]);

        $this->get(
            $this->familyUrl('index')
        )->assertForbidden();
    }
}
