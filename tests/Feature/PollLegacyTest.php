<?php

use App\Models\CrmCallLog;
use App\Models\CrmInvoice;
use App\Models\CrmReferral;
use App\Models\Customer;
use App\Models\LeadEntry;
use App\Models\LeadLegacyCursor;
use App\Services\Intake\EventIntakeService;
use App\Services\Intake\PollLegacyService;
use App\Services\Legacy\LegacyCursorReader;
use App\Services\Legacy\LegacyGateway;
use App\Services\Legacy\LegacyLeadReader;
use App\Services\Legacy\LegacyLeadRegistry;
use App\Services\Legacy\LegacyReferenceSync;
use Database\Seeders\LeadServiceSourceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\UsesLegacyDatabase;

uses(RefreshDatabase::class, UsesLegacyDatabase::class);

/** Polling fallback (spec 03 §4) over the sqlite legacy double. */
beforeEach(function () {
    (new LeadServiceSourceSeeder)->run();
    $this->bootLegacyDatabase();
    $this->service = app(PollLegacyService::class);
    markInitialImportsDone();
});

/** The sqlite double's CURRENT_TIMESTAMP is UTC, like a legacy DB on a UTC clock: ON UPDATE columns use it. */
function legacyClock(): Carbon
{
    return now('UTC');
}

/** The one-time imports ran on an empty legacy DB, so the poll owns every table. */
function markInitialImportsDone(): void
{
    foreach (array_keys(app(LegacyLeadRegistry::class)->all()) as $adapter) {
        LeadLegacyCursor::query()->updateOrCreate(['adapter' => $adapter], ['last_origin_id' => 0, 'finished_at' => now()]);
    }
    foreach (['users', 'orders', 'utm_links', 'utm_visits'] as $step) {
        LeadLegacyCursor::query()->updateOrCreate(['adapter' => 'import:'.$step], ['last_origin_id' => 0, 'started_at' => now(), 'finished_at' => now()]);
    }
}

it('polls new rows by id cursor and shares idempotency with events', function () {
    $this->legacyInsert('rayan_starttraining', ['name' => 'Ali', 'phone' => '09121234567', 'category' => 'درخواست مشاوره', 'status' => 0, 'date' => '2026-11-20 10:00:00', 'date_update' => '2026-11-20 10:00:00']);

    expect($this->service->pollAll()['starttraining'])->toBe(1);

    $entry = LeadEntry::query()->where('origin_ref', '1')->whereHas('source', fn ($q) => $q->where('slug', 'starttraining'))->firstOrFail();
    expect($entry->contact()->first()?->phone)->toBe('9121234567')
        ->and($entry->payload['sub_source'])->toBe('درخواست مشاوره')
        ->and($entry->payload['category'])->toBe('درخواست مشاوره'); // same payload as the copy tool

    // A second pass copies nothing (cursor advanced).
    expect($this->service->pollAll()['starttraining'])->toBe(0)
        ->and(LeadEntry::query()->count())->toBe(1);
});

it('polls webinar sign-ups with the phone of the linked user', function () {
    $userId = $this->legacyInsert('rayan_users', ['name' => 'Maryam', 'family' => 'Rahimi', 'phone' => '9121112223', 'date' => '2026-11-19 09:00:00']);
    $this->legacyInsert('rayan_webinar_users', ['user_id' => $userId, 'webinar_id' => 2, 'new_user' => 1, 'created_at' => '2026-11-20 09:00:00']);

    $this->service->pollAll();

    $entry = LeadEntry::query()->whereHas('source', fn ($q) => $q->where('slug', 'webinar'))->firstOrFail();
    expect($entry->invalid_phone)->toBeFalse()
        ->and($entry->contact()->first()?->phone)->toBe('9121112223');
});

it('polls account.created rows and mirrors invoices', function () {
    $this->legacyInsert('rayan_users', ['name' => 'Sara', 'family' => 'Ahmadi', 'phone' => '9129876543', 'status' => 'verified', 'add_from' => 'webinar', 'crm' => 0, 'operator_id' => null, 'date' => '2026-11-19 09:00:00']);

    expect($this->service->pollAll()['users'])->toBe(1)
        ->and(Customer::query()->where('phone', '9129876543')->first()->account_status)->toBe('verified');

    $this->legacyInsert('rayan_prefactor_group', ['user_id' => 1, 'phone' => '9129876543', 'trackingcode' => 55123, 'total' => '1,200,000', 'discount' => 'vip107', 'reagent_code' => '107', 'status' => 2, 'pay_type' => 2, 'date' => '2026-11-20 12:00:00', 'update_date' => '2026-11-20 12:30:00']);

    $this->service->pollAll();
    $invoice = CrmInvoice::query()->where('legacy_id', 1)->firstOrFail();
    expect($invoice->isPaid())->toBeTrue()
        ->and($invoice->total)->toBe(1200000)
        ->and($invoice->tracking_code)->toBe(55123);
});

it('picks up status changes by update_date window', function () {
    $this->legacyInsert('rayan_starttraining', ['name' => 'Ali', 'phone' => '09121234567', 'category' => 'درخواست مشاوره', 'status' => 1, 'date' => '2026-11-20 10:00:00', 'date_update' => legacyClock()->subMinutes(2)->format('Y-m-d H:i:s')]);

    expect($this->service->pollAll()['starttraining_status'])->toBe(1)
        ->and(LeadEntry::query()->where('origin_ref', '1')->firstOrFail()->payload['verified'])->toBe(1);
});

it('reads a status window to the end even when it holds more rows than one page', function () {
    $stamp = legacyClock()->subMinutes(1)->format('Y-m-d H:i:s'); // equal update times: paging must use the id too
    foreach (range(1, 5) as $i) {
        $this->legacyInsert('rayan_starttraining', ['name' => "L{$i}", 'phone' => '912000000'.$i, 'status' => 1, 'date' => '2026-11-20 10:00:00', 'date_update' => $stamp]);
    }

    $service = new PollLegacyService(app(EventIntakeService::class), app(LegacyGateway::class), app(LegacyLeadRegistry::class), app(LegacyLeadReader::class), app(LegacyCursorReader::class), app(LegacyReferenceSync::class), chunk: 2);

    expect($service->pollStatusWindow('starttraining_status', 'rayan_starttraining', 'status', 1, 'date_update', EventIntakeService::TYPE_LEAD_VERIFIED, 'starttraining'))->toBe(5);
});

it('skips a producer table the deployment does not have', function () {
    $this->bootLegacyDatabase(without: ['rayan_authexchange']);

    expect($this->service->pollAll()['authexchange'])->toBe(0);
});

it('keeps the account link of a polled call-queue row', function () {
    $this->legacyInsert('rayan_oncalls', ['phone' => '9124445555', 'user_id' => 77, 'status' => 'oncall', 'category' => 1, 'operator_id' => 2, 'date' => '2026-11-20 10:00:00']);

    $this->service->pollAll();

    expect(LeadEntry::query()->firstOrFail()->contact()->first()?->customer_id)->toBe(77);
});

it('keeps a call phone when the PBX column is empty', function () {
    $this->legacyInsert('rayan_crm_call_log', ['phone' => '9121234567', 'phone_asterisk_cdr' => '', 'exten' => '107', 'type' => 'incoming', 'uniqueid' => 'u1', 'date' => '2026-11-20 10:00:00']);

    $this->service->pollAll();

    expect(CrmCallLog::query()->firstOrFail()->phone)->toBe('9121234567');
});

it('completes a polled call from its CDR row (duration, disposition, answered)', function () {
    $this->legacyInsert('rayan_crm_call_log', ['phone' => '9121234567', 'exten' => '107', 'type' => 'incoming', 'uniqueid' => 'u-cdr', 'date' => '2026-11-20 10:00:00']);
    $this->service->pollAll();

    DB::connection('legacy')->table('rayan_crm_call_log')->where('uniqueid', 'u-cdr')->update([
        'cdr_verify' => 1, 'call_time' => 95, 'status_asterisk' => 'ANSWERED', 'date_update' => legacyClock()->subMinute()->format('Y-m-d H:i:s'),
    ]);
    $this->service->pollAll();

    $call = CrmCallLog::query()->where('uniqueid', 'u-cdr')->firstOrFail();
    expect($call->call_time)->toBe(95)
        ->and($call->status_asterisk)->toBe('ANSWERED')
        ->and((bool) $call->cdr_verify)->toBeTrue()
        ->and($call->accepted_call)->toBe('107');
});

it('refuses to poll when legacy is disabled', function () {
    config(['crm.legacy.enabled' => false]);
    $this->service->pollAll();
})->throws(RuntimeException::class);

it('leaves the assignment history to the one-time import', function () {
    $this->legacyInsert('rayan_lead_referal', ['lead_type' => 'app_moshavare', 'reagent_code' => '107', 'date_refer_to' => '2026-11-20 10:00:00', 'phone' => '9125556666', 'name' => 'Reza', 'status' => '1', 'user_id' => 1]);

    expect($this->service->pollAll())->not->toHaveKeys(['referrals', 'referral_history'])
        ->and(CrmReferral::query()->count())->toBe(0);
});

it('waits for the one-time copy of a lead table, then continues where it stopped', function () {
    LeadLegacyCursor::query()->where('adapter', 'starttraining')->delete();
    LeadLegacyCursor::query()->where('adapter', 'import:users')->delete();
    $this->legacyInsert('rayan_starttraining', ['name' => 'Old', 'phone' => '09121234567', 'status' => 0, 'date' => '2026-01-01 10:00:00']);
    $this->legacyInsert('rayan_users', ['name' => 'Sara', 'phone' => '9129876543', 'status' => 'pending', 'date' => '2026-01-01 10:00:00']);

    expect($this->service->pollAll())->toMatchArray(['starttraining' => 0, 'users' => 0]);

    // The copy has read id 1; the poll starts after it.
    LeadLegacyCursor::query()->create(['adapter' => 'starttraining', 'last_origin_id' => 1, 'finished_at' => now()]);
    $this->legacyInsert('rayan_starttraining', ['name' => 'New', 'phone' => '09121234568', 'status' => 0, 'date' => '2026-11-20 10:00:00']);

    expect($this->service->pollAll()['starttraining'])->toBe(1)
        ->and(LeadEntry::query()->pluck('origin_ref')->all())->toBe(['2']);
});

it('keeps the total and lines when an invoice is paid later, with the payment time', function () {
    $this->legacyInsert('rayan_prefactor_group', ['user_id' => 1, 'phone' => '9129876543', 'trackingcode' => 7, 'total' => '900,000', 'discount' => 'vip107', 'status' => 1, 'pay_type' => 2, 'date' => '2026-11-20 12:00:00', 'update_date' => '2026-11-20 12:00:00']);
    $this->legacyInsert('rayan_prefactor_sub', ['prefactor_group' => 1, 'prodcut_id' => 12, 'product_name' => 'اشتراک طلایی', 'price' => '900000']);
    $this->service->pollAll();

    $paidAt = legacyClock()->subMinute()->format('Y-m-d H:i:s'); // update_date is on the DB clock
    DB::connection('legacy')->table('rayan_prefactor_group')->where('id', 1)->update(['status' => 2, 'update_date' => $paidAt]);
    expect($this->service->pollAll()['orders_paid'])->toBe(1);

    $invoice = CrmInvoice::query()->where('legacy_id', 1)->firstOrFail();
    expect($invoice->isPaid())->toBeTrue()
        ->and($invoice->total)->toBe(900000)
        ->and($invoice->paid_at->format('Y-m-d H:i:s'))->toBe(Carbon::parse($paidAt, 'UTC')->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'))
        ->and($invoice->invoice_date->format('Y-m-d'))->toBe('2026-11-20')
        ->and($invoice->lines()->pluck('product_name', 'product_id')->all())->toBe([12 => 'اشتراک طلایی']);
});

it('marks an account verified when its status changes', function () {
    $this->legacyInsert('rayan_users', ['name' => 'Sara', 'phone' => '9129876543', 'status' => 'pending', 'date' => '2026-11-19 09:00:00', 'date_update' => '2026-11-19 09:00:00']);
    $this->service->pollAll();
    expect(Customer::query()->findOrFail(1)->account_status)->toBe('pending');

    DB::connection('legacy')->table('rayan_users')->where('id', 1)->update(['status' => 'verified', 'date_update' => legacyClock()->subMinute()->format('Y-m-d H:i:s')]);

    expect($this->service->pollAll()['users_verified'])->toBe(1)
        ->and(Customer::query()->findOrFail(1)->account_status)->toBe('verified');
});

it('turns an arm-invest webinar order into a webinar lead, not an invoice', function () {
    $this->legacyInsert('rayan_users', ['name' => 'Nima', 'family' => 'K', 'phone' => '9123334444', 'status' => 'verified', 'date' => '2026-11-19 09:00:00']);
    $this->legacyInsert('rayan_prefactor_group', ['user_id' => 1, 'trackingcode' => 9, 'total' => '0', 'discount' => '0', 'status' => 2, 'pay_type' => 2, 'date' => '2026-11-20 12:00:00', 'update_date' => legacyClock()->subMinute()->format('Y-m-d H:i:s')]);
    $this->legacyInsert('rayan_prefactor_sub', ['prefactor_group' => 1, 'prodcut_id' => 65, 'price' => '0']);

    $this->service->pollAll();
    $this->service->pollAll(); // the paid window sees it again

    $entry = LeadEntry::query()->whereHas('source', fn ($q) => $q->where('slug', 'webinar'))->sole();
    expect(CrmInvoice::query()->count())->toBe(0)
        ->and($entry->origin_ref)->toBe('inv:1')
        ->and($entry->contact()->first()?->phone)->toBe('9123334444');
});
