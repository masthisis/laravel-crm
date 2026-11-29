<?php

use App\Filament\Agent\Pages\MyReferrals;
use App\Models\CommissionEarning;
use App\Models\CrmInvoice;
use App\Models\CrmLeadType;
use App\Models\CrmOncall;
use App\Models\CrmReferral;
use App\Models\Customer;
use App\Models\LeadContact;
use App\Models\User;
use App\Services\Commission\CommissionSyncService;
use App\Services\Leads\AgentBoardService;
use App\Services\Leads\ReferralService;
use App\Support\Roles;
use Database\Seeders\CrmLookupSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    (new CrmLookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('agent'));
    $this->agent = User::factory()->create(['exten' => '107']);
    $this->agent->assignRole(Roles::SALES_AGENT);
});

function waitRef(string $phone, array $extra = []): CrmReferral
{
    return CrmReferral::query()->create(array_merge([
        'phone' => $phone, 'reagent_code' => '107', 'lead_type' => 'app_moshavare',
        'status' => '1', 'referred_at' => now()->subDay(),
    ], $extra));
}

function waitCols(User $agent): array
{
    return collect(app(AgentBoardService::class)->board($agent)['columns'])->keyBy('key')->all();
}

it('moves a referral into در انتظار پرداخت and refuses a شماره ها row', function () {
    $ref = waitRef('9121110001');
    $oncall = CrmOncall::query()->create(['phone' => '9121110003', 'operator_id' => $this->agent->id, 'queued_at' => now()]);

    Livewire::actingAs($this->agent)->test(MyReferrals::class)
        ->call('moveCard', 'referral', $ref->id, 'waiting')->assertReturned(['ok' => true, 'meta' => '۰ روز'])
        ->call('moveCard', 'oncall', $oncall->id, 'waiting')->assertNotified(AgentBoardService::WHY_ONCALL_WAIT);

    expect($ref->fresh()->stage)->toBe(10)->and($oncall->fresh()->status)->toBeNull();
    $cols = waitCols($this->agent);
    expect($cols['waiting']['count'])->toBe(1)->and($cols['none']['count'])->toBe(1);
});

it('moves a waiting card to خرید when a paid invoice with my code arrives', function () {
    $ref = waitRef('9121110001', ['stage' => 10, 'stage_at' => now()]);
    expect(waitCols($this->agent)['waiting']['count'])->toBe(1);

    CrmInvoice::query()->create(['phone' => '09121110001', 'legacy_id' => 1, 'total' => 5000000, 'status' => 2, 'reagent_code' => '107', 'paid_at' => now()]);

    $cols = waitCols($this->agent);
    expect($cols['waiting']['count'])->toBe(0)->and($cols['bought']['cards'][0]['id'])->toBe($ref->id)
        ->and($cols['bought']['cards'][0]['commission'])->toBe('در انتظار محاسبه');

    CommissionEarning::query()->create(['invoice_id' => $cols['bought']['cards'][0]['invoice']->id, 'discount_code' => '107', 'month' => '1405-09', 'status' => 'ok', 'paid_at' => now(), 'amount' => 200000, 'rate' => 4, 'paid_amount' => 5000000]);
    expect(waitCols($this->agent)['bought']['cards'][0]['commission'])->toBe('۲۰۰,۰۰۰ تومان');
});

it('returns a card waiting more than 14 days to تماس گرفته نشده, lazily and by command', function () {
    $fresh = waitRef('9121110001', ['stage' => 10, 'stage_at' => now()->subDays(13)]);
    $old = waitRef('9121110002', ['stage' => 10, 'stage_at' => now()->subDays(15)]);

    $cols = waitCols($this->agent);
    expect(collect($cols['waiting']['cards'])->pluck('id')->all())->toBe([$fresh->id])
        ->and($cols['waiting']['cards'][0]['waiting_days'])->toBe(13)
        ->and(collect($cols['none']['cards'])->pluck('id')->all())->toBe([$old->id]);

    $this->artisan('crm:expire-waiting')->assertSuccessful();
    expect($old->fresh()->stage)->toBeNull()->and($fresh->fresh()->stage)->toBe(10);
});

it('lands a rejected referral in عدم خرید, newest first, locked', function () {
    $a = waitRef('9121110001');
    $b = waitRef('9121110002');
    app(ReferralService::class)->reject($a->id, '26', 'شماره اشتباه', $this->agent);
    $this->travel(1)->minutes();
    app(ReferralService::class)->reject($b->id, '26', 'شماره اشتباه', $this->agent);

    $lost = waitCols($this->agent)['lost'];
    expect($lost['count'])->toBe(2)->and(collect($lost['cards'])->pluck('id')->all())->toBe([$b->id, $a->id])
        ->and($lost['cards'][0]['lock'])->toBe(AgentBoardService::WHY_CLOSED);
});

it('shows the commission percent on referral cards with a constant query count', function () {
    CrmLeadType::nameOf('-'); // reference data is cached once per process, not per board
    $count = function (int $n) {
        CrmReferral::query()->delete();
        foreach (range(1, $n) as $i) {
            waitRef('91211'.str_pad((string) $i, 5, '0', STR_PAD_LEFT));
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $cols = waitCols($this->agent);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$queries, $cols['none']['cards'][0]['commission']];
    };

    [$few, $pct] = $count(5);
    [$many] = $count(40);

    expect($many)->toBe($few)->and($pct)->toBe('۲٪');
    $html = Livewire::actingAs($this->agent)->test(MyReferrals::class)->html();
    expect($html)->toContain('پورسانت ۲٪')->not->toContain('شماره ها</span>');
});

it('estimates the rate rule > source > lead type > default', function () {
    $sync = app(CommissionSyncService::class);

    expect($sync->estimateRate(null, null, null, null, null))->toBe(2.0)
        ->and($sync->estimateRate(null, null, null, null, 'app_moshavare'))->toBe(CrmLeadType::percentOf('app_moshavare'))
        ->and($sync->estimateRate(null, null, 5, 7.5, 'app_moshavare'))->toBe(7.5)
        ->and($sync->estimateRate(null, null, 5, null, 'app_moshavare'))->toBe(2.0);
});

it('clears a done reminder and its note when the board sets a new follow-up', function () {
    $customer = Customer::factory()->create(['reminder_at' => now()->subDay(), 'reminder_done_at' => now(), 'reminder_note' => 'قبلی']);
    LeadContact::query()->create(['phone' => '9121110001', 'customer_id' => $customer->id]);
    $ref = waitRef('9121110001');

    Livewire::actingAs($this->agent)->test(MyReferrals::class)->call('saveFollowUp', $ref->id, now()->addDay()->format('Y-m-d\TH:i'));

    $customer->refresh();
    expect($customer->reminder_done_at)->toBeNull()->and($customer->reminder_note)->toBeNull();
});
