<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const ROLES = [
        'analista_transporte' => 'Analista de transporte: firma la orden de revisión mecánica.',
        'supervisor_transporte' => 'Supervisor/a de sección transporte: firma la orden de revisión mecánica.',
    ];

    private const DEMO_EMAILS = ['analista@uleam.edu.ec', 'supervisor@uleam.edu.ec'];

    public function up(): void
    {
        $roleIds = DB::table('roles')->whereIn('name', array_keys(self::ROLES))->pluck('id');
        if ($roleIds->isEmpty()) {
            return;
        }

        DB::table('role_user')->whereIn('role_id', $roleIds)->delete();
        DB::table('permission_role')->whereIn('role_id', $roleIds)->delete();
        DB::table('users')->whereIn('email', self::DEMO_EMAILS)->delete();
        DB::table('roles')->whereIn('id', $roleIds)->delete();
    }

    public function down(): void
    {
        foreach (self::ROLES as $name => $description) {
            DB::table('roles')->insertOrIgnore(['name' => $name, 'description' => $description]);
        }
    }
};
