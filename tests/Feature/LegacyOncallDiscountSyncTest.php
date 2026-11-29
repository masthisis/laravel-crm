<?php

use App\Models\CrmDiscount;
use App\Models\CrmOncall;
use App\Models\User;
use App\Services\Intake\PollLegacyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesLegacyDatabase;

uses(RefreshDatabase::class, UsesLegacyDatabase::class);

beforeEach(function () {
    $this->bootLegacyDatabase();
    $this->agent = User::factory()->create(['exten' => '107']);
    $this->legacyInsert('rayan_crmoperator', ['id' => 7, 'exten' => '107', 'name' => 'A', 'family' => 'B']);
    $this->legacyInsert('rayan_crmoperator', ['id' => 9, 'exten' => '101', 'name' => 'C', 'family' => 'D']); // no local user
    $this->service = app(PollLegacyService::class);
});

it('copies the call queue once and maps operators by extension', function () {
    $this->legacyInsert('rayan_oncalls', ['id' => 1, 'phone' => '9121434278', 'operator_id' => 7, 'status' => '2', 'category' => 'مشاوره', 'date' => '2026-11-20 10:00:00', 'date_update' => '2026-11-20 10:00:00']);
    $this->legacyInsert('rayan_oncalls', ['id' => 2, 'phone' => '9010724050', 'operator_id' => 9, 'status' => null, 'date' => '2026-11-20 11:00:00', 'date_update' => '2026-11-20 11:00:00']);

    expect($this->service->pollAll()['oncall_queue'])->toBe(2);

    $first = CrmOncall::query()->where('legacy_id', 1)->first();
    expect($first->operator_id)->toBe($this->agent->id)->and($first->status)->toBe(2)->and($first->queued_at)->not->toBeNull();
    expect(CrmOncall::query()->where('legacy_id', 2)->value('operator_id'))->toBe(0);

    // Local outcome survives a later pass; nothing is copied twice.
    $first->update(['status' => 3]);
    expect($this->service->pollAll()['oncall_queue'])->toBe(0)
        ->and(CrmOncall::query()->count())->toBe(2)
        ->and($first->fresh()->status)->toBe(3);

    // The operator gets a user later: its rows follow.
    $other = User::factory()->create(['exten' => '101']);
    $this->service->pollAll();
    expect(CrmOncall::query()->where('legacy_id', 2)->value('operator_id'))->toBe($other->id);
});

it('upserts discount codes with the owning agent', function () {
    $this->legacyInsert('rayan_discount', ['id' => 5, 'code' => 'AB12', 'operatorid' => 7, 'is_active' => 1, 'date' => '2026-01-01 00:00:00']);
    $this->legacyInsert('rayan_discount', ['id' => 6, 'code' => 'ZZ', 'operatorid' => 0, 'is_active' => 0, 'date' => '2026-01-01 00:00:00']);

    expect($this->service->pollAll()['discounts'])->toBe(2);
    expect(CrmDiscount::query()->where('legacy_id', 5)->first())
        ->operatorid->toBe($this->agent->id)->is_active->toBeTruthy();
    expect(CrmDiscount::query()->where('legacy_id', 6)->first()->operatorid)->toBeNull();

    // Edited in legacy: same row updated, not duplicated.
    $this->legacyInsert('rayan_discount', ['id' => 7, 'code' => 'NEW', 'operatorid' => 7, 'date' => '2026-01-02 00:00:00']);
    app('db')->connection('legacy')->table('rayan_discount')->where('id', 5)->update(['code' => 'AB13', 'is_active' => 0]);
    $this->service->pollAll();
    expect(CrmDiscount::query()->count())->toBe(3)
        ->and(CrmDiscount::query()->where('legacy_id', 5)->value('code'))->toBe('AB13');
});

it('keeps a code owner chosen in the CRM when legacy changes the code', function () {
    $this->legacyInsert('rayan_discount', ['id' => 5, 'code' => 'AB12', 'operatorid' => 7, 'is_active' => 1, 'date' => '2026-01-01 00:00:00']);
    $this->service->pollAll();
    $other = User::factory()->create(['exten' => '108']);
    CrmDiscount::query()->where('legacy_id', 5)->update(['operatorid' => $other->id, 'owner_set_locally' => true]);

    app('db')->connection('legacy')->table('rayan_discount')->where('id', 5)->update(['is_active' => 0]);
    $this->service->pollAll();

    expect(CrmDiscount::query()->where('legacy_id', 5)->first())
        ->operatorid->toBe($other->id)->is_active->toBeFalse();
});
