<?php

use App\Models\LeadEntry;
use App\Models\LeadLegacyCursor;
use App\Models\LeadSource;
use App\Services\Leads\LegacyCopyService;
use App\Services\Legacy\LegacyDisabled;
use Database\Seeders\LeadServiceSourceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesLegacyDatabase;

uses(RefreshDatabase::class, UsesLegacyDatabase::class);

/** Legacy copy tool (spec 05 §7) over the sqlite legacy double. */
beforeEach(function () {
    $this->bootLegacyDatabase();
    (new LeadServiceSourceSeeder)->run();
    $this->service = app(LegacyCopyService::class);
});

it('copies legacy rows idempotently and resumes from the cursor', function () {
    $this->legacyInsert('rayan_starttraining', [
        ['name' => 'Ali', 'phone' => '09121234567', 'category' => 'درخواست مشاوره', 'status' => 0, 'user_id' => null, 'date' => '2026-11-01 10:00:00'],
        ['name' => 'Sara', 'phone' => '9129876543', 'category' => 'لندینگ درخواست تماس', 'status' => 1, 'user_id' => 7, 'date' => '2026-11-02 11:00:00'],
        ['name' => 'Bad', 'phone' => '2121234567', 'category' => 'درخواست مشاوره', 'status' => 0, 'user_id' => null, 'date' => '2026-11-03 12:00:00'],
    ]);

    $result = $this->service->step('starttraining', 2);
    expect($result['copied'])->toBe(2)->and($result['done'])->toBeFalse();

    $result = $this->service->step('starttraining', 2);
    expect($result['copied'])->toBe(0)->and($result['done'])->toBeTrue(); // row 3: invalid phone stored flagged, not copied

    // Idempotent: another run copies nothing new.
    $result = $this->service->step('starttraining', 2);
    expect($result['copied'])->toBe(0)->and($result['done'])->toBeTrue();

    $source = LeadSource::query()->where('slug', 'starttraining')->firstOrFail();
    $entry = LeadEntry::query()->where('source_id', $source->id)->where('origin_ref', '1')->firstOrFail();
    expect($entry->contact_id)->not->toBeNull()
        ->and($entry->payload['category'])->toBe('درخواست مشاوره');

    expect(LeadEntry::query()->where('invalid_phone', true)->count())->toBe(1)
        ->and(LeadLegacyCursor::query()->where('adapter', 'starttraining')->first()?->last_origin_id)->toBe(3);
});

it('joins the legacy user for the webinar adapter', function () {
    $userId = $this->legacyInsert('rayan_users', ['name' => 'Maryam', 'family' => 'Rahimi', 'phone' => '9121112223']);
    $this->legacyInsert('rayan_webinar_users', ['user_id' => $userId, 'webinar_id' => 2, 'new_user' => 1, 'created_at' => '2026-11-05 09:00:00']);

    expect($this->service->step('webinar')['copied'])->toBe(1);

    $entry = LeadEntry::query()->whereHas('source', fn ($q) => $q->where('slug', 'webinar'))->firstOrFail();
    expect($entry->contact_id)->not->toBeNull()
        ->and((string) $entry->payload['webinar_id'])->toBe('2')
        ->and($entry->name)->toBe('Maryam Rahimi');
});

it('copies every registered legacy lead table with its payload', function () {
    $rows = [
        'rayan_starttraining' => ['phone' => '9120000001', 'name' => 'a', 'category' => 'c', 'status' => 1, 'date' => '2026-11-01 10:00:00'],
        'rayan_ask' => ['phone' => '9120000002', 'name' => 'b', 'learning' => 'l', 'datingtime' => 'd', 'date' => '2026-11-01 10:00:00'],
        'rayan_lead_from_admin' => ['phone' => '9120000003', 'name' => 'c', 'lead_type' => 'وبینار', 'from_user' => 'x', 'user_id' => 4, 'created_at' => '2026-11-01 10:00:00'],
        'rayan_requestcall' => ['phone' => '9120000004', 'name' => 'd', 'family' => 'f', 'status' => 2, 'commentss' => 'hi', 'date' => '2026-11-01 10:00:00'],
        'rayan_consult_users' => ['phone' => '9120000005', 'name' => 'e', 'consult_main' => 'm', 'consult_sub' => 's', 'consult_type' => 't', 'consult_status' => 1, 'date' => '2026-11-01 10:00:00'],
        'rayan_campaign' => ['phone' => '9120000006', 'name' => 'g', 'page' => 'landing', 'date' => '2026-11-01 10:00:00'],
        'rayan_oncalls' => ['phone' => '9120000007', 'category' => 3, 'status' => 'oncall', 'operator_id' => 2, 'date' => '2026-11-01 10:00:00'],
        'rayan_authexchange' => ['phone' => '9120000008', 'name' => 'h', 'descriptions' => 'x', 'status' => 1, 'date' => '2026-11-01 10:00:00'],
    ];
    foreach ($rows as $table => $row) {
        $this->legacyInsert($table, $row);
    }

    foreach (['starttraining', 'ask', 'lead_from_admin', 'requestcall', 'consult_users', 'campaign', 'oncalls', 'authexchange'] as $adapter) {
        expect($this->service->step($adapter)['copied'])->toBe(1, $adapter);
    }

    $payload = fn (string $slug) => LeadEntry::query()->whereHas('source', fn ($q) => $q->where('slug', $slug))->firstOrFail()->payload;
    expect($payload('requestcall'))->toMatchArray(['verified' => 2, 'comment' => 'hi'])
        ->and($payload('consult_users'))->toHaveKeys(['consult_main', 'consult_sub', 'consult_type', 'consult_status'])
        ->and($payload('lead_from_admin'))->toMatchArray(['lead_type' => 'وبینار', 'from_user' => 'x'])
        ->and($payload('oncalls'))->toMatchArray(['call_status' => 'oncall', 'operator_id' => 2]);
});

it('takes the phone from the user when any lead row has none', function () {
    $userId = $this->legacyInsert('rayan_users', ['name' => 'Nima', 'family' => 'Azad', 'phone' => '9123334444']);
    $this->legacyInsert('rayan_starttraining', ['name' => 'Nima', 'phone' => null, 'category' => 'c', 'status' => 0, 'user_id' => $userId, 'date' => '2026-11-01 10:00:00']);

    $this->service->step('starttraining');

    $entry = LeadEntry::query()->firstOrFail();
    expect($entry->invalid_phone)->toBeFalse()
        ->and($entry->contact()->first()?->phone)->toBe('9123334444');
});

it('stores the same payload as the poller', function () {
    $this->legacyInsert('rayan_campaign', ['phone' => '9120000006', 'name' => 'g', 'page' => 'landing', 'date' => '2026-11-01 10:00:00']);

    $this->service->step('campaign');

    expect(LeadEntry::query()->firstOrFail()->payload)->toBe(['page' => 'landing', 'sub_source' => 'landing']);
});

it('refuses to run when the legacy connection is disabled', function () {
    config(['crm.legacy.enabled' => false]);

    $this->service->step('starttraining');
})->throws(LegacyDisabled::class, 'اتصال سامانه قدیمی غیرفعال است');
