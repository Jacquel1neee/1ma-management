<?php

namespace Tests\Feature\Authorization;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MultiAcademyProfileTest extends TestCase
{
    use RefreshDatabase;

    private Organization $local;

    private Organization $external;

    private User $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->local = Organization::query()
            ->where('slug', config('organization.default_slug'))
            ->firstOrFail();

        $this->external = new Organization;

        $this->external->forceFill([
            'name' => 'BSK Test Academy',
            'slug' => 'bsk-profile-test',
            'student_code_prefix' => 'BSK',
            'is_active' => true,
        ])->saveOrFail();

        $this->account = User::factory()->create();
    }

    public static function profileTables(): array
    {
        return [
            'student' => ['students'],
            'guardian' => ['guardians'],
            'coach' => ['coach_profiles'],
        ];
    }

    private function profile(
        string $table,
        Organization $organization,
        ?int $userId
    ): array {
        $data = [
            'uuid' => (string) Str::uuid(),
            'organization_id' => $organization->id,
            'user_id' => $userId,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        return match ($table) {
            'students' => array_merge($data, [
                'name' => 'Test Student',
                'student_code' => 'S-'.Str::random(20),
                'belt_rank' => 'white',
                'status' => 'active',
            ]),
            'guardians' => array_merge($data, [
                'name' => 'Test Guardian',
                'phone' => '0123456789',
                'is_active' => true,
            ]),
            'coach_profiles' => array_merge($data, [
                'coach_code' => 'C-'.Str::random(20),
                'belt_rank' => 'black',
                'status' => 'active',
            ]),
        };
    }

    #[DataProvider('profileTables')]
    public function test_same_account_can_join_multiple_academies(
        string $table
    ): void {
        DB::table($table)->insert(
            $this->profile(
                $table,
                $this->local,
                $this->account->id
            )
        );

        DB::table($table)->insert(
            $this->profile(
                $table,
                $this->external,
                $this->account->id
            )
        );

        $this->assertDatabaseCount($table, 2);

        foreach ([$this->local, $this->external] as $organization) {
            $this->assertDatabaseHas($table, [
                'organization_id' => $organization->id,
                'user_id' => $this->account->id,
            ]);
        }
    }

    #[DataProvider('profileTables')]
    public function test_duplicate_profile_in_same_academy_is_rejected(
        string $table
    ): void {
        DB::table($table)->insert(
            $this->profile(
                $table,
                $this->local,
                $this->account->id
            )
        );

        $this->expectException(QueryException::class);

        DB::table($table)->insert(
            $this->profile(
                $table,
                $this->local,
                $this->account->id
            )
        );
    }

    #[DataProvider('profileTables')]
    public function test_invalid_account_foreign_key_is_rejected(
        string $table
    ): void {
        $this->expectException(QueryException::class);

        DB::table($table)->insert(
            $this->profile(
                $table,
                $this->local,
                999999999
            )
        );
    }

    public function test_unregistered_students_are_supported(): void
    {
        for ($i = 0; $i < 2; $i++) {
            DB::table('students')->insert(
                $this->profile('students', $this->local, null)
            );
        }

        $this->assertDatabaseCount('students', 2);
    }

    public function test_unregistered_guardians_are_supported(): void
    {
        for ($i = 0; $i < 2; $i++) {
            DB::table('guardians')->insert(
                $this->profile('guardians', $this->local, null)
            );
        }

        $this->assertDatabaseCount('guardians', 2);
    }

    public function test_duplicate_organization_prefix_is_rejected(): void
    {
        $this->expectException(QueryException::class);

        $organization = new Organization;

        $organization->forceFill([
            'name' => 'Duplicate Prefix Academy',
            'slug' => 'duplicate-prefix-test',
            'student_code_prefix' => $this->local->student_code_prefix,
            'is_active' => true,
        ])->saveOrFail();
    }

    public function test_student_withdrawal_does_not_affect_other_academy(): void
    {
        foreach ([$this->local, $this->external] as $organization) {
            DB::table('students')->insert(
                $this->profile(
                    'students',
                    $organization,
                    $this->account->id
                )
            );
        }

        DB::table('students')
            ->where('organization_id', $this->local->id)
            ->where('user_id', $this->account->id)
            ->update(['status' => 'withdrawn']);

        $this->assertDatabaseHas('students', [
            'organization_id' => $this->local->id,
            'user_id' => $this->account->id,
            'status' => 'withdrawn',
        ]);

        $this->assertDatabaseHas('students', [
            'organization_id' => $this->external->id,
            'user_id' => $this->account->id,
            'status' => 'active',
        ]);
    }
}
