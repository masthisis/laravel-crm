<?php

use App\Filament\Agent\Widgets\MyDashboardTables;
use App\Models\CrmInvoice;
use App\Models\User;
use App\Support\Roles;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('lists the agent\'s unpaid invoices even behind many newer invoices of other agents', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Filament::setCurrentPanel(Filament::getPanel('agent'));
    $agent = User::factory()->create(['exten' => '118'])->assignRole(Roles::SALES_AGENT);
    CrmInvoice::query()->create(['legacy_id' => 1, 'tracking_code' => 5501, 'total' => 1000, 'discount' => 'vip118', 'status' => CrmInvoice::STATUS_UNPAID, 'invoice_date' => now()]);
    foreach (range(2, 260) as $id) {
        CrmInvoice::query()->create(['legacy_id' => $id, 'total' => 1, 'reagent_code' => '107', 'status' => CrmInvoice::STATUS_UNPAID, 'invoice_date' => now()]);
    }
    CrmInvoice::query()->create(['legacy_id' => 999, 'total' => 1, 'discount' => 'x1180', 'status' => CrmInvoice::STATUS_UNPAID, 'invoice_date' => now()]); // ends in 1180, not 118

    $rows = Livewire::actingAs($agent)->test(MyDashboardTables::class, ['panel' => 'invoices'])->instance()->rows();

    expect(array_column($rows, 'tracking'))->toBe([5501]);
});
