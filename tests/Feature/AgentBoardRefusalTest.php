<?php

use App\Filament\Agent\Pages\MyReferrals;
use App\Models\CrmInvoice;
use App\Models\CrmOncall;
use App\Models\CrmReferral;
use App\Models\User;
use App\Services\Leads\AgentBoardService as B;
use App\Services\Leads\ReferralService;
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
});

function refRow(string $phone, array $extra = []): CrmReferral
{
    return CrmReferral::query()->create(array_merge([
        'phone' => $phone, 'reagent_code' => '107', 'lead_type' => 'app_moshavare',
        'status' => '1', 'referred_at' => now()->subDay(),
    ], $extra));
}

function move($t, string $type, int $id, string $stage)
{
    return Livewire::actingAs($t->agent)->test(MyReferrals::class)->call('moveCard', $type, $id, $stage);
}

it('explains every refused move', function () {
    $open = refRow('9121110001');
    $closed = refRow('9121110002', ['status' => CrmReferral::STATUS_CLOSED]);
    $bought = refRow('9121110003');
    CrmInvoice::query()->create(['phone' => '09121110003', 'legacy_id' => 1, 'total' => 5, 'status' => 2, 'reagent_code' => '107', 'paid_at' => now()]);
    $oncall = CrmOncall::query()->create(['phone' => '9121110004', 'operator_id' => $this->agent->id, 'queued_at' => now()]);
    $foreign = refRow('9121110005', ['reagent_code' => '109']);

    move($this, 'referral', $open->id, 'bought')->assertNotified(B::WHY_BOUGHT_COLUMN);
    move($this, 'referral', $closed->id, '2')->assertNotified(B::WHY_CLOSED);
    move($this, 'referral', $bought->id, '2')->assertNotified(B::WHY_BOUGHT);
    move($this, 'oncall', $oncall->id, 'none')->assertNotified(B::WHY_ONCALL);
    move($this, 'oncall', $oncall->id, 'lost')->assertNotified(B::WHY_ONCALL);
    move($this, 'referral', $foreign->id, '2')->assertNotified('این مورد به شما اختصاص داده نشده است');
    move($this, 'referral', $open->id, '9999')->assertNotified('انتقال به این ستون ممکن نیست');
});

it('puts a lock reason on closed and bought cards', function () {
    refRow('9121110002', ['status' => CrmReferral::STATUS_CLOSED]);
    $cols = collect(app(B::class)->board($this->agent)['columns'])->keyBy('key');

    expect($cols['lost']['cards'][0]['lock'])->toBe(B::WHY_CLOSED);
});

it('lets an agent reject an imported referral that has no assignment row', function () {
    $ref = refRow('9121110006');

    app(ReferralService::class)->reject($ref->id, '26', 'شماره اشتباه', $this->agent);

    expect($ref->fresh()->status)->toBe(CrmReferral::STATUS_CLOSED);
});

it('still refuses to reject another agent referral', function () {
    $ref = refRow('9121110007', ['reagent_code' => '109']);

    app(ReferralService::class)->reject($ref->id, '26', 'شماره اشتباه', $this->agent);
})->throws(RuntimeException::class);
