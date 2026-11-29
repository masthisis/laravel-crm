<?php

use App\Filament\Agent\Pages\CustomerFile as AgentCustomerFile;
use App\Filament\Agent\Pages\MyReferrals;
use App\Models\CrmDiscount;
use App\Models\CrmReferral;
use App\Models\CrmSmsMessage;
use App\Models\SmsTemplate;
use App\Models\User;
use App\Services\Leads\AgentBoardService;
use App\Support\Roles;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Concerns\UsesLegacyDatabase;

uses(RefreshDatabase::class, UsesLegacyDatabase::class);

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->bootLegacyDatabase();
    Filament::setCurrentPanel(Filament::getPanel('agent'));
    config(['crm.sms.api_key' => 'test-key', 'crm.sms.base_url' => 'https://sms.test', 'crm.sms.daily_limit' => 200]);
    $this->agent = User::factory()->create(['name' => 'سارا', 'exten' => '107']);
    $this->agent->assignRole(Roles::SALES_AGENT);
    $this->other = User::factory()->create(['exten' => '109']);
    $this->other->assignRole(Roles::SALES_AGENT);
    $this->plain = SmsTemplate::create(['title' => 'معرفی', 'provider_template_id' => 111, 'is_active' => true,
        'body_preview' => 'سلام {lead_name}، من {agent_name} هستم', 'parameters' => [['name' => 'n', 'placeholder' => 'lead_name'], ['name' => 'a', 'placeholder' => 'agent_name']]]);
    $this->coded = SmsTemplate::create(['title' => 'تخفیف', 'provider_template_id' => 222, 'is_active' => true,
        'body_preview' => 'کد {discount_code}', 'parameters' => [['name' => 'c', 'placeholder' => 'discount_code']]]);
    $this->card = CrmReferral::create(['name' => 'علی', 'family' => 'رضایی', 'phone' => '9121112223', 'reagent_code' => '107', 'lead_type' => 'app_moshavare', 'status' => '1', 'referred_at' => now()]);
    Http::fake(['sms.test/*' => Http::response(['status' => 1, 'message' => 'ok', 'data' => ['messageId' => 5]])]);
});

it('returns a tiny options payload for my own referral card only', function () {
    CrmDiscount::query()->create(['code' => 'SARA10', 'operatorid' => $this->agent->id, 'ends_at' => now()->addMonth()]);
    $board = Livewire::actingAs($this->agent)->test(MyReferrals::class);

    $o = $board->call('smsOptions', 'referral', $this->card->id)->effects['returns'][0] ?? null;

    expect($o['can'])->toBeTrue()->and($o['lead'])->toBe('علی رضایی')->and($o['suggestions'])->toBe(['SARA10'])
        ->and($o['agent'])->toBe(['name' => 'سارا', 'code' => '107'])->and(array_keys($o['templates'][0]))->toEqualCanonicalizing(['id', 'title', 'preview', 'needs_discount_code', 'parts'])
        ->and(strlen(json_encode($o)))->toBeLessThan(3000);

    $foreign = Livewire::actingAs($this->other)->test(MyReferrals::class)->call('smsOptions', 'referral', $this->card->id)->effects['returns'][0];
    expect($foreign['can'])->toBeFalse()->and($foreign['templates'])->toBe([]);
    $oncall = Livewire::actingAs($this->agent)->test(MyReferrals::class)->call('smsOptions', 'oncall', $this->card->id)->effects['returns'][0];
    expect($oncall['can'])->toBeFalse();
});

it('sends by template id only, passes the service message through and refuses foreign or closed cards', function () {
    $board = Livewire::actingAs($this->agent)->test(MyReferrals::class);
    $r = $board->call('sendSms', 'referral', $this->card->id, $this->plain->id, null)->effects['returns'][0];

    expect($r)->toMatchArray(['ok' => true, 'message' => 'پیامک ارسال شد.'])->and(array_keys($r))->toBe(['ok', 'message', 'at']);
    $board->assertNotified('پیامک ارسال شد.');
    Http::assertSent(fn (Request $q) => $q['templateId'] === 111 && $q['mobile'] === '09121112223'
        && $q['parameters'] === [['name' => 'n', 'value' => 'علی رضایی'], ['name' => 'a', 'value' => 'سارا']] && ! isset($q['text']) && ! isset($q['body']));

    $again = $board->call('sendSms', 'referral', $this->card->id, $this->plain->id, null)->effects['returns'][0];
    expect($again['ok'])->toBeFalse()->and($again['message'])->toBe('همین پیامک در ۲۴ ساعت گذشته برای این مشتری ارسال شده است.');

    $bad = $board->call('sendSms', 'referral', $this->card->id, $this->coded->id, 'a b')->effects['returns'][0];
    expect($bad['ok'])->toBeFalse();

    Livewire::actingAs($this->other)->test(MyReferrals::class)->call('sendSms', 'referral', $this->card->id, $this->plain->id, null)->assertNotified('این مورد به شما اختصاص داده نشده است');
    $this->card->update(['status' => '2']);
    $closed = $board->call('sendSms', 'referral', $this->card->id, $this->coded->id, 'OK1')->effects['returns'][0];
    expect($closed['ok'])->toBeFalse()->and(CrmSmsMessage::query()->count())->toBe(1);
});

it('refuses to text a customer blocked in the live platform account even when the local copy says otherwise', function () {
    // Blocked after the account was copied: no poll watches the flag, so only the live account knows.
    $this->legacyInsert('rayan_users', ['name' => 'Ali', 'phone' => '9121112223', 'wallet' => 0, 'blocked' => 1, 'kyc' => 1, 'support_days' => 0, 'date' => '2026-01-01 10:00:00']);

    $r = Livewire::actingAs($this->agent)->test(MyReferrals::class)
        ->call('sendSms', 'referral', $this->card->id, $this->plain->id, null)->effects['returns'][0];

    expect($r['ok'])->toBeFalse()->and(CrmSmsMessage::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('shows the send button only when SMS is enabled and the card is open', function () {
    Livewire::actingAs($this->agent)->test(MyReferrals::class)->assertSeeHtml('data-act="sms"')->assertSeeHtml('id="board-sms"');
    config(['crm.sms.api_key' => '']);
    Livewire::actingAs($this->agent)->test(MyReferrals::class)->assertDontSeeHtml('data-act="sms"')->assertDontSee('پیامک');
});

it('marks the card with the last SMS and keeps the query count constant', function () {
    CrmSmsMessage::create(['phone' => '9121112223', 'operator_id' => $this->agent->id, 'status' => 'sent', 'body' => 'x', 'parts' => 1, 'sms_template_id' => $this->plain->id]);
    CrmSmsMessage::create(['phone' => '9121112224', 'operator_id' => $this->agent->id, 'status' => 'failed', 'body' => 'x', 'parts' => 1]);
    Livewire::actingAs($this->agent)->test(MyReferrals::class)->assertSeeHtml('data-sms');

    $count = function (int $n) {
        CrmReferral::query()->where('id', '!=', $this->card->id)->delete();
        for ($i = 0; $i < $n; $i++) {
            $phone = '91211200'.str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            CrmReferral::create(['name' => 'n', 'phone' => $phone, 'reagent_code' => '107', 'lead_type' => 'app_moshavare', 'status' => '1', 'referred_at' => now()]);
            CrmSmsMessage::create(['phone' => $phone, 'operator_id' => $this->agent->id, 'status' => 'unknown', 'body' => 'x', 'parts' => 1]);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(AgentBoardService::class)->board($this->agent, 'all', '', false, ['none', 'follow']);
        $q = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $q;
    };

    expect($count(40))->toBe($count(5));
});

it('offers the file action only when SMS is on and sends from it', function () {
    $userId = $this->legacyInsert('rayan_users', ['name' => 'Maryam', 'family' => 'Rahimi', 'phone' => '9121112223', 'wallet' => 0, 'blocked' => 0, 'kyc' => 1, 'support_days' => 0, 'date' => '2026-01-01 10:00:00']);
    $page = fn (User $u) => Livewire::actingAs($u)->test(AgentCustomerFile::class, ['userId' => $userId]);

    $page($this->agent)->assertSeeHtml("mountAction('sendSms'");
    $page($this->agent)->callAction('sendSms', ['template_id' => $this->coded->id])->assertHasActionErrors(['discount_code' => 'required']);
    $page($this->agent)->callAction('sendSms', ['template_id' => $this->coded->id, 'discount_code' => 'AB12'])->assertHasNoActionErrors()->assertNotified('پیامک ارسال شد.');
    Http::assertSent(fn (Request $q) => $q['templateId'] === 222 && $q['parameters'] === [['name' => 'c', 'value' => 'AB12']]);

    $page($this->other)->callAction('sendSms', ['template_id' => $this->plain->id])->assertNotified('این مشتری به شما ارجاع داده نشده است.');
    config(['crm.sms.api_key' => '']);
    $page($this->agent)->assertDontSeeHtml("mountAction('sendSms'");
});
