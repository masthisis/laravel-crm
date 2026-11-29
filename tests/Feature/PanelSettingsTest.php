<?php

use App\Filament\Admin\Clusters\PanelSettings;
use App\Models\User;
use App\Support\Roles;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    config(['crm.legacy.enabled' => false]);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function settingsUser(string $role): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

const SETTINGS_URLS = ['developer', 'lead-integrations', 'sync-runs'];

it('shows the settings menu item and every technical page to the developer only', function () {
    $this->actingAs(settingsUser(Roles::DEVELOPER));

    expect(PanelSettings::getUrl())->toEndWith('/admin/settings');
    $this->get('/admin')->assertOk()->assertSee('تنظیمات پنل');
    $this->get('/admin/settings')->assertRedirect();
    foreach (SETTINGS_URLS as $slug) {
        $this->get("/admin/settings/{$slug}")->assertOk();
    }
});

it('hides the settings and 403s the pages for both managers', function (string $role) {
    $this->actingAs(settingsUser($role));

    $this->get('/admin')->assertOk()->assertDontSee('تنظیمات پنل');
    $this->get('/admin/settings')->assertForbidden();
    foreach (SETTINGS_URLS as $slug) {
        $this->get("/admin/settings/{$slug}")->assertForbidden();
    }
})->with([Roles::SALES_MANAGER, Roles::CRM_MANAGER]);

it('keeps technical pages in settings and CRM operation pages in the sidebar', function () {
    $this->actingAs(settingsUser(Roles::SALES_MANAGER));

    $labels = collect(Filament::getNavigation())->flatMap(fn ($g) => $g->getItems())->map->getLabel()->all();
    $groups = collect(Filament::getNavigation())->map->getLabel()->all();

    // The one-time imports are the developer's, not the sales team's.
    expect($labels)->not->toContain('اجراهای همگام‌سازی', 'یکپارچه‌سازی‌های منبع', 'تنظیمات پنل', 'ورود اولیه داده‌ها')
        ->and($labels)->toContain('منابع', 'کاربران', 'قوانین پورسانت', 'کدهای تخفیف', 'لینک‌های UTM');
});
