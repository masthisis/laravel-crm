<?php

namespace Database\Seeders;

use App\Support\Roles;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolesAndPermissionsSeeder extends Seeder
{
    /** Every permission the CRM checks. */
    public const PERMISSIONS = [
        // leads
        'leads.view_all', 'leads.create', 'leads.import', 'leads.assign',
        // system management (sales manager)
        'sources.manage', 'commission.manage', 'users.manage', 'sms_templates.manage',
        // analytics
        'analytics.conversion', 'analytics.sales_all',
        // پرونده مشتری (spec 07 §3); the CRM does not edit users or installments
        'customers.view', 'customers.impersonate', 'customers.ticket_reply',
        // developer only: one-time legacy imports («ورود اولیه داده‌ها») and technical settings
        // (legacy DB connection, integrations, sync runs)
        'system.imports', 'system.settings',
    ];

    /** Permissions of the removed user-edit and installment actions; deleted on re-seed. */
    public const REMOVED = ['customers.edit', 'customers.edit_support', 'customers.edit_blocked', 'customers.installment_pay'];

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::PERMISSIONS as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        Permission::query()->whereIn('name', self::REMOVED)->delete();

        Role::findOrCreate(Roles::SALES_MANAGER, 'web')->syncPermissions(array_diff(self::PERMISSIONS, ['system.imports', 'system.settings']));

        Role::findOrCreate(Roles::DEVELOPER, 'web')->syncPermissions(['system.imports', 'system.settings', 'users.manage', 'sms_templates.manage']);

        Role::findOrCreate(Roles::CRM_MANAGER, 'web')->syncPermissions([
            'leads.view_all', 'leads.create', 'leads.import', 'leads.assign',
            'analytics.conversion',
            'customers.view', 'customers.impersonate',
        ]);

        // The support agent is the sales agent under another name.
        foreach (Roles::agents() as $agentRole) {
            Role::findOrCreate($agentRole, 'web')->syncPermissions([
                'customers.view', 'customers.impersonate', 'customers.ticket_reply',
            ]);
        }
    }
}
