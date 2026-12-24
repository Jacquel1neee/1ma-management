<?php

namespace Tests\Feature\Management;

use App\Models\Guardian;
use App\Models\Organization;
use App\Models\Student;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithActiveRoles;
use Tests\TestCase;

class FamilyManagementTest extends TestCase
{
    use InteractsWithActiveRoles;
    use RefreshDatabase;

    protected Student $student;

    protected Guardian $guardian;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->student = new Student([
            'name' => 'Test Student',
            'belt_rank' => 'white',
            'joined_at' => '2025-12-01',
        ]);

        $this->student->forceFill([
            'organization_id' => Organization::query()->where('slug', config('organization.default_slug'))->sole()->id,
            'student_code' => '1MA-2025120001',
            'status' => 'active',
        ])->saveOrFail();

        $this->guardian = Guardian::forceCreate([
            'organization_id' => Organization::query()->where('slug', config('organization.default_slug'))->sole()->id,
            'name' => 'Test Guardian',
            'phone' => '0120000000',
            'email' => 'guardian@example.test',
        ]);
    }

    private function loginAs(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        $this->activateRole($user, $role);

        return $user;
    }

    private function linkGuardian(): void
    {
        $this->student->guardians()->attach(
            $this->guardian->id,
            [
                'organization_id' => $this->student->organization_id,
                'relationship' => 'father',
                'is_primary_contact' => true,
                'is_emergency_contact' => true,
                'portal_access_enabled' => false,
            ]
        );
    }

    private function payload(): array
    {
        return [
            'mode' => 'existing',
            'guardian_id' => $this->guardian->id,
            'relationship' => 'father',
            'is_primary_contact' => true,
            'is_emergency_contact' => true,
        ];
    }

    public function test_guest_cannot_view_family(): void
    {
        $this->get(route(
            'admin.students.family.index',
            $this->student
        ))->assertRedirect(route('login'));
    }

    public function test_owner_can_view_family(): void
    {
        $this->loginAs('owner');
        $this->linkGuardian();

        $this->get(route(
            'admin.students.family.index',
            $this->student
        ))
            ->assertOk()
            ->assertSee('Test Guardian')
            ->assertSee('0120000000')
            ->assertViewHas('canManage', true);
    }

    public function test_coach_can_view_linked_contacts(): void
    {
        $this->loginAs('coach');
        $this->linkGuardian();

        $this->get(route(
            'admin.students.family.index',
            $this->student
        ))
            ->assertOk()
            ->assertSee('Test Guardian')
            ->assertSee('0120000000')
            ->assertSee('Emergency Contact')
            ->assertSee('tel:+60120000000')
            ->assertSee('https://wa.me/60120000000')
            ->assertViewHas('canManage', false);
    }

    public function test_coach_cannot_see_management_forms(): void
    {
        $this->loginAs('coach');
        $this->linkGuardian();

        $this->get(route(
            'admin.students.family.index',
            $this->student
        ))
            ->assertOk()
            ->assertDontSee('Create & Link Guardian')
            ->assertDontSee('Save Relationship')
            ->assertDontSee('Unlink Guardian')
            ->assertDontSee('Link Existing Guardian');
    }

    public function test_coach_cannot_search_unlinked_guardians(): void
    {
        $this->loginAs('coach');

        $this->get(route(
            'admin.students.family.index',
            [
                'student' => $this->student,
                'search' => 'Test Guardian',
            ]
        ))
            ->assertOk()
            ->assertDontSee('guardian@example.test')
            ->assertViewHas(
                'available',
                fn ($available) => $available->isEmpty()
            );
    }

    public function test_coach_cannot_link_guardian(): void
    {
        $this->loginAs('coach');

        $this->post(
            route(
                'admin.students.family.store',
                $this->student
            ),
            $this->payload()
        )->assertForbidden();

        $this->assertDatabaseCount('guardian_student', 0);
    }

    public function test_coach_cannot_create_guardian(): void
    {
        $this->loginAs('coach');

        $this->post(
            route(
                'admin.students.family.store',
                $this->student
            ),
            [
                'mode' => 'new',
                'name' => 'Unauthorized Guardian',
                'phone' => '0110000000',
                'relationship' => 'mother',
            ]
        )->assertForbidden();

        $this->assertDatabaseCount('guardians', 1);
    }

    public function test_coach_cannot_update_relationship(): void
    {
        $this->loginAs('coach');
        $this->linkGuardian();

        $this->patch(
            route(
                'admin.students.family.update',
                [$this->student, $this->guardian]
            ),
            ['relationship' => 'other']
        )->assertForbidden();

        $this->assertDatabaseHas('guardian_student', [
            'student_id' => $this->student->id,
            'guardian_id' => $this->guardian->id,
            'relationship' => 'father',
        ]);
    }

    public function test_coach_cannot_unlink_guardian(): void
    {
        $this->loginAs('coach');
        $this->linkGuardian();

        $this->delete(
            route(
                'admin.students.family.destroy',
                [$this->student, $this->guardian]
            ),
            ['confirm_unlink' => '1']
        )->assertForbidden();

        $this->assertDatabaseCount('guardian_student', 1);
    }

    public function test_parent_cannot_access_staff_family_page(): void
    {
        $this->loginAs('parent');
        $this->linkGuardian();

        $this->get(route(
            'admin.students.family.index',
            $this->student
        ))->assertForbidden();
    }

    public function test_developer_using_coach_role_cannot_manage_family(): void
    {
        $user = User::factory()->create();

        $user->assignRole(['developer', 'coach']);

        $this->activateRole($user, 'coach');

        $this->post(
            route(
                'admin.students.family.store',
                $this->student
            ),
            $this->payload()
        )->assertForbidden();

        $this->assertDatabaseCount('guardian_student', 0);
    }

    public function test_owner_can_link_guardian(): void
    {
        $this->loginAs('owner');

        $this->post(
            route(
                'admin.students.family.store',
                $this->student
            ),
            $this->payload()
        )->assertRedirect(route(
            'admin.students.family.index',
            $this->student
        ));

        $this->assertDatabaseHas('guardian_student', [
            'student_id' => $this->student->id,
            'guardian_id' => $this->guardian->id,
            'relationship' => 'father',
            'is_primary_contact' => true,
            'is_emergency_contact' => true,
            'portal_access_enabled' => false,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'family',
            'action' => 'linked',
        ]);
    }

    public function test_duplicate_guardian_binding_is_rejected(): void
    {
        $this->loginAs('owner');
        $this->linkGuardian();

        $this->post(
            route(
                'admin.students.family.store',
                $this->student
            ),
            $this->payload()
        )->assertSessionHasErrors('guardian_id');

        $this->assertDatabaseCount('guardian_student', 1);
    }

    public function test_portal_access_cannot_be_enabled_by_payload(): void
    {
        $this->loginAs('owner');

        $payload = $this->payload();
        $payload['portal_access_enabled'] = true;

        $this->post(
            route(
                'admin.students.family.store',
                $this->student
            ),
            $payload
        )->assertRedirect();

        $this->assertDatabaseHas('guardian_student', [
            'student_id' => $this->student->id,
            'guardian_id' => $this->guardian->id,
            'portal_access_enabled' => false,
        ]);
    }

    public function test_only_one_primary_contact_per_student(): void
    {
        $this->loginAs('owner');
        $this->linkGuardian();

        $second = Guardian::forceCreate([
            'organization_id' => Organization::query()->where('slug', config('organization.default_slug'))->sole()->id,
            'name' => 'Second Guardian',
            'phone' => '0130000000',
        ]);

        $payload = $this->payload();
        $payload['guardian_id'] = $second->id;
        $payload['relationship'] = 'mother';

        $this->post(
            route(
                'admin.students.family.store',
                $this->student
            ),
            $payload
        )->assertRedirect();

        $this->assertSame(
            1,
            DB::table('guardian_student')
                ->where('student_id', $this->student->id)
                ->where('is_primary_contact', true)
                ->count()
        );

        $this->assertDatabaseHas('guardian_student', [
            'student_id' => $this->student->id,
            'guardian_id' => $second->id,
            'is_primary_contact' => true,
        ]);
    }

    public function test_unlink_requires_confirmation(): void
    {
        $this->loginAs('owner');
        $this->linkGuardian();

        $this->delete(route(
            'admin.students.family.destroy',
            [$this->student, $this->guardian]
        ))->assertSessionHasErrors('confirm_unlink');

        $this->assertDatabaseCount('guardian_student', 1);
    }

    public function test_unlink_does_not_delete_guardian(): void
    {
        $this->loginAs('owner');
        $this->linkGuardian();

        $this->delete(
            route(
                'admin.students.family.destroy',
                [$this->student, $this->guardian]
            ),
            ['confirm_unlink' => '1']
        )->assertRedirect();

        $this->assertDatabaseCount('guardian_student', 0);
        $this->assertDatabaseCount('guardians', 1);

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'family',
            'action' => 'unlinked',
        ]);
    }

    public function test_unlinked_guardian_cannot_be_updated(): void
    {
        $this->loginAs('owner');

        $this->patch(
            route(
                'admin.students.family.update',
                [$this->student, $this->guardian]
            ),
            ['relationship' => 'mother']
        )->assertNotFound();
    }

    public function test_family_response_is_not_cacheable(): void
    {
        $this->loginAs('coach');

        $response = $this->get(route(
            'admin.students.family.index',
            $this->student
        ));

        $response->assertOk();

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );
    }
}
