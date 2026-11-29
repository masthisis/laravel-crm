<?php

use App\Models\User;
use App\Support\Roles;
use Database\Seeders\CrmLookupSeeder;
use Database\Seeders\LeadServiceSourceSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** Every screen renders for the roles allowed to see it and is closed to the rest. */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    (new LeadServiceSourceSeeder)->run();
    (new CrmLookupSeeder)->run();
    config(['crm.legacy.enabled' => false]); // pages must survive a switched-off legacy DB
});

function smokeUser(string $role): User
{
    $user = User::factory()->create(['exten' => in_array($role, Roles::agents(), true) ? '107' : null]);
    $user->assignRole($role);

    return $user;
}

it('renders the admin screens per manager role', function (string $role, array $ok, array $forbidden) {
    $this->actingAs(smokeUser($role));

    foreach ($ok as $url) {
        $r = $this->get($url);
        expect([$url, $r->status(), $r->headers->get('Location')])->toBe([$url, 200, null]);
    }
    foreach ($forbidden as $url) {
        $this->get($url)->assertForbidden();
    }
})->with([
    'sales manager' => [Roles::SALES_MANAGER,
        ['/admin', '/admin/leads', '/admin/import-leads', '/admin/conversion-report', '/admin/commission-manager', '/admin/lead-sources', '/admin/users', '/admin/customer-file', '/admin/customer-file?user=5',
            '/admin/crm-discounts', '/admin/utm-links', '/admin/crm-lead-types'],
        ['/admin/initial-imports', '/admin/settings/code-lists']],
    'crm manager' => [Roles::CRM_MANAGER,
        ['/admin', '/admin/leads', '/admin/import-leads', '/admin/conversion-report', '/admin/customer-file', '/admin/utm-links'],
        ['/admin/commission-manager', '/admin/lead-sources', '/admin/users', '/admin/crm-discounts', '/admin/initial-imports']],
    'developer' => [Roles::DEVELOPER,
        ['/admin', '/admin/initial-imports', '/admin/users', '/admin/settings/code-lists'],
        ['/admin/leads', '/admin/commission-manager', '/admin/crm-discounts']],
]);

it('renders the agent screens for both agent roles', function (string $role) {
    $this->actingAs(smokeUser($role));

    foreach (['/agent', '/agent/my-referrals', '/agent/customer-file', '/agent/customer-file?phone=09121234567', '/agent/call-logs', '/agent/reminders',
        '/agent/notes', '/agent/oncalls', '/agent/sales-chart', '/agent/my-earnings', '/agent/conversion-report'] as $url) {
        $this->get($url)->assertOk();
    }
    $this->get('/admin')->assertForbidden();
})->with([Roles::SALES_AGENT, Roles::SUPPORT_AGENT]);
