<?php

use App\Models\User;
use App\Support\Roles;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

function userWithRole(string $role): User
{
    $user = User::create(['name' => $role, 'email' => $role.'@example.com', 'password' => 'password']);
    $user->assignRole($role);

    return $user;
}

it('lets both managers into the admin panel only', function (string $role) {
    $user = userWithRole($role);

    expect($user->canAccessPanel(Filament::getPanel('admin')))->toBeTrue()
        ->and($user->canAccessPanel(Filament::getPanel('agent')))->toBeFalse();
})->with([Roles::SALES_MANAGER, Roles::CRM_MANAGER]);

it('lets both agent roles into the agent panel only', function (string $role) {
    $user = userWithRole($role);

    expect($user->canAccessPanel(Filament::getPanel('agent')))->toBeTrue()
        ->and($user->canAccessPanel(Filament::getPanel('admin')))->toBeFalse();
})->with([Roles::SALES_AGENT, Roles::SUPPORT_AGENT]);

it('gives the support agent exactly the sales agent permissions', function () {
    expect(userWithRole(Roles::SUPPORT_AGENT)->getAllPermissions()->pluck('name')->sort()->values()->all())
        ->toBe(userWithRole(Roles::SALES_AGENT)->getAllPermissions()->pluck('name')->sort()->values()->all());
});

it('keeps sources, commission and money with the sales manager only', function () {
    $sales = userWithRole(Roles::SALES_MANAGER);
    $crm = userWithRole(Roles::CRM_MANAGER);

    foreach (['sources.manage', 'commission.manage', 'analytics.sales_all', 'users.manage'] as $permission) {
        expect($sales->can($permission))->toBeTrue()
            ->and($crm->can($permission))->toBeFalse();
    }

    foreach (['leads.create', 'leads.import', 'leads.assign', 'analytics.conversion'] as $permission) {
        expect($crm->can($permission))->toBeTrue();
    }
});
