<?php

use App\Filament\Admin\Pages\SalesSettings;
use App\Models\CrmCodeList;
use App\Models\CrmInvoice;
use App\Models\CrmLeadType;
use App\Models\User;
use App\Services\Commission\CommissionSyncService;
use App\Services\Leads\AgentBoardService;
use App\Support\Roles;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** Lead types and code lists are seeded data: an edit in the panel changes behaviour with no code change. */
it('uses the edited lead-type rate for commission and its name on badges', function () {
    expect(app(CommissionSyncService::class)->estimateRate(null, null, null, null, 'lead_webinar'))->toBe(2.0);

    CrmLeadType::query()->where('slug', 'lead_webinar')->update(['commission_percent' => 3.5, 'name' => 'وبینار رایگان']);
    CrmLeadType::query()->where('slug', 'lead_webinar')->first()->touch(); // saved event clears the cache

    expect(app(CommissionSyncService::class)->estimateRate(null, null, null, null, 'lead_webinar'))->toBe(3.5)
        ->and(CrmLeadType::nameOf('lead_webinar'))->toBe('وبینار رایگان');
});

it('reads code names and rule sets from the lists', function () {
    expect(CrmCodeList::label('order_status', 2))->toBe('پرداخت شده')
        ->and(CrmCodeList::codes('pay_type_failed_checkout'))->toBe([8, 9]);

    CrmCodeList::query()->create(['list' => 'pay_type_failed_checkout', 'code' => '12', 'label' => 'درگاه جدید']);
    $invoice = new CrmInvoice(['status' => CrmInvoice::STATUS_PREPARING, 'pay_type' => 12]);

    expect($invoice->isFailedCheckout())->toBeTrue();
});

it('lets the sales manager set when commission starts and the board days', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));
    $manager = User::factory()->create()->assignRole(Roles::SALES_MANAGER);

    Livewire\Livewire::actingAs($manager)->test(SalesSettings::class)
        ->fillForm(['commission_start_at' => '2026-01-01', 'commission_default_percent' => 2.5, 'waiting_days' => 21, 'waiting_late_days' => 15])
        ->call('save')->assertHasNoFormErrors();

    expect(config('crm.commission.start_at'))->toStartWith('2026-01-01')
        ->and(config('crm.commission.default_percent'))->toBe(2.5)
        ->and(AgentBoardService::waitingDays())->toBe(21);

    $this->actingAs(User::factory()->create()->assignRole(Roles::CRM_MANAGER))
        ->get(SalesSettings::getUrl())->assertForbidden();
});
