<?php

use App\Filament\Admin\Pages\CommissionManager;
use App\Filament\Admin\Pages\ImportLeads;
use App\Filament\Admin\Resources\LeadResource;
use App\Filament\Admin\Resources\LeadSourceResource;
use App\Filament\Admin\Resources\UserResource;
use App\Filament\Admin\Widgets\AgentPerformanceWidget;
use App\Filament\Admin\Widgets\StatsOverviewWidget;
use App\Filament\Agent\Pages\MyEarnings;
use App\Filament\Agent\Widgets\AgentStatsWidget;
use App\Models\CommissionEarning;
use App\Models\User;
use App\Support\Jalali;
use App\Support\Persian;
use App\Support\Roles;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/** The four roles against the screens, and where money may appear. */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->make = function (string $role, array $attrs = []): User {
        $u = User::factory()->create($attrs);
        $u->assignRole($role);

        return $u;
    };
    $this->agent = ($this->make)(Roles::SALES_AGENT, ['name' => 'Agent 107', 'exten' => '107']);
    $this->other = ($this->make)(Roles::SUPPORT_AGENT, ['name' => 'Agent 108', 'exten' => '108']);
    foreach ([[1, $this->agent, 1_000_000], [2, $this->other, 4_000_000]] as [$invoice, $who, $paid]) {
        CommissionEarning::query()->create(['invoice_id' => $invoice, 'agent_id' => $who->id, 'discount_code' => 'vip', 'source_name' => 'درخواست مشاوره',
            'rate' => 5, 'paid_amount' => $paid, 'amount' => $paid / 20, 'paid_at' => now(), 'month' => Jalali::monthKey(now()), 'status' => 'ok']);
    }
});

it('gives each manager only their screens', function () {
    $sales = ($this->make)(Roles::SALES_MANAGER);
    $crm = ($this->make)(Roles::CRM_MANAGER);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->actingAs($crm);
    expect(LeadResource::canViewAny())->toBeTrue()
        ->and(ImportLeads::canAccess())->toBeTrue()
        ->and(CommissionManager::canAccess())->toBeFalse()
        ->and(LeadSourceResource::canViewAny())->toBeFalse()
        ->and(UserResource::canViewAny())->toBeFalse();

    $this->actingAs($sales);
    expect(CommissionManager::canAccess())->toBeTrue()
        ->and(LeadSourceResource::canViewAny())->toBeTrue()
        ->and(UserResource::canViewAny())->toBeTrue();
});

it('shows agent money to the sales manager only, with the sum of agents', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::actingAs(($this->make)(Roles::SALES_MANAGER))->test(AgentPerformanceWidget::class)
        ->assertSee(Persian::toman(4_000_000))->assertSee('جمع کل')->assertSee(Persian::toman(5_000_000));

    Livewire::actingAs(($this->make)(Roles::CRM_MANAGER))->test(AgentPerformanceWidget::class)
        ->assertSee('Agent 107')->assertDontSee(Persian::toman(4_000_000))->assertDontSee('جمع کل');

    Livewire::actingAs(($this->make)(Roles::CRM_MANAGER))->test(StatsOverviewWidget::class)
        ->assertDontSee('درآمد')->assertDontSee('تومان');
});

it('shows an agent only their own sales and commission', function () {
    Filament::setCurrentPanel(Filament::getPanel('agent'));

    Livewire::actingAs($this->agent)->test(MyEarnings::class)
        ->assertSee(Persian::toman(1_000_000))->assertDontSee(Persian::toman(4_000_000));
    Livewire::actingAs($this->agent)->test(AgentStatsWidget::class)
        ->assertSee(Persian::toman(1_000_000))->assertDontSee(Persian::toman(5_000_000));
});
