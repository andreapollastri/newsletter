<?php

use App\Models\User;
use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Roles and permissions (spatie/laravel-permission) replace the fixed `users.role` of 2.x.
 *
 * Every existing user receives the system role named by `users.role`; the column stays in place
 * (it is dropped in 3.1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
            $table->unique(['name', 'guard_name']);
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->string('description')->nullable();
            $table->timestamps();
            $table->unique(['name', 'guard_name']);
        });

        Schema::create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->index(['model_id', 'model_type'], 'model_has_permissions_model_id_model_type_index');
            $table->foreign('permission_id')->references('id')->on('permissions')->cascadeOnDelete();
            $table->primary(['permission_id', 'model_id', 'model_type'], 'model_has_permissions_permission_model_type_primary');
        });

        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->index(['model_id', 'model_type'], 'model_has_roles_model_id_model_type_index');
            $table->foreign('role_id')->references('id')->on('roles')->cascadeOnDelete();
            $table->primary(['role_id', 'model_id', 'model_type'], 'model_has_roles_role_model_type_primary');
        });

        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
            $table->foreign('permission_id')->references('id')->on('permissions')->cascadeOnDelete();
            $table->foreign('role_id')->references('id')->on('roles')->cascadeOnDelete();
            $table->primary(['permission_id', 'role_id'], 'role_has_permissions_permission_id_role_id_primary');
        });

        Permissions::sync();

        $roleIds = DB::table('roles')->where('guard_name', Permissions::GUARD)->pluck('id', 'name');
        $map = [
            'administrator' => Permissions::ADMINISTRATOR,
            'manager' => Permissions::MANAGER,
            'editor' => Permissions::EDITOR,
        ];
        $mapped = [];

        DB::table('users')->orderBy('id')->select(['id', 'role'])->chunkById(500, function ($users) use ($roleIds, $map, &$mapped): void {
            $rows = [];
            foreach ($users as $user) {
                $role = $map[$user->role] ?? Permissions::EDITOR;
                $rows[] = ['role_id' => $roleIds[$role], 'model_type' => User::class, 'model_id' => $user->id];
                $mapped[$role] = ($mapped[$role] ?? 0) + 1;
            }
            DB::table('model_has_roles')->insertOrIgnore($rows);
        });

        if ($mapped !== []) {
            DB::table('settings')->updateOrInsert(['key' => 'upgrade.roles'], ['value' => json_encode($mapped), 'updated_at' => now()]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('role_has_permissions');
        Schema::dropIfExists('model_has_roles');
        Schema::dropIfExists('model_has_permissions');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('permissions');
    }
};
