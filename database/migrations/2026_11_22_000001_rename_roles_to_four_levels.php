<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * super_admin / admin / sales_staff -> sales_manager / crm_manager /
 * sales_agent / support_agent. Existing managers become sales managers
 * and existing sales staff become sales agents; the new roles' rights
 * come from RolesAndPermissionsSeeder.
 */
return new class extends Migration
{
    private const MAP = [
        'super_admin' => 'sales_manager',
        'admin' => 'sales_manager',
        'sales_staff' => 'sales_agent',
    ];

    public function up(): void
    {
        foreach (self::MAP as $old => $new) {
            $oldId = DB::table('roles')->where('name', $old)->value('id');
            if ($oldId === null) {
                continue;
            }

            $newId = DB::table('roles')->where('name', $new)->where('guard_name', 'web')->value('id');
            if ($newId === null) {
                DB::table('roles')->where('id', $oldId)->update(['name' => $new]);

                continue;
            }

            // Merge: move the old role's users that do not hold the new one yet.
            $already = DB::table('model_has_roles')->where('role_id', $newId)->pluck('model_id')->all();
            DB::table('model_has_roles')->where('role_id', $oldId)->whereNotIn('model_id', $already)->update(['role_id' => $newId]);
            DB::table('model_has_roles')->where('role_id', $oldId)->delete();
            DB::table('role_has_permissions')->where('role_id', $oldId)->delete();
            DB::table('roles')->where('id', $oldId)->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Not reversible: admin and super_admin were merged.
    }
};
