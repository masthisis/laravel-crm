<?php

use App\Filament\Admin\Resources\UserResource\Pages\ListUsers;
use App\Models\CrmReferral;
use App\Models\LeadContact;
use App\Models\LeadSource;
use App\Models\User;
use App\Services\Leads\LeadCaptureService;
use App\Services\Leads\ReferralService;
use App\Support\Roles;
use Database\Seeders\LeadServiceSourceSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

});

it('blocks panel access for deactivated users while active users pass', function () {
    $agent = User::factory()->create();
    $agent->assignRole(Roles::SALES_AGENT);

    expect($agent->canAccessPanel(filament()->getPanel('agent')))->toBeTrue();

    $agent->update(['is_active' => false]);

    expect($agent->refresh()->canAccessPanel(filament()->getPanel('agent')))->toBeFalse();
});

it('excludes deactivated agents from the shared agent selects', function () {
    $active = User::factory()->create(['name' => 'Active Agent']);
    $active->assignRole(Roles::SALES_AGENT);

    $inactive = User::factory()->create(['name' => 'Gone Agent', 'is_active' => false]);
    $inactive->assignRole(Roles::SALES_AGENT);

    $admin = User::factory()->create(['name' => 'Admin User']);
    $admin->assignRole(Roles::SALES_MANAGER);

    $names = User::activeAgents()->pluck('id');

    expect($names)->toContain($active->id)
        ->and($names)->not->toContain($inactive->id)
        ->and($names)->not->toContain($admin->id);
});

it('cuts a deactivated agent\'s call-app token off the customer lookup', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $manager = User::factory()->create();
    $manager->assignRole(Roles::SALES_MANAGER);
    $agent = User::factory()->create(['exten' => '107']);
    $agent->assignRole(Roles::SALES_AGENT);
    $token = $agent->createToken('desktop')->plainTextToken;

    $this->getJson('/api/pbx/notification?phone=09121234567', ['Authorization' => 'Bearer '.$token])->assertOk();

    Livewire::actingAs($manager)->test(ListUsers::class)->callTableAction('deactivate', $agent->refresh(), data: ['to_operators' => []]);

    expect($agent->refresh()->is_active)->toBeFalse()
        ->and($agent->tokens()->count())->toBe(0);

    // Deactivated any other way (the edit form saves is_active=false): tokens go too.
    $agent->update(['is_active' => true]);
    $agent->createToken('desktop');
    $agent->update(['is_active' => false]);
    expect($agent->tokens()->count())->toBe(0);

    // And a token that survived anyway (a row written behind the model's back) is refused.
    $agent->forceFill(['is_active' => true])->saveQuietly();
    $late = $agent->createToken('desktop')->plainTextToken;
    User::query()->whereKey($agent->id)->update(['is_active' => false]);
    app('auth')->forgetGuards();
    $this->getJson('/api/pbx/notification?phone=09121234567', ['Authorization' => 'Bearer '.$late])->assertForbidden();
});

it('keeps users with assignment history out of a bulk delete', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    (new LeadServiceSourceSeeder)->run();
    $source = LeadSource::query()->where('slug', 'starttraining')->firstOrFail();
    $manager = User::factory()->create();
    $manager->assignRole(Roles::SALES_MANAGER);
    $worked = User::factory()->create(['exten' => '107']);
    $worked->assignRole(Roles::SALES_AGENT);
    $unused = User::factory()->create();

    $entry = app(LeadCaptureService::class)->capture($source, ['phone' => '9121110001', 'origin_ref' => 'a'])->entryId;
    app(ReferralService::class)->assign($source, [$entry], [$worked->id], 'single', null, true);

    Livewire::actingAs($manager)->test(ListUsers::class)->callTableBulkAction('delete', [$worked, $unused]);

    expect(User::query()->whereKey($worked->id)->exists())->toBeTrue()
        ->and(User::query()->whereKey($unused->id)->exists())->toBeFalse();
});

it('releases or hands over a departing agent\'s open referrals', function () {
    (new LeadServiceSourceSeeder)->run();
    $source = LeadSource::query()->where('slug', 'starttraining')->firstOrFail();
    $capture = app(LeadCaptureService::class);
    $referrals = app(ReferralService::class);

    $departing = User::factory()->create(['exten' => '107']);
    $next = User::factory()->create(['exten' => '108']);
    $departing->assignRole(Roles::SALES_AGENT);
    $next->assignRole(Roles::SUPPORT_AGENT);

    $a = $capture->capture($source, ['phone' => '9121110001', 'origin_ref' => 'a'])->entryId;
    $b = $capture->capture($source, ['phone' => '9121110002', 'origin_ref' => 'b'])->entryId;
    $referrals->assign($source, [$a, $b], [$departing->id], 'single', null, true);

    expect($referrals->handOver($departing, [$next->id]))->toBe(2)
        ->and(CrmReferral::query()->where('reagent_code', '107')->where('status', CrmReferral::STATUS_OPEN)->count())->toBe(0)
        ->and(CrmReferral::query()->where('reagent_code', '108')->where('status', CrmReferral::STATUS_OPEN)->count())->toBe(2)
        ->and(LeadContact::query()->where('owner_operator_id', $next->id)->count())->toBe(2);

    // Released: no owner, back to «ارجاع نشده».
    expect($referrals->handOver($next))->toBe(2)
        ->and(LeadContact::query()->whereNull('owner_operator_id')->count())->toBe(2);
});
