<?php

use App\Filament\Agent\Pages\MyReferrals;
use App\Models\CrmCodeList;
use App\Models\CrmInvoice;
use App\Models\CrmOncall;
use App\Models\CrmReferral;
use App\Models\Customer;
use App\Models\LeadAssignment;
use App\Models\LeadContact;
use App\Models\User;
use App\Services\Leads\AgentBoardService;
use App\Support\Roles;
use Database\Seeders\CrmLookupSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    (new CrmLookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('agent'));
    $this->agent = User::factory()->create(['exten' => '107']);
    $this->agent->assignRole(Roles::SALES_AGENT);
    $this->other = User::factory()->create(['exten' => '109']);
    $this->other->assignRole(Roles::SALES_AGENT);
});

function boardReferral(string $phone, string $exten = '107', array $extra = []): CrmReferral
{
    return CrmReferral::query()->create(array_merge([
        'phone' => $phone, 'reagent_code' => $exten, 'lead_type' => 'app_moshavare',
        'status' => '1', 'referred_at' => now()->subDay(), 'name' => 'نام '.$phone,
    ], $extra));
}

function boardColumns(User $agent): array
{
    return collect(app(AgentBoardService::class)->board($agent)['columns'])->keyBy('key')->all();
}

it('shows only my own cards', function () {
    boardReferral('9121110001');
    boardReferral('9121110002', '109');
    CrmOncall::query()->create(['phone' => '9121110003', 'operator_id' => $this->agent->id, 'queued_at' => now()]);
    CrmOncall::query()->create(['phone' => '9121110004', 'operator_id' => $this->other->id, 'queued_at' => now()]);

    $cols = boardColumns($this->agent);

    expect($cols['none']['count'])->toBe(2)
        ->and(collect($cols['none']['cards'])->pluck('phone')->sort()->values()->all())->toBe(['9121110001', '9121110003']);
});

it('moves a card and records the stage', function () {
    $ref = boardReferral('9121110001');
    Livewire::actingAs($this->agent)->test(MyReferrals::class)->call('moveCard', 'referral', $ref->id, '2');

    expect($ref->fresh()->stage)->toBe(2)->and($ref->fresh()->stage_at)->not->toBeNull();

    $oncall = CrmOncall::query()->create(['phone' => '9121110003', 'operator_id' => $this->agent->id, 'queued_at' => now()]);
    Livewire::actingAs($this->agent)->test(MyReferrals::class)->call('moveCard', 'oncall', $oncall->id, '1');
    expect($oncall->fresh()->status)->toBe(1);
});

it('refuses to move a card into خرید', function () {
    $ref = boardReferral('9121110001');
    Livewire::actingAs($this->agent)->test(MyReferrals::class)->call('moveCard', 'referral', $ref->id, 'bought')->assertNotified();

    expect($ref->fresh()->stage)->toBeNull();
});

it('requires a follow-up date and saves it with the customer reminder', function () {
    $customer = Customer::factory()->create();
    LeadContact::query()->create(['phone' => '9121110001', 'customer_id' => $customer->id]);
    $ref = boardReferral('9121110001');

    // The move itself only asks for the date; nothing is saved until a date arrives.
    $page = Livewire::actingAs($this->agent)->test(MyReferrals::class)->call('moveCard', 'referral', $ref->id, '3');
    $page->assertReturned(['ok' => false, 'ask' => 'follow']);
    expect($ref->fresh()->stage)->toBeNull();

    $page->call('saveFollowUp', $ref->id, '')->assertNotified('تاریخ یاداوری را وارد کنید');
    expect($ref->fresh()->stage)->toBeNull();

    $page->call('saveFollowUp', $ref->id, now()->addDay()->format('Y-m-d\TH:i'));
    expect($ref->fresh()->stage)->toBe(3)->and($ref->fresh()->follow_up_at)->not->toBeNull()
        ->and($customer->fresh()->reminder_operator_id)->toBe($this->agent->id);
});

it('announces a board follow-up once, and drops its reminder when the card leaves follow-up', function () {
    $customer = Customer::factory()->create(['phone' => '9121110001']);
    LeadContact::query()->create(['phone' => '9121110001', 'customer_id' => $customer->id]);
    $ref = boardReferral('9121110001');
    $page = Livewire::actingAs($this->agent)->test(MyReferrals::class);

    // Due now: the referral follow-up and the customer reminder it wrote are one reminder for the agent.
    $page->call('saveFollowUp', $ref->id, now()->subMinute()->format('Y-m-d H:i:s'));
    $this->artisan('crm:notify-due-reminders')->assertSuccessful();
    expect($this->agent->notifications()->count())->toBe(1);

    // A new follow-up, then the card moves on: the customer reminder must not fire on its own.
    $page->call('saveFollowUp', $ref->id, now()->addHour()->format('Y-m-d H:i:s'));
    $page->call('moveCard', 'referral', $ref->id, '2');
    expect($customer->fresh()->reminder_done_at)->not->toBeNull();
});

it('refuses «عدم خرید» once the lead has paid, even from an already open dialog', function () {
    $ref = boardReferral('9121110001');
    CrmInvoice::query()->create(['phone' => '09121110001', 'legacy_id' => 1, 'total' => 5000000, 'status' => 2, 'reagent_code' => '107', 'paid_at' => now()]);

    Livewire::actingAs($this->agent)->test(MyReferrals::class)
        ->call('confirmReject', $ref->id, '26', 'عدم صلاحیت')
        ->assertReturned(['ok' => false])->assertNotified(AgentBoardService::WHY_BOUGHT);

    expect($ref->fresh()->status)->toBe('1');
});

it('keeps call-queue cards in a column full of referrals', function () {
    foreach (range(1, AgentBoardService::LIMIT) as $i) {
        boardReferral('91211'.str_pad((string) $i, 5, '0', STR_PAD_LEFT), extra: ['referred_at' => now()->subDays(3)]);
    }
    CrmOncall::query()->create(['phone' => '9129990000', 'operator_id' => $this->agent->id, 'queued_at' => now()]);

    $cards = collect(boardColumns($this->agent)['none']['cards']);

    expect($cards)->toHaveCount(AgentBoardService::LIMIT)
        ->and($cards->first()['type'])->toBe('oncall'); // the newest card, not cut off behind 50 older referrals
});

it('rejects a lead with a due follow-up and its customer reminder goes with it', function () {
    $customer = Customer::factory()->create(['phone' => '9121110001']);
    LeadContact::query()->create(['phone' => '9121110001', 'customer_id' => $customer->id]);
    $ref = boardReferral('9121110001');
    Livewire::actingAs($this->agent)->test(MyReferrals::class)
        ->call('saveFollowUp', $ref->id, now()->addHour()->format('Y-m-d H:i:s'))
        ->call('confirmReject', $ref->id, '26', 'عدم صلاحیت')->assertReturned(['ok' => true]);

    expect($customer->fresh()->reminder_done_at)->not->toBeNull();
});

it('offers and accepts only the reject choices of the editable lists', function () {
    $ref = boardReferral('9121110001');
    CrmCodeList::query()->create(['list' => 'reject_reason', 'code' => 'قیمت بالا', 'label' => 'قیمت بالا']);

    $page = Livewire::actingAs($this->agent)->test(MyReferrals::class)->assertSeeHtml('<option value="قیمت بالا">');
    $page->call('confirmReject', $ref->id, '26', 'هر متنی')->assertReturned(['ok' => false]);
    $page->call('confirmReject', $ref->id, '999', 'قیمت بالا')->assertReturned(['ok' => false]);
    expect($ref->fresh()->status)->toBe('1');

    $page->call('confirmReject', $ref->id, '62,63,64', 'قیمت بالا')->assertReturned(['ok' => true]);
    expect($ref->fresh())->course->toBe('62,63,64')->agent_description->toBe('قیمت بالا');
});

it('lifts a column cap by another 500 on each «نمایش همه»', function () {
    $caps = fn (array $expanded) => collect(app(AgentBoardService::class)->board($this->agent, expanded: $expanded)['columns'])->keyBy('key')['none']['cap'];

    expect($caps([]))->toBe(AgentBoardService::LIMIT)
        ->and($caps(['none']))->toBe(500)
        ->and($caps(['none', 'none']))->toBe(1000);
});

it('closes the referral through the reject dialog', function () {
    $ref = boardReferral('9121110001');
    LeadAssignment::query()->create(['contact_id' => 1, 'operator_id' => $this->agent->id, 'operator_code' => '107', 'crm_referral_id' => $ref->id]);

    Livewire::actingAs($this->agent)->test(MyReferrals::class)
        ->call('moveCard', 'referral', $ref->id, 'lost')->assertReturned(['ok' => false, 'ask' => 'reject'])
        ->call('confirmReject', $ref->id, '26', 'شماره اشتباه')->assertReturned(['ok' => true]);

    expect($ref->fresh()->status)->toBe('2');
    $cols = boardColumns($this->agent);
    expect($cols['lost']['count'])->toBe(1)->and($cols['none']['count'])->toBe(0);
});

it('lists a referral with a later paid invoice of mine under خرید', function () {
    $ref = boardReferral('9121110001');
    boardReferral('9121110002');
    CrmInvoice::query()->create(['phone' => '09121110001', 'legacy_id' => 1, 'total' => 5000000, 'status' => 2, 'reagent_code' => '107', 'paid_at' => now()]);
    // Someone else's sale and an unpaid one do not count.
    CrmInvoice::query()->create(['phone' => '09121110002', 'legacy_id' => 2, 'total' => 1, 'status' => 2, 'reagent_code' => '109', 'paid_at' => now()]);

    $cols = boardColumns($this->agent);

    expect($cols['bought']['count'])->toBe(1)
        ->and($cols['bought']['cards'][0]['id'])->toBe($ref->id)
        ->and($cols['bought']['cards'][0]['invoice']->total)->toBe(5000000)
        ->and($cols['none']['count'])->toBe(1);
});

it('does not let an agent move or reject another agent card', function () {
    $theirs = boardReferral('9121110002', '109');
    $oncall = CrmOncall::query()->create(['phone' => '9121110004', 'operator_id' => $this->other->id, 'queued_at' => now()]);

    Livewire::actingAs($this->agent)->test(MyReferrals::class)
        ->call('moveCard', 'referral', $theirs->id, '1')->assertNotified()
        ->call('moveCard', 'oncall', $oncall->id, '1')
        ->call('confirmReject', $theirs->id, '26', 'شماره اشتباه')->assertReturned(['ok' => false]);

    expect($theirs->fresh()->stage)->toBeNull()->and($oncall->fresh()->status)->toBeNull();
});

it('answers a move with a tiny result instead of re-rendering the board', function () {
    $ref = boardReferral('9121110001');
    boardReferral('9121110002');
    boardReferral('9121110003');

    $page = Livewire::actingAs($this->agent)->test(MyReferrals::class)->call('moveCard', 'referral', $ref->id, '2');

    // Renderless: the response carries the return value and no component HTML.
    $page->assertReturned(['ok' => true, 'meta' => null]);
    expect($page->effects['html'] ?? null)->toBeNull();
});

it('creates the customer on first use when noting an unknown number from the board', function () {
    $ref = boardReferral('9121110001');
    expect(Customer::query()->where('phone', '9121110001')->exists())->toBeFalse();

    Livewire::actingAs($this->agent)->test(MyReferrals::class)
        ->call('saveNote', 'referral', $ref->id, 'اولین تماس', 'علاقه‌مند است')->assertReturned(['ok' => true, 'note' => null]);

    expect(Customer::query()->where('phone', '9121110001')->value('is_crm_created'))->toBeTrue();
});

it('keeps a card light: no per-card dropdown or inline icon sets in the page', function () {
    foreach (range(1, 30) as $i) {
        boardReferral('91211'.str_pad((string) $i, 5, '0', STR_PAD_LEFT));
    }

    $html = Livewire::actingAs($this->agent)->test(MyReferrals::class)->html();

    expect(substr_count($html, 'data-act="move"'))->toBe(30)
        ->and(substr_count($html, 'fi-dropdown'))->toBeLessThan(5)  // none per card
        ->and(strlen($html) / 30)->toBeLessThan(6000);              // the old board cost ~12,700 bytes a card
});
