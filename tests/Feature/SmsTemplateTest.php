<?php

use App\Filament\Admin\Resources\SmsTemplateResource;
use App\Filament\Admin\Resources\SmsTemplateResource\Pages\CreateSmsTemplate;
use App\Filament\Admin\Resources\SmsTemplateResource\Pages\ListSmsTemplates;
use App\Models\CrmDiscount;
use App\Models\CrmReferral;
use App\Models\CrmSmsMessage;
use App\Models\Customer;
use App\Models\LeadContact;
use App\Models\SmsTemplate;
use App\Models\User;
use App\Services\Sms\SmsPlaceholders;
use App\Services\Sms\SmsService;
use App\Support\Roles;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    config(['crm.sms.api_key' => 'test-key', 'crm.sms.base_url' => 'https://sms.test', 'crm.sms.daily_limit' => 200]);
    $this->agent = User::factory()->create(['name' => 'سارا', 'exten' => '105']);
    $this->agent->assignRole(Roles::SALES_AGENT);
    $this->template = SmsTemplate::create([
        'title' => 'معرفی', 'provider_template_id' => 606526, 'is_active' => true,
        'body_preview' => 'سلام {lead_name}، من {agent_name} هستم',
        'parameters' => [['name' => 'name', 'placeholder' => 'lead_name'], ['name' => 'agent', 'placeholder' => 'agent_name']],
    ]);
    $this->referral = CrmReferral::create(['name' => 'علی', 'family' => 'رضایی', 'phone' => '9121234567', 'reagent_code' => '105', 'status' => '1', 'referred_at' => now()]);
    $this->svc = app(SmsService::class);
});

function sendSms(array $over = []): array
{
    $t = test();

    return $t->svc->send($over['agent'] ?? $t->agent, $over['template'] ?? $t->template->id, $over['phone'] ?? '09121234567', array_key_exists('referral', $over) ? $over['referral'] : $t->referral->id, $over['code'] ?? null);
}

it('allow-lists placeholders and validates templates', function () {
    expect(SmsPlaceholders::validateTemplate('سلام {lead_name}', [['name' => 'n', 'placeholder' => 'lead_name']]))->toBe([])
        ->and(SmsPlaceholders::validateTemplate('سلام {link}', []))->not->toBeEmpty()
        ->and(SmsPlaceholders::validateTemplate('x', [['name' => 'n', 'placeholder' => 'bogus']]))->not->toBeEmpty()
        ->and(SmsPlaceholders::validateTemplate('x', [['name' => 'n', 'placeholder' => '']]))->not->toBeEmpty()
        ->and(SmsPlaceholders::validateTemplate('x', [['name' => 'n', 'placeholder' => 'agent_code'], ['name' => 'n', 'placeholder' => 'agent_code']]))->not->toBeEmpty();
});

it('validates the resource form', function () {
    $manager = User::factory()->create()->assignRole(Roles::SALES_MANAGER);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs($manager);
    $base = ['title' => 'T', 'provider_template_id' => 11, 'parameters' => [['name' => 'n', 'placeholder' => 'lead_name']]];

    Livewire::test(CreateSmsTemplate::class)->fillForm($base + ['body_preview' => 'سلام {link}'])->call('create')->assertHasFormErrors(['body_preview']);
    Livewire::test(CreateSmsTemplate::class)->fillForm(['parameters' => [['name' => 'n', 'placeholder' => null]], 'body_preview' => 'x'] + $base)->call('create')->assertHasFormErrors(['parameters.0.placeholder']);
    Livewire::test(CreateSmsTemplate::class)->fillForm($base + ['body_preview' => 'سلام {lead_name}'])->call('create')->assertHasNoFormErrors();
    expect(SmsTemplate::where('title', 'T')->first()->created_by)->toBe($manager->id);
});

it('lets only the sales manager manage templates; used ones cannot be deleted', function () {
    $crm = User::factory()->create()->assignRole(Roles::CRM_MANAGER);
    $mgr = User::factory()->create()->assignRole(Roles::SALES_MANAGER);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    expect(SmsTemplateResource::canViewAny())->toBeFalse();
    $this->actingAs($this->agent);
    expect(SmsTemplateResource::canViewAny())->toBeFalse()->and(SmsTemplateResource::canCreate())->toBeFalse();
    $this->actingAs($crm);
    expect(SmsTemplateResource::canViewAny())->toBeFalse()->and(SmsTemplateResource::canEdit($this->template))->toBeFalse();
    $this->actingAs($mgr);
    expect(SmsTemplateResource::canViewAny())->toBeTrue();

    $this->actingAs($mgr);
    Livewire::test(ListSmsTemplates::class)->assertTableActionVisible('delete', $this->template);
    Http::fake(['*' => Http::response(['data' => ['messageId' => 1]])]);
    sendSms();
    Livewire::test(ListSmsTemplates::class)->assertTableActionHidden('delete', $this->template);
});

it('renders and blocks unresolved slots', function () {
    expect($this->svc->render($this->template, 'علی', $this->agent))->toBe('سلام علی، من سارا هستم');

    Http::fake();
    LeadContact::create(['phone' => '9121234567']);
    $this->referral->update(['name' => null, 'family' => null]);
    expect(sendSms()['ok'])->toBeFalse();

    $code = SmsTemplate::create(['title' => 'c', 'provider_template_id' => 2, 'body_preview' => 'کد {agent_code}', 'parameters' => [['name' => 'c', 'placeholder' => 'agent_code']]]);
    $noCode = User::factory()->create(['exten' => null]);
    expect($this->svc->send($noCode, $code->id, '09121234567', null, null)['ok'])->toBeFalse();
    Http::assertNothingSent();
});

it('calls sms.ir with the exact request shape and stores the result', function () {
    Http::fake(['*' => Http::response(['status' => 1, 'data' => ['messageId' => 777]])]);
    $r = sendSms();

    expect($r['ok'])->toBeTrue();
    Http::assertSent(function (Request $q) {
        return $q->url() === 'https://sms.test/v1/send/verify'
            && $q->hasHeader('x-api-key', 'test-key')
            && $q->isJson()
            && $q['mobile'] === '09121234567'
            && $q['templateId'] === 606526
            && $q['parameters'] === [['name' => 'name', 'value' => 'علی رضایی'], ['name' => 'agent', 'value' => 'سارا']];
    });
    $m = CrmSmsMessage::first();
    expect($m->status)->toBe('sent')->and($m->provider_reference)->toBe('777')->and($m->sent_at)->not->toBeNull()
        ->and($m->body)->toBe('سلام علی رضایی، من سارا هستم')->and($m->sms_template_id)->toBe($this->template->id)
        ->and($m->provider_template_id)->toBe(606526)->and($m->variables)->toBe(['name' => 'علی رضایی', 'agent' => 'سارا']);
});

it('maps provider failures: timeout and 5xx unknown, 429 and 4xx failed, no retry', function () {
    $calls = 0;
    $reply = null;
    Http::fake(function () use (&$calls, &$reply) {
        $calls++;

        return $reply instanceof Throwable ? throw $reply : $reply;
    });

    foreach ([
        [new ConnectionException('timeout'), 'unknown'],
        [Http::response('', 500), 'unknown'],
        [Http::response('', 429), 'failed'],
        [Http::response(['message' => 'bad'], 400), 'failed'],
    ] as [$reply, $status]) {
        CrmSmsMessage::query()->delete();
        $calls = 0;
        expect(sendSms()['ok'])->toBeFalse()
            ->and(CrmSmsMessage::first()->status)->toBe($status)
            ->and(CrmSmsMessage::first()->error)->not->toBeNull()
            ->and($calls)->toBe(1);
    }
});

it('guards: duplicate within 24h, daily cap, ownership, blocked, disabled', function () {
    Http::fake(['*' => Http::response(['data' => ['messageId' => 1]])]);
    expect(sendSms()['ok'])->toBeTrue()
        ->and(sendSms()['ok'])->toBeFalse();
    CrmSmsMessage::query()->update(['created_at' => now()->subHours(25)]);
    expect(sendSms()['ok'])->toBeTrue();

    config(['crm.sms.daily_limit' => 1]);
    $other = CrmReferral::create(['name' => 'ب', 'phone' => '9129999999', 'reagent_code' => '105', 'status' => '1', 'referred_at' => now()]);
    expect(sendSms(['phone' => '09129999999', 'referral' => $other->id])['ok'])->toBeFalse();
    config(['crm.sms.daily_limit' => 200]);

    $stranger = User::factory()->create(['exten' => '999']);
    expect($this->svc->send($stranger, $this->template->id, '09121234567', $this->referral->id, null)['ok'])->toBeFalse()
        ->and($this->svc->send($stranger, $this->template->id, '09121234567', null, null)['ok'])->toBeFalse();

    CrmSmsMessage::query()->delete();
    Customer::create(['name' => 'x', 'phone' => '9121234567', 'blocked' => true]);
    expect(sendSms()['ok'])->toBeFalse();
    Customer::query()->delete();

    config(['crm.sms.api_key' => '']);
    expect($this->svc->enabled())->toBeFalse()->and(sendSms()['ok'])->toBeFalse();
    config(['crm.sms.api_key' => 'k']);
    $this->template->update(['is_active' => false]);
    expect($this->svc->enabled())->toBeFalse();
});

it('allows a file by lead ownership without a referral', function () {
    Http::fake(['*' => Http::response(['data' => ['messageId' => 1]])]);
    LeadContact::create(['phone' => '9121234567', 'name' => 'علی', 'owner_operator_id' => $this->agent->id]);
    expect(sendSms(['referral' => null])['ok'])->toBeTrue();
});

it('handles typed discount codes: own, foreign refused, unknown allowed, junk refused', function () {
    Http::fake(['*' => Http::response(['data' => ['messageId' => 1]])]);
    $t = SmsTemplate::create(['title' => 'd', 'provider_template_id' => 5, 'body_preview' => 'کد {discount_code}', 'parameters' => [['name' => 'code', 'placeholder' => 'discount_code']]]);
    expect($t->needsDiscountCode())->toBeTrue();
    $other = User::factory()->create(['exten' => '777']);
    CrmDiscount::create(['code' => 'MINE', 'operatorid' => $this->agent->id, 'is_active' => true]);
    CrmDiscount::create(['code' => 'THEIRS', 'operatorid' => $other->id, 'is_active' => true]);
    $s = fn ($code) => sendSms(['template' => $t->id, 'code' => $code])['ok'];

    expect($s('THEIRS'))->toBeFalse()->and($s('a b'))->toBeFalse()->and($s('http://x.ir'))->toBeFalse()->and($s(''))->toBeFalse()
        ->and($s('MINE'))->toBeTrue();
    CrmSmsMessage::query()->delete();
    expect($s('BRANDNEW'))->toBeTrue();
    Http::assertSent(fn (Request $q) => $q['parameters'] === [['name' => 'code', 'value' => 'BRANDNEW']]);
});

it('suggests only the agents own codes valid today', function () {
    $mk = fn ($code, $over = []) => CrmDiscount::create(['code' => $code, 'operatorid' => $this->agent->id, 'is_active' => true, ...$over]);
    $mk('OPEN');
    $mk('WINDOW', ['starts_at' => now()->subDays(2), 'ends_at' => now()->addDay()]);
    $mk('EXPIRED', ['ends_at' => now()->subDays(2)]);
    $mk('FUTURE', ['starts_at' => now()->addDays(2)]);
    $mk('OFF', ['is_active' => false]);
    CrmDiscount::create(['code' => 'OTHER', 'operatorid' => User::factory()->create()->id, 'is_active' => true]);

    expect($this->svc->discountSuggestions($this->agent))->toBe(['OPEN', 'WINDOW'])
        ->and(CrmDiscount::validToday()->count())->toBe(3);
});

it('lists active templates for agents and sends a test bypassing ownership and duplicates', function () {
    SmsTemplate::create(['title' => 'off', 'provider_template_id' => 9, 'body_preview' => 'x', 'parameters' => [], 'is_active' => false]);
    $list = $this->svc->templatesFor($this->agent);
    expect($list)->toHaveCount(1)->and($list[0])->toMatchArray(['id' => $this->template->id, 'needs_discount_code' => false, 'parts' => 1]);

    Http::fake(['*' => Http::response(['data' => ['messageId' => 1]])]);
    $admin = User::factory()->create()->assignRole(Roles::SALES_MANAGER);
    expect($this->svc->sendTest($admin, $this->template, '09120000001')['ok'])->toBeTrue()
        ->and($this->svc->sendTest($admin, $this->template, '09120000001')['ok'])->toBeTrue()
        ->and(CrmSmsMessage::where('operator_id', $admin->id)->count())->toBe(2);
});
