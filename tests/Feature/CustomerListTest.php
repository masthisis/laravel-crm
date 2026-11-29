<?php

use App\Filament\Admin\Pages\CustomerFile as AdminCustomerFile;
use App\Filament\Admin\Resources\CustomerResource\Pages\ListCustomers as AdminList;
use App\Filament\Agent\Pages\CustomerFile as AgentCustomerFile;
use App\Filament\Agent\Resources\CustomerResource\Pages\ListCustomers as AgentList;
use App\Models\CrmInvoice;
use App\Models\Customer;
use App\Models\LeadContact;
use App\Models\User;
use App\Support\Roles;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/** The browsable customer list in both panels (owner = the agent on the lead contact). */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->manager = User::factory()->create()->assignRole(Roles::CRM_MANAGER);
    $this->agent = User::factory()->create(['exten' => '107'])->assignRole(Roles::SALES_AGENT);
    $this->other = User::factory()->create(['exten' => '108'])->assignRole(Roles::SALES_AGENT);

    $this->mine = Customer::factory()->create(['name' => 'Maryam Rahimi', 'phone' => '09121112223', 'reminder_at' => now()->addDay()]);
    $this->theirs = Customer::factory()->create(['name' => 'Ali Karimi', 'phone' => '09133334444']);
    LeadContact::query()->create(['phone' => '9121112223', 'customer_id' => $this->mine->id, 'owner_operator_id' => $this->agent->id]);
    LeadContact::query()->create(['phone' => '9133334444', 'customer_id' => $this->theirs->id, 'owner_operator_id' => $this->other->id]);
});

it('shows every customer to an admin role and filters by owner and reminder', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::actingAs($this->manager)->test(AdminList::class)
        ->assertCanSeeTableRecords([$this->mine, $this->theirs])
        ->filterTable('owner', $this->other->id)->assertCanSeeTableRecords([$this->theirs])->assertCanNotSeeTableRecords([$this->mine])
        ->resetTableFilters()
        ->filterTable('has_reminder', true)->assertCanSeeTableRecords([$this->mine])->assertCanNotSeeTableRecords([$this->theirs]);
});

it('searches by name and phone', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::actingAs($this->manager)->test(AdminList::class)
        ->searchTable('Karimi')->assertCanSeeTableRecords([$this->theirs])->assertCanNotSeeTableRecords([$this->mine])
        ->searchTable('9121112223')->assertCanSeeTableRecords([$this->mine])->assertCanNotSeeTableRecords([$this->theirs]);
});

it('shows the last paid purchase and links to the customer file', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    CrmInvoice::query()->create(['legacy_id' => 1, 'customer_id' => $this->mine->id, 'status' => CrmInvoice::STATUS_PAID, 'paid_at' => '2026-10-01 10:00:00']);
    CrmInvoice::query()->create(['legacy_id' => 2, 'customer_id' => $this->mine->id, 'status' => CrmInvoice::STATUS_UNPAID, 'paid_at' => '2026-11-01 10:00:00']);

    Livewire::actingAs($this->manager)->test(AdminList::class)
        ->assertSee('1405/07/09')
        ->assertTableActionHasUrl('file', AdminCustomerFile::getUrl(['user' => $this->mine->id]), $this->mine);
});

it('shows an agent only their own customers and opens the agent file', function () {
    Filament::setCurrentPanel(Filament::getPanel('agent'));

    Livewire::actingAs($this->agent)->test(AgentList::class)
        ->assertCanSeeTableRecords([$this->mine])
        ->assertCanNotSeeTableRecords([$this->theirs])
        ->assertTableActionHasUrl('file', AgentCustomerFile::getUrl(['user' => $this->mine->id]), $this->mine);
});

it('refuses roles without customers.view', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $nobody = User::factory()->create();

    Livewire::actingAs($nobody)->test(AdminList::class)->assertForbidden();
});
