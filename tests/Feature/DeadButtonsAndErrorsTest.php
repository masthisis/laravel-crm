<?php

use App\Enums\SourceType;
use App\Filament\Admin\Pages\CommissionManager;
use App\Filament\Admin\Pages\ConversionReport;
use App\Filament\Admin\Resources\LeadIntegrationResource;
use App\Filament\Admin\Resources\LeadSourceResource;
use App\Filament\Agent\Pages\MyReferrals;
use App\Models\CrmReferral;
use App\Models\LeadIntegration;
use App\Models\LeadSource;
use App\Models\SmsTemplate;
use App\Models\User;
use App\Services\Customers\LegacyCustomerWriter;
use App\Services\Phone\PbxService;
use App\Support\Roles;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

function deadUser(string $role, array $attrs = []): User
{
    $u = User::factory()->create($attrs);
    $u->assignRole($role);

    return $u;
}

it('notifies instead of dispatching a dead toast', function () {
    Filament::setCurrentPanel(Filament::getPanel('agent'));
    $agent = deadUser(Roles::SALES_AGENT, ['exten' => '107']);
    $ref = CrmReferral::query()->create(['phone' => '9121112223', 'reagent_code' => '109', 'lead_type' => 'app_moshavare', 'status' => '1', 'referred_at' => now()]);

    Livewire::actingAs($agent)->test(MyReferrals::class)
        ->call('confirmReject', $ref->id, '26', 'شماره اشتباه')
        ->assertNotified('این ارجاع به شما اختصاص داده نشده است');

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Livewire::actingAs(deadUser(Roles::SALES_MANAGER))->test(CommissionManager::class)
        ->call('recordPayout')
        ->assertNotified('کارشناس انتخاب نشده است.');
});

it('shows the call button only once a call app is configured, and never mentions SMS', function () {
    Filament::setCurrentPanel(Filament::getPanel('agent'));
    config(['crm.pbx.bridge' => '']);
    $agent = deadUser(Roles::SALES_AGENT, ['exten' => '107']);
    CrmReferral::query()->create(['phone' => '9121112223', 'reagent_code' => '107', 'lead_type' => 'app_moshavare', 'status' => '1', 'referred_at' => now()]);
    $this->actingAs($agent);

    expect(PbxService::enabled())->toBeFalse();
    Livewire::test(MyReferrals::class)
        ->assertDontSee('فعال نیست')
        ->assertDontSee('پیامک')
        ->assertDontSeeHtml('data-act="sms"')
        ->assertDontSeeHtml('data-act="dial"');

    config(['crm.pbx.bridge' => 'http://call-app.test']);
    Livewire::test(MyReferrals::class)->assertSeeHtml('data-act="dial"')->assertDontSeeHtml('data-act="sms"');

    // SMS enabled (key + an active template): the button appears on the referral card.
    config(['crm.sms.api_key' => 'k']);
    SmsTemplate::create(['title' => 'معرفی', 'provider_template_id' => 1, 'is_active' => true, 'body_preview' => 'سلام {lead_name}', 'parameters' => [['name' => 'n', 'placeholder' => 'lead_name']]]);
    Livewire::test(MyReferrals::class)->assertSeeHtml('data-act="sms"')->assertDontSee('فعال نیست');
});

it('hides legacy write actions while the write connection has no credentials', function () {
    config(['database.connections.legacy_write' => ['username' => 'crm_writer', 'password' => '']]);
    expect(LegacyCustomerWriter::enabled())->toBeFalse();

    config(['database.connections.legacy_write.password' => 'secret']);
    expect(LegacyCustomerWriter::enabled())->toBeTrue();
});

it('shows a visible error when the conversion report cannot reach legacy', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    config(['crm.legacy.enabled' => false]);

    Livewire::actingAs(deadUser(Roles::SALES_MANAGER))->test(ConversionReport::class)
        ->call('calculate')
        ->assertNotified();
});

it('creates a source without a type and keeps the db default', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::actingAs(deadUser(Roles::SALES_MANAGER))->test(LeadSourceResource\Pages\CreateLeadSource::class)
        ->fillForm(['name' => 'منبع تست', 'slug' => 'test-src'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(LeadSource::query()->where('slug', 'test-src')->firstOrFail()->type)->toBe(SourceType::Manual);
});

it('offers copyable code for embed and webhook integrations', function () {
    $source = LeadSource::create(['name' => 's', 'slug' => 's']);
    $embed = LeadIntegration::create(['lead_source_id' => $source->id, 'driver' => 'form_embed', 'token' => 'x', 'is_active' => true]);
    $hook = LeadIntegration::create(['lead_source_id' => $source->id, 'driver' => 'webhook', 'token' => 'y', 'is_active' => true]);

    expect(LeadIntegrationResource::codeEntries($embed)[1]->getState())->toContain('<iframe src="'.route('leads.embed-form', $embed))
        ->and(LeadIntegrationResource::codeEntries($hook)[0]->getState())->toBe('POST '.url('/api/leads'));
});

it('shows the success banner after an embedded form post', function () {
    $source = LeadSource::create(['name' => 'b', 'slug' => 'b']);
    $embed = LeadIntegration::create(['lead_source_id' => $source->id, 'driver' => 'form_embed', 'token' => 'z', 'is_active' => true]);

    // /api/leads has no session: the outcome must travel in the redirect URL, not a flash.
    $this->post('/api/leads', ['integration_id' => $embed->id, 'name' => 'Ali', 'phone' => '09121234567'])
        ->assertRedirect(route('leads.embed-form', ['integration' => $embed->id, 'submitted' => 1]));
    $this->get(route('leads.embed-form', ['integration' => $embed->id, 'submitted' => 1]))->assertSee('سپاس‌گزاریم');

    // A rejected post comes back to the same form with an error, not to /embed/leads/0.
    $this->post('/api/leads', ['integration_id' => $embed->id, 'name' => '', 'phone' => ''])
        ->assertRedirect(route('leads.embed-form', ['integration' => $embed->id, 'error' => 1]));
    $this->get(route('leads.embed-form', ['integration' => $embed->id, 'error' => 1]))->assertSee('درخواست ثبت نشد');
});

it('serves no embeddable form for a webhook integration (its posts need the token)', function () {
    $source = LeadSource::create(['name' => 'w', 'slug' => 'w']);
    $hook = LeadIntegration::create(['lead_source_id' => $source->id, 'driver' => 'webhook', 'token' => 'w', 'is_active' => true]);

    $this->get(route('leads.embed-form', $hook))->assertNotFound();
});
