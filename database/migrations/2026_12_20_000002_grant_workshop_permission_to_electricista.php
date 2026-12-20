<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// PermissionSeeder only grants newly created permissions, so existing databases need this grant.
return new class extends Migration
{
    public function up(): void
    {
        $roleId = DB::table('roles')->where('name', 'electricista')->value('id');
        $permissionId = DB::table('permissions')->where('key', 'talleres.gestionar')->value('id');
        if (! $roleId || ! $permissionId) {
            return;
        }

        DB::table('permission_role')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
    }

    public function down(): void
    {
        $roleId = DB::table('roles')->where('name', 'electricista')->value('id');
        $permissionId = DB::table('permissions')->where('key', 'talleres.gestionar')->value('id');
        DB::table('permission_role')->where(['role_id' => $roleId, 'permission_id' => $permissionId])->delete();
    }
};
