<?php

use App\Filament\Admin\Resources\CommissionRuleResource\Pages\ListCommissionRules;
use App\Models\CommissionEarning;
use App\Models\CommissionRule;
use App\Models\CrmDiscount;
use App\Models\CrmInvoice;
use App\Models\Customer;
use App\Models\LeadAssignment;
use App\Models\LeadContact;
use App\Models\LeadEntry;
use App\Models\LeadSource;
use App\Models\User;
use App\Services\Commission\CommissionRuleResolver;
use App\Services\Commission\CommissionSyncService;
use App\Support\Roles;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

function rule(array $a): CommissionRule
{
    return CommissionRule::create($a + ['name' => 'r', 'rate' => 1]);
}

it('resolves by specificity, then priority, then newest; wildcards match; inactive is ignored', function () {
    [$a, $b, $c] = LeadSource::factory()->count(3)->create()->pluck('id')->all();

    $any = rule(['name' => 'any', 'rate' => 1, 'priority' => 99]);
    $orig = rule(['name' => 'orig', 'original_source_id' => $a]);
    $sold = rule(['name' => 'sold', 'sold_source_id' => $c, 'reengaged_source_id' => $b]);
    $inactive = rule(['name' => 'off', 'original_source_id' => $a, 'sold_source_id' => $c, 'reengaged_source_id' => $b, 'is_active' => false]);

    $r = new CommissionRuleResolver;
    expect($r->resolve($a, $b, $c)->name)->toBe('sold')      // 4 vs 4: priority equal, newest wins
        ->and($r->resolve($a, null, null)->name)->toBe('orig')
        ->and($r->resolve($b, null, null)->name)->toBe('any')  // priority never beats specificity, only wildcards left
        ->and((new CommissionRuleResolver)->resolve($a, null, $c)->name)->toBe('orig');

    $orig->update(['priority' => 5]);
    expect((new CommissionRuleResolver)->resolve($a, $b, $c)->name)->toBe('orig');
});

it('returns null with no matching rule', function () {
    [$a, $b] = LeadSource::factory()->count(2)->create()->pluck('id')->all();
    rule(['original_source_id' => $a]);

    expect((new CommissionRuleResolver)->resolve($b, null, null))->toBeNull();
});

function ruleScenario(int $original, ?int $latest, int $sold): CrmInvoice
{
    $agent = User::factory()->create(['exten' => '107']);
    CrmDiscount::create(['code' => 'vip', 'operatorid' => $agent->id]);
    $buyer = Customer::query()->create(['name' => 'B', 'phone' => '9121234567']);
    $contact = LeadContact::create(['phone' => '9121234567', 'customer_id' => $buyer->id]);

    foreach ([[$original, now()->subDays(5)], [$latest, now()->subDays(3)]] as $i => [$src, $at]) {
        if ($src === null) {
            continue;
        }
        LeadEntry::query()->forceCreate([
            'contact_id' => $contact->id, 'source_id' => $src, 'captured_at' => $at,
            'origin_ref' => "e$i",
        ]);
    }
    LeadAssignment::query()->forceCreate([
        'contact_id' => $contact->id, 'source_id' => $sold, 'operator_id' => $agent->id, 'operator_code' => '107', 'crm_referral_id' => 1,
        'created_at' => now()->subDay(),
    ]);

    return CrmInvoice::query()->create([
        'legacy_id' => 1, 'customer_id' => $buyer->id, 'phone' => '9121234567', 'total' => 1000000,
        'discount' => 'vip', 'status' => 2, 'pay_type' => 2, 'invoice_date' => now(), 'paid_at' => now(),
    ]);
}

it('sync uses the matching rule and stores rule and source ids, else falls back', function () {
    config(['crm.commission.start_at' => now()->subYear()->toDateTimeString()]);
    [$a, $b, $c] = LeadSource::factory()->count(3)->create(['commission_percent' => 5])->pluck('id')->all();
    rule(['name' => 'combo', 'rate' => 9, 'original_source_id' => $a, 'reengaged_source_id' => $b]);
    ruleScenario($a, $b, $c);

    (new CommissionSyncService)->sync();

    $e = CommissionEarning::query()->firstOrFail();
    expect((float) $e->rate)->toBe(9.0)
        ->and($e->commission_rule_id)->toBe(CommissionRule::query()->value('id'))
        ->and([$e->original_source_id, $e->reengaged_source_id, $e->sold_source_id])->toBe([$a, $b, $c]);
});

it('sync falls back to the source rate when no rule matches', function () {
    config(['crm.commission.start_at' => now()->subYear()->toDateTimeString()]);
    [$a, $c] = LeadSource::factory()->count(2)->create(['commission_percent' => 5])->pluck('id')->all();
    rule(['rate' => 9, 'original_source_id' => $c]);
    ruleScenario($a, null, $c);

    // original=$a, reengaged=null (single entry), sold=$c: the rule needs original=$c, no match.
    (new CommissionSyncService)->sync();

    $e = CommissionEarning::query()->firstOrFail();
    expect((float) $e->rate)->toBe(5.0)->and($e->commission_rule_id)->toBeNull()
        ->and($e->reengaged_source_id)->toBeNull();
});

it('simulator action reports the matched rule or the fallback', function () {
    $user = User::factory()->create();
    $user->assignRole(Roles::SALES_MANAGER);
    $user->givePermissionTo('commission.manage');
    $this->actingAs($user);
    [$a] = LeadSource::factory()->count(1)->create()->pluck('id')->all();
    rule(['name' => 'قانون الف', 'rate' => 7, 'original_source_id' => $a]);

    Livewire::test(ListCommissionRules::class)
        ->callAction('simulate', ['original_source_id' => $a])
        ->assertNotified();
    Livewire::test(ListCommissionRules::class)
        ->callAction('simulate', [])
        ->assertNotified();
});
