<?php

use App\Filament\Admin\Pages\ConversionReport;
use App\Filament\Agent\Pages\ConversionReport as AgentConversionReport;
use App\Models\CrmInvoice;
use App\Models\CrmReferral;
use App\Models\Customer;
use App\Models\LeadAssignment;
use App\Models\LeadContact;
use App\Models\LeadSource;
use App\Models\User;
use App\Services\Leads\ConversionReportService;
use App\Support\Roles;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/** Conversion report grouped by lead source («منبع لید»). */
function referTo(User $agent, ?LeadSource $source, string $phone, bool $buys, ?string $leadType = null): void
{
    $contact = LeadContact::create(['phone' => $phone, 'name' => $phone]);
    $referral = CrmReferral::create([
        'name' => $phone, 'reagent_code' => $agent->exten, 'phone' => $phone,
        'lead_type' => $leadType ?? $source?->crm_lead_type ?? 'lead_from_admin', 'status' => CrmReferral::STATUS_OPEN,
        'source_id' => $source?->id, 'referred_at' => now()->subDay(),
    ]);
    $assignment = LeadAssignment::create([
        'contact_id' => $contact->id, 'source_id' => $source?->id, 'operator_id' => $agent->id,
        'operator_code' => $agent->exten, 'crm_lead_type' => $leadType ?? $source?->crm_lead_type,
        'crm_referral_id' => $referral->id,
    ]);
    $assignment->forceFill(['created_at' => now()->subDay()])->save();
    if ($buys) {
        $customer = Customer::query()->create(['name' => $phone, 'phone' => $phone]);
        $contact->update(['customer_id' => $customer->id]);
        CrmInvoice::query()->create(['legacy_id' => (int) $phone, 'customer_id' => $customer->id, 'phone' => $phone, 'total' => 1, 'status' => CrmInvoice::STATUS_PAID, 'invoice_date' => now(), 'paid_at' => now()]);
    }
}

function runReport(string $grouping, ?int $operatorId = null): array
{
    $range = ['from' => now()->subDays(7)->startOfDay(), 'to' => now()->endOfDay()];

    return app(ConversionReportService::class)->report($range, $range, ['kind' => 'order'], 'history', $grouping, $operatorId);
}

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->a = User::factory()->create(['name' => 'Agent A', 'exten' => '107']);
    $this->b = User::factory()->create(['name' => 'Agent B', 'exten' => '109']);
    $this->s1 = LeadSource::factory()->create(['name' => 'Src One', 'crm_lead_type' => 'lead_webinar', 'color' => '#F59E0B']);
    $this->s2 = LeadSource::factory()->create(['name' => 'Src Two', 'crm_lead_type' => 'app_moshavare']);
    LeadSource::factory()->create(['name' => 'Src Empty', 'crm_lead_type' => 'cryptopumpt_link']);

    referTo($this->a, $this->s1, '9121000001', true);
    referTo($this->a, $this->s1, '9121000002', false);
    referTo($this->b, $this->s2, '9121000003', true);
    referTo($this->b, null, '9121000004', false, 'lead_webinar'); // legacy row: mapped to Src One via lead_type
    referTo($this->b, null, '9121000005', true, 'app_not_pay');  // legacy row: unmapped lead_type
    referTo($this->b, null, '9121000006', false, null);          // no source at all
});

it('groups by source, sums to the agent totals and omits sources without referrals', function () {
    $bySource = collect(runReport('source'))->keyBy('label');
    $byAgent = runReport('agent');

    expect($bySource['Src One']['referred'])->toBe(3)
        ->and($bySource['Src One']['converted'])->toBe(1)
        ->and($bySource['Src One']['rate'])->toBe(33.3)
        ->and($bySource['Src One']['color'])->toBe('#F59E0B')
        ->and($bySource['Src Two']['converted'])->toBe(1)
        ->and($bySource->has('Src Empty'))->toBeFalse()
        ->and($bySource->has('بدون منبع'))->toBeTrue()
        ->and($bySource['پرداخت نشده اپلیکیشن']['converted'])->toBe(1)
        ->and(array_sum(array_column($bySource->all(), 'referred')))->toBe(array_sum(array_column($byAgent, 'referred')))
        ->and(array_sum(array_column($bySource->all(), 'converted')))->toBe(array_sum(array_column($byAgent, 'converted')));
});

it('splits each source by agent', function () {
    $rows = collect(runReport('source_agent'))->keyBy('label');

    expect($rows['Src One — Agent A']['referred'])->toBe(2)
        ->and($rows['Src One — Agent B']['referred'])->toBe(1)
        ->and(array_sum(array_column($rows->all(), 'referred')))->toBe(6);
});

it('scopes the agent report to the agent own referrals', function () {
    $rows = runReport('source', $this->a->id);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['label'])->toBe('Src One')
        ->and($rows[0]['referred'])->toBe(2);
});

it('renders the by-source table in both panels and prints the empty state', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $manager = User::factory()->create();
    $manager->assignRole(Roles::SALES_MANAGER);

    Livewire::actingAs($manager)->test(ConversionReport::class)
        ->set('grouping', 'source')->call('calculate')
        ->assertSee('Src One')->assertSee('جمع کل')->assertSee('منبع لید');

    Livewire::actingAs($manager)->test(ConversionReport::class)
        ->set('referral_from', now()->addYear()->toDateString())->set('referral_to', now()->addYear()->toDateString())
        ->set('grouping', 'source')->call('calculate')
        ->assertSee('داده‌ای یافت نشد.');

    Filament::setCurrentPanel(Filament::getPanel('agent'));
    $this->a->assignRole(Roles::SALES_AGENT);
    Livewire::actingAs($this->a)->test(AgentConversionReport::class)
        ->set('referral_from', now()->subDays(7)->toDateString())
        ->set('grouping', 'source')->call('calculate')
        ->assertSee('Src One')->assertDontSee('Src Two')->assertDontSee('Agent B');
});
