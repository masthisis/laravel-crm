<?php

use App\Models\CommissionEarning;
use App\Models\CommissionPayout;
use App\Models\CrmDiscount;
use App\Models\CrmInvoice;
use App\Models\Customer;
use App\Models\LeadContact;
use App\Models\LeadEntry;
use App\Models\LeadSource;
use App\Models\User;
use App\Services\Commission\AgentSalesReport;
use App\Services\Commission\CommissionRuleResolver;
use App\Services\Commission\CommissionSyncService;
use App\Services\Leads\LeadCaptureService;
use App\Services\Leads\LegacyUserLinker;
use App\Services\Leads\ReferralService;
use App\Support\Jalali;
use App\Support\Roles;
use Database\Seeders\LeadServiceSourceSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/** Commission (09): earnings, review, payouts, and the agent sales report built on them. */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    (new LeadServiceSourceSeeder)->run();
});

function seedEarningScenario(): array
{
    $agent = User::factory()->create(['name' => 'Agent 107', 'exten' => '107']);
    $agent->assignRole(Roles::SALES_AGENT);
    CrmDiscount::create(['code' => 'vip107', 'operatorid' => $agent->id]);

    $buyer = Customer::query()->create(['name' => 'Buyer', 'phone' => '9121234567']);
    $contact = LeadContact::create(['phone' => '9121234567', 'customer_id' => $buyer->id]);
    $source = LeadSource::query()->where('slug', 'starttraining')->first();
    $source->update(['commission_percent' => 5]);

    $entry = (new LeadCaptureService(new LegacyUserLinker))->capture('starttraining', ['phone' => '9121234567', 'name' => 'Buyer', 'origin_ref' => 'c1']);
    $referral = app(ReferralService::class)->assignOne($source, LeadEntry::query()->findOrFail($entry->entryId), $agent, 'single', null, null);

    $invoice = CrmInvoice::query()->create([
        'legacy_id' => 9001, 'customer_id' => $buyer->id, 'phone' => '9121234567',
        'total' => 2000000, 'discount' => 'VIP107', 'status' => 2, 'pay_type' => 2,
        'invoice_date' => now(), 'paid_at' => now()->addMinutes(1),
    ]);

    return [$agent, $buyer, $source, $invoice, $referral];
}

it('pays the discount-code owner at the assignment source rate', function () {
    config(['crm.commission.start_at' => now()->subDay()->toDateTimeString()]);
    [$agent, $buyer, $source, $invoice, $referral] = seedEarningScenario();

    $result = (new CommissionSyncService)->sync();

    expect($result['processed'])->toBe(1);

    $earning = CommissionEarning::query()->firstOrFail();
    expect($earning->agent_id)->toBe($agent->id)
        ->and((float) $earning->rate)->toBe(5.0)           // source rate (5 %) beats the PRD default
        ->and($earning->paid_amount)->toBe(2000000)
        ->and($earning->amount)->toBe(100000)
        ->and($earning->status)->toBe('ok')
        ->and($earning->discount_code)->toBe('VIP107') // exact code kept for audit
        ->and($earning->month)->toBe(Jalali::monthKey(now()))
        ->and($earning->assignment_id)->toBe($referral->assignment()->first()->id);
});

it('attributes a sale to the sources seen by its payment, not to a later comeback', function () {
    $capture = new LeadCaptureService(new LegacyUserLinker);
    $capture->capture('starttraining', ['phone' => '9127778888', 'origin_ref' => 'first', 'captured_at' => '2026-10-01 10:00:00']);
    $capture->capture('requestcall', ['phone' => '9127778888', 'origin_ref' => 'later', 'captured_at' => '2026-10-20 10:00:00']);
    $contactId = LeadContact::query()->where('phone', '9127778888')->value('id');
    $start = LeadSource::query()->where('slug', 'starttraining')->value('id');
    $later = LeadSource::query()->where('slug', 'requestcall')->value('id');
    $resolver = new CommissionRuleResolver;

    expect($resolver->entrySources($contactId, Carbon::parse('2026-10-10')))->toBe([$start, null])
        ->and($resolver->entrySources($contactId))->toBe([$start, $later]);
});

it('marks ambiguous discount codes for review with no agent', function () {
    config(['crm.commission.start_at' => now()->subDay()->toDateTimeString()]);
    [$agent, $buyer, $source, $invoice, $referral] = seedEarningScenario();

    // The same code is owned by two operators → review.
    $other = User::factory()->create(['exten' => '109']);
    CrmDiscount::create(['code' => 'vip107', 'operatorid' => $other->id]);

    (new CommissionSyncService)->sync();

    $earning = CommissionEarning::query()->firstOrFail();
    expect($earning->agent_id)->toBeNull()
        ->and($earning->status)->toBe('review')
        ->and($earning->amount)->toBe(100000); // amount still computed
});

it('inserts nothing for purchases without an agent code', function () {
    $buyer = Customer::query()->create(['name' => 'Buyer', 'phone' => '9121234567']);

    CrmInvoice::query()->create([
        'legacy_id' => 9002, 'customer_id' => $buyer->id,
        'total' => 500000, 'discount' => null, 'status' => 2,
        'invoice_date' => now(), 'paid_at' => now(),
    ]);

    expect((new CommissionSyncService)->sync()['processed'])->toBe(0)
        ->and(CommissionEarning::query()->count())->toBe(0);
});

it('never records the same invoice twice', function () {
    config(['crm.commission.start_at' => now()->subDay()->toDateTimeString()]);
    seedEarningScenario();
    $service = new CommissionSyncService;

    $service->sync();
    $service->sync();

    expect(CommissionEarning::query()->count())->toBe(1);
});

it('records one lump-sum payout per agent per month', function () {
    $agent = User::factory()->create();
    $month = Jalali::monthKey(now());

    CommissionPayout::create(['agent_id' => $agent->id, 'month' => $month, 'amount' => 500000, 'paid_on' => now()]);

    CommissionPayout::create(['agent_id' => $agent->id, 'month' => $month, 'amount' => 1, 'paid_on' => now()]);
})->throws(UniqueConstraintViolationException::class);

it('reports agent sales per agent and per lead source with a sum row, never platform income', function () {
    $agent = User::factory()->create(['name' => 'Agent 107']);
    $other = User::factory()->create(['name' => 'Agent 108']);
    $row = fn (int $invoice, ?int $agentId, string $source, int $paid, int $amount, string $status = 'ok') => CommissionEarning::query()->create([
        'invoice_id' => $invoice, 'agent_id' => $agentId, 'discount_code' => 'x', 'source_name' => $source, 'rate' => 5,
        'paid_amount' => $paid, 'amount' => $amount, 'paid_at' => now(), 'month' => '1405-09', 'status' => $status,
    ]);
    $row(1, $agent->id, 'درخواست مشاوره', 1000, 50);
    $row(2, $agent->id, 'ثبت‌نام وبینار', 3000, 150);
    $row(3, $other->id, 'درخواست مشاوره', 2000, 100);
    $row(4, null, 'درخواست مشاوره', 9000, 0, 'review'); // shared code: no agent, not a sale
    $row(5, $agent->id, 'درخواست مشاوره', 7000, 350);
    CommissionEarning::query()->whereKey(CommissionEarning::query()->where('invoice_id', 5)->value('id'))->update(['month' => '1405-08']);

    $report = app(AgentSalesReport::class);
    $byAgent = collect($report->byAgent('1405-09'))->keyBy('agent');

    expect($byAgent['Agent 107'])->toMatchArray(['sales' => 2, 'sales_amount' => 4000, 'commission' => 200])
        ->and($byAgent['Agent 108'])->toMatchArray(['sales' => 1, 'sales_amount' => 2000])
        ->and(AgentSalesReport::total($report->byAgent('1405-09')))->toBe(['sales' => 3, 'sales_amount' => 6000, 'commission' => 300])
        ->and(collect($report->bySource('1405-09', $agent->id))->pluck('sales_amount', 'source')->all())->toBe(['ثبت‌نام وبینار' => 3000, 'درخواست مشاوره' => 1000]);
});

it('is not stalled by invoices whose code no agent owns, and earns once an owner is set', function () {
    config(['crm.commission.start_at' => now()->subDay()->toDateTimeString()]);
    [$agent, , , $owned] = seedEarningScenario();
    foreach (range(1, 3) as $i) { // older than the owned one: they used to fill the batch forever
        CrmInvoice::query()->create(['legacy_id' => 8000 + $i, 'phone' => '912000000'.$i, 'total' => 100, 'discount' => 'CUSTOMER'.$i, 'status' => 2, 'invoice_date' => now(), 'paid_at' => now()]);
    }
    CrmInvoice::query()->whereIn('legacy_id', [8001, 8002, 8003])->update(['id' => DB::raw('id - 1000')]);

    $result = (new CommissionSyncService(batch: 2))->sync();
    expect($result['processed'])->toBe(1)
        ->and(CommissionEarning::query()->where('invoice_id', $owned->id)->value('agent_id'))->toBe($agent->id);

    CrmDiscount::create(['code' => 'customer1', 'operatorid' => $agent->id]);
    expect((new CommissionSyncService(batch: 2))->sync()['processed'])->toBe(1);
});

it('recomputes earnings not covered by a payout', function () {
    config(['crm.commission.start_at' => now()->subDay()->toDateTimeString()]);
    [$agent] = seedEarningScenario();
    (new CommissionSyncService)->sync();
    $earning = CommissionEarning::query()->sole();
    CommissionEarning::query()->create(array_merge($earning->only(['agent_id', 'discount_code', 'customer_id', 'paid_amount', 'rate', 'amount', 'paid_at', 'status']), ['invoice_id' => 777, 'month' => '1400-01']));
    CommissionPayout::create(['agent_id' => $agent->id, 'month' => '1400-01', 'amount' => 1, 'paid_on' => now()]);

    expect((new CommissionSyncService)->resetUnpaid())->toBe(1)
        ->and(CommissionEarning::query()->pluck('month')->all())->toBe(['1400-01']); // the paid-out month is kept
});
