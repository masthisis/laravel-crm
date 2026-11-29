<?php

use App\Filament\Admin\Resources\LeadResource\Pages\ListLeads;
use App\Models\CrmReferral;
use App\Models\LeadContact;
use App\Models\LeadEntry;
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

/** The managers' lead list: open-lead rule, purchase filter and ارجاع (05 §2, §5). */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    (new LeadServiceSourceSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->manager = User::factory()->create();
    $this->manager->assignRole(Roles::CRM_MANAGER);
    $this->agent = User::factory()->create(['exten' => '107']);
    $this->agent->assignRole(Roles::SALES_AGENT);

    $source = LeadSource::query()->where('slug', 'starttraining')->firstOrFail();
    $capture = app(LeadCaptureService::class);
    $this->open = LeadEntry::query()->findOrFail($capture->capture($source, ['phone' => '9121110001', 'name' => 'Open Lead', 'origin_ref' => 'o'])->entryId);
    $this->referred = LeadEntry::query()->findOrFail($capture->capture($source, ['phone' => '9121110002', 'name' => 'Referred Lead', 'origin_ref' => 'r'])->entryId);
    app(ReferralService::class)->assign($source, [$this->referred->id], [$this->agent->id], 'single', null, true);
});

it('lists only open leads by default and all of them without the filter', function () {
    Livewire::actingAs($this->manager)->test(ListLeads::class)
        ->assertCanSeeTableRecords([$this->open])
        ->assertCanNotSeeTableRecords([$this->referred])
        ->removeTableFilter('open')
        ->assertCanSeeTableRecords([$this->open, $this->referred]);
});

it('filters by what the lead bought', function () {
    LeadContact::query()->whereKey($this->open->contact_id)->update(['paid_orders_count' => 2]);

    Livewire::actingAs($this->manager)->test(ListLeads::class)
        ->filterTable('purchased', true)->assertCanSeeTableRecords([$this->open])
        ->filterTable('purchased', false)->assertCanNotSeeTableRecords([$this->open]);
});

it('refers selected leads to an agent from the list', function () {
    Livewire::actingAs($this->manager)->test(ListLeads::class)
        ->callTableBulkAction('refer', [$this->open], ['operators' => [$this->agent->id]]);

    expect(CrmReferral::query()->where('phone', '9121110001')->where('reagent_code', '107')->exists())->toBeTrue();
});

it('adds a «لید جدید» into an existing source', function () {
    Livewire::actingAs($this->manager)->test(ListLeads::class)
        ->callAction('newLead', ['source_id' => LeadSource::query()->where('slug', 'lead_from_admin')->value('id'), 'phone' => '09123334444', 'name' => 'Manual']);

    expect(LeadContact::query()->where('phone', '9123334444')->exists())->toBeTrue();
});
