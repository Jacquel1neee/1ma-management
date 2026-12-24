<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name');
            $table->string('slug', 100)->unique();
            $table->string('student_code_prefix', 15);
            $table->string('timezone', 100)
                ->default('Asia/Kuala_Lumpur');
            $table->string('currency', 3)->default('MYR');
            $table->string('locale', 10)->default('en');
            $table->string('logo_light')->nullable();
            $table->string('logo_dark')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('organization_memberships', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')
                ->constrained()
                ->restrictOnDelete();

            $table->foreignId('user_id')
                ->constrained()
                ->restrictOnDelete();

            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(
                ['organization_id', 'user_id'],
                'organization_membership_unique'
            );
        });

        Schema::create('organization_user_roles', function (Blueprint $table) {
            $table->id();

            $table->foreignId('membership_id')
                ->constrained('organization_memberships')
                ->cascadeOnDelete();

            $table->foreignId('role_id')
                ->constrained('roles')
                ->restrictOnDelete();

            $table->timestamps();

            $table->unique(
                ['membership_id', 'role_id'],
                'organization_user_role_unique'
            );
        });

        Schema::create('organization_role_permissions', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_user_role_id')
                ->constrained('organization_user_roles')
                ->cascadeOnDelete();

            $table->foreignId('permission_id')
                ->constrained('permissions')
                ->restrictOnDelete();

            $table->foreignId('granted_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();

            $table->unique(
                ['organization_user_role_id', 'permission_id'],
                'organization_role_permission_unique'
            );
        });

        Schema::create('organization_settings', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->string('key', 150);
            $table->json('value')->nullable();
            $table->timestamps();

            $table->unique(
                ['organization_id', 'key'],
                'organization_setting_unique'
            );
        });

        DB::transaction(function () {
            $now = now();

            $organizationId = DB::table('organizations')
                ->insertGetId([
                    'uuid' => (string) Str::uuid(),
                    'name' => '1MA Sungai Long',
                    'slug' => '1ma-sungai-long',
                    'student_code_prefix' => '1MA',
                    'timezone' => 'Asia/Kuala_Lumpur',
                    'currency' => 'MYR',
                    'locale' => 'en',
                    'logo_light' => 'images/branding/logo-light-normalized.png',
                    'logo_dark' => 'images/branding/logo-dark-normalized.png',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

            $assignments = DB::table('model_has_roles')
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->join('users', 'users.id', '=', 'model_has_roles.model_id')
                ->where('model_has_roles.model_type', (new User)->getMorphClass())
                ->where('roles.guard_name', 'web')
                ->select(
                    'users.id as user_id',
                    'users.is_active',
                    'roles.id as role_id'
                )
                ->get()
                ->groupBy('user_id');

            foreach ($assignments as $userId => $roles) {
                $membershipId = DB::table('organization_memberships')
                    ->insertGetId([
                        'organization_id' => $organizationId,
                        'user_id' => $userId,
                        'is_active' => $roles->first()->is_active,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                foreach ($roles as $role) {
                    $organizationRoleId = DB::table('organization_user_roles')
                        ->insertGetId([
                            'membership_id' => $membershipId,
                            'role_id' => $role->role_id,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);

                    $permissions = DB::table('user_role_permissions')
                        ->where('user_id', $userId)
                        ->where('role_id', $role->role_id)
                        ->get();

                    foreach ($permissions as $permission) {
                        DB::table('organization_role_permissions')
                            ->insert([
                                'organization_user_role_id' => $organizationRoleId,
                                'permission_id' => $permission->permission_id,
                                'granted_by' => $permission->granted_by,
                                'created_at' => $permission->created_at ?? $now,
                                'updated_at' => $permission->updated_at ?? $now,
                            ]);
                    }
                }
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_settings');
        Schema::dropIfExists('organization_role_permissions');
        Schema::dropIfExists('organization_user_roles');
        Schema::dropIfExists('organization_memberships');
        Schema::dropIfExists('organizations');
    }
};
