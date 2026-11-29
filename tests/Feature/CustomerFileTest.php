<?php

use App\Filament\Admin\Pages\CustomerFile as AdminCustomerFile;
use App\Filament\Agent\Pages\CustomerFile as AgentCustomerFile;
use App\Models\CrmReferral;
use App\Models\Customer;
use App\Models\CustomerAdminLog;
use App\Models\User;
use App\Services\Customers\CustomerActionRefused;
use App\Services\Customers\CustomerFileService;
use App\Services\Customers\LegacyCustomerWriter;
use App\Services\Customers\PwaImpersonationClient;
use App\Support\Persian;
use App\Support\Roles;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Concerns\UsesLegacyDatabase;

uses(RefreshDatabase::class, UsesLegacyDatabase::class);

/** پرونده مشتری (spec 07): read, the four actions, and who sees what. */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->bootLegacyDatabase();

    $this->userId = $this->legacyInsert('rayan_users', [
        'name' => 'Maryam', 'family' => 'Rahimi', 'phone' => '9121112223', 'phone2' => null, 'phone3' => null,
        'wallet' => 50000, 'blocked' => 0, 'kyc' => 1, 'support_days' => 90, 'support_date' => null, 'date' => '2026-01-01 10:00:00',
    ]);
    $this->legacyInsert('rayan_product_child', ['id' => 62, 'name' => 'اشتراک 3 ماهه اپلیکیشن', 'status' => 'true']);
    $paid = $this->legacyInsert('rayan_prefactor_group', ['user_id' => $this->userId, 'status' => 2, 'total' => '1,500,000', 'pay_type' => 4, 'discount' => 'vip107', 'reagent_code' => '107', 'date' => '2026-10-01 10:00:00', 'update_date' => '2026-10-01 10:05:00']);
    $this->legacyInsert('rayan_prefactor_sub', ['prefactor_group' => $paid, 'prodcut_id' => 62, 'product_name' => '', 'price' => '1500000', 'one_price' => '1500000']);
    $cart = $this->legacyInsert('rayan_prefactor_group', ['user_id' => $this->userId, 'status' => 1, 'total' => '900000', 'pay_type' => 2, 'date' => '2026-11-01 10:00:00', 'update_date' => null]);
    $this->legacyInsert('rayan_prefactor_sub', ['prefactor_group' => $cart, 'prodcut_id' => 62, 'product_name' => '', 'price' => '900000', 'one_price' => '900000']);
    $this->legacyInsert('rayan_app_subscriptions', ['user_id' => $this->userId, 'plan_type' => '3 MONTH', 'start_date' => now()->subDays(80)->toDateTimeString(), 'end_date' => now()->addDays(10)->toDateTimeString(), 'type' => 'paid', 'is_renewal' => 0]);
    $this->installmentId = $this->legacyInsert('rayan_installment', ['user_id' => (string) $this->userId, 'product_id' => '62', 'amount' => '300000', 'status' => '0', 'dodate' => now()->subDay()->toDateTimeString()]);
    $this->ticketId = $this->legacyInsert('rayan_ticket_group', ['user_id' => $this->userId, 'subject' => 'ورود به اپ', 'departmentsupport' => 1, 'status' => 1, 'date' => '2026-11-10 10:00:00']);
    $this->legacyInsert('rayan_ticket_sub', ['ticket_id' => $this->ticketId, 'user_id' => $this->userId, 'message' => 'سلام', 'admin' => 0, 'date' => '2026-11-10 10:00:00']);

    $this->files = app(CustomerFileService::class);
    $this->subject = $this->files->subject($this->userId, null);
});

function crmUser(string $role, array $attributes = []): User
{
    $user = User::factory()->create($attributes);
    $user->assignRole($role);

    return $user;
}

it('builds the file from the legacy account', function () {
    $purchases = $this->files->purchases($this->subject, true);

    expect($this->files->header($this->subject)['name'])->toBe('Maryam Rahimi')
        ->and($purchases['summary']['paid_count'])->toBe(1)
        ->and($purchases['summary']['spent'])->toBe(1500000)
        ->and($purchases['summary']['discount_codes'])->toBe(['vip107'])
        ->and($purchases['orders'][1]['items'][0]['name'])->toBe('اشتراک 3 ماهه اپلیکیشن')
        ->and($this->files->subscription($this->subject)['summary']['state'])->toBe('active');

    $points = implode("\n", $this->files->talkingPoints($this->subject));
    expect($points)->toContain('فرصت تمدید')
        ->toContain('سبد پرداخت‌نشده')
        ->toContain('قسط سررسید گذشته');
});

it('opens a phone-only file for a number without an account', function () {
    $subject = $this->files->subject(null, '09350000000');

    expect($subject['user'])->toBeNull()
        ->and($subject['phones'])->toBe(['9350000000'])
        ->and($this->files->purchases($subject, true)['orders'])->toBe([]);
});

it('shows order amounts to an agent only for a customer referred to them', function () {
    $mine = crmUser(Roles::SALES_AGENT, ['exten' => '107']);
    $other = crmUser(Roles::SUPPORT_AGENT, ['exten' => '108']);
    CrmReferral::query()->create(['phone' => '9121112223', 'reagent_code' => '107', 'lead_type' => 'app_moshavare', 'status' => '1', 'referred_at' => now()]);

    expect($this->files->canSeeAmounts($mine, $this->subject))->toBeTrue()
        ->and($this->files->canSeeAmounts($other, $this->subject))->toBeFalse()
        ->and($this->files->purchases($this->subject, false)['summary']['spent'])->toBeNull()
        ->and($this->files->canSeeAmounts(crmUser(Roles::CRM_MANAGER), $this->subject))->toBeTrue();
});

it('renders the page in both panels and survives a disabled legacy DB', function () {
    $manager = crmUser(Roles::SALES_MANAGER);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Livewire::actingAs($manager)->test(AdminCustomerFile::class, ['userId' => $this->userId])
        ->assertSee('Maryam Rahimi')
        ->call('showTab', 'purchases')->assertSee(Persian::toman(1500000))
        ->call('showTab', 'tickets')->assertSee('ورود به اپ');

    Filament::setCurrentPanel(Filament::getPanel('agent'));
    Livewire::actingAs(crmUser(Roles::SALES_AGENT, ['exten' => '109']))->test(AgentCustomerFile::class, ['userId' => $this->userId])
        ->call('showTab', 'purchases')->assertDontSee(Persian::toman(1500000)); // not referred to this agent

    config(['crm.legacy.enabled' => false]);
    Livewire::actingAs($manager)->test(AgentCustomerFile::class, ['userId' => $this->userId])
        ->assertSee('اتصال سامانه قدیمی غیرفعال است');
});

it('offers no user edit or installment payment, even with the write connection configured', function () {
    config(['database.connections.legacy_write.username' => 'crm_writer', 'database.connections.legacy_write.password' => 'secret']);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::actingAs(crmUser(Roles::SALES_MANAGER))->test(AdminCustomerFile::class, ['userId' => $this->userId])
        ->assertDontSeeHtml("mountAction('editUser'")
        ->call('showTab', 'purchases')->assertDontSeeHtml("mountAction('payInstallment'");
});

it('replies to a ticket escaped, and refuses a reply that changes nothing', function () {
    $writer = app(LegacyCustomerWriter::class);
    $agent = crmUser(Roles::SUPPORT_AGENT);

    $writer->replyTicket($agent, $this->ticketId, '<b>سلام</b>', 2);

    expect(DB::connection('legacy')->table('rayan_ticket_sub')->where('admin', 1)->value('response'))->toBe('&lt;b&gt;سلام&lt;/b&gt;')
        ->and(DB::connection('legacy')->table('rayan_ticket_group')->value('status'))->toBe(2)
        ->and(CustomerAdminLog::query()->where('action', 'ticket_reply')->count())->toBe(1);

    expect(fn () => $writer->replyTicket($agent, $this->ticketId, '  ', 2))->toThrow(CustomerActionRefused::class);
});

it('asks the PWA for a one-time link and audits it', function () {
    config(['crm.pwa.url' => 'https://pwa.test', 'crm.pwa.api_url' => 'https://pwa.test/api', 'crm.pwa.impersonation_secret' => 's3cret']);
    Http::fake(['pwa.test/api/impersonation/links' => Http::response(['token' => 't', 'path' => '/user/impersonate?token=t', 'expires_in' => 120])]);
    $agent = crmUser(Roles::SALES_AGENT, ['name' => 'Ali']);

    $url = app(PwaImpersonationClient::class)->link($agent, $this->userId, '9121112223');

    expect($url)->toBe('https://pwa.test/user/impersonate?token=t')
        ->and(CustomerAdminLog::query()->where('action', 'impersonate')->first()->details)->toBe(['target' => 'pwa']);
    Http::assertSent(fn ($request) => $request->hasHeader('X-Impersonation-Key', 's3cret')
        && $request['phone'] === '9121112223' && $request['operator'] === 'Ali #'.$agent->id);
});

it('maps PWA refusals to clear errors', function (callable $fake, int $code) {
    config(['crm.pwa.url' => 'https://pwa.test', 'crm.pwa.api_url' => 'https://pwa.test/api', 'crm.pwa.impersonation_secret' => 's3cret']);
    Http::fake(['*' => $fake]);

    expect(fn () => app(PwaImpersonationClient::class)->link(crmUser(Roles::SALES_MANAGER), $this->userId, '9121112223'))
        ->toThrow(fn (CustomerActionRefused $e) => expect($e->getCode())->toBe($code));
    expect(CustomerAdminLog::query()->count())->toBe(0);
})->with([
    'no such user' => [fn () => Http::response(['message' => 'x'], 422), 422],
    'bad key' => [fn () => Http::response('', 404), 502],
    'unreachable' => [fn () => throw new ConnectionException('down'), 502],
]);

it('refuses impersonation while the PWA is not configured', function () {
    config(['crm.pwa.url' => null]);

    expect(fn () => app(PwaImpersonationClient::class)->link(crmUser(Roles::SALES_MANAGER), $this->userId, '9121112223'))
        ->toThrow(fn (CustomerActionRefused $e) => expect($e->getCode())->toBe(503));
});

it('lets an agent add a note and a reminder from the file', function () {
    $agent = crmUser(Roles::SALES_AGENT, ['exten' => '107']);
    Filament::setCurrentPanel(Filament::getPanel('agent'));

    Livewire::actingAs($agent)->test(AgentCustomerFile::class, ['userId' => $this->userId])
        ->callAction('addNote', ['subject' => 'پیگیری', 'content' => 'تماس گرفته شد'])
        ->assertHasNoActionErrors()
        ->callAction('setReminder', ['reminder_at' => now()->addDay()->format('Y-m-d H:i:s')])
        ->assertHasNoActionErrors();

    $customer = Customer::query()->findOrFail($this->userId); // the mirror row, id = legacy user id
    expect($customer->crmNotes()->first()->subject)->toBe('پیگیری')
        ->and($customer->reminder_operator_id)->toBe($agent->id);
});

it('does not render buttons for capabilities that are not configured', function () {
    config(['crm.pbx.bridge' => '', 'crm.pwa.url' => '', 'database.connections.legacy_write.password' => '']);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::actingAs(crmUser(Roles::SALES_MANAGER, ['exten' => '101']))->test(AdminCustomerFile::class, ['userId' => $this->userId])
        ->assertSeeHtml("mountAction('addNote'")
        ->assertDontSeeHtml("mountAction('editUser'")
        ->assertDontSeeHtml("mountAction('impersonate'")
        ->assertDontSeeHtml("mountAction('dial'")
        ->call('showTab', 'tickets')->assertDontSeeHtml("mountAction('replyTicket'");
});
