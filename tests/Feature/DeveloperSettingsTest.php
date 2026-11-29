<?php

use App\Filament\Admin\Pages\DeveloperSettings;
use App\Models\CrmSetting;
use App\Models\User;
use App\Services\Legacy\LegacyConnectionTester;
use App\Support\CrmSettings;
use App\Support\Roles;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/** «تنظیمات توسعه‌دهنده»: panel values override .env, secrets stay encrypted and are kept when left blank. */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->developer = User::factory()->create()->assignRole(Roles::DEVELOPER);
});

it('saves the connection, overrides .env and keeps a blank password', function () {
    config(['database.connections.legacy.password' => 'from-env']);

    Livewire::actingAs($this->developer)->test(DeveloperSettings::class)
        ->fillForm(['legacy_enabled' => true, 'legacy_host' => 'db.internal', 'legacy_port' => 3307, 'legacy_database' => 'alireza3_new',
            'legacy_username' => 'crm_ro', 'legacy_password' => 's3cret'])
        ->call('save')->assertHasNoFormErrors();

    expect(config('database.connections.legacy.host'))->toBe('db.internal')
        ->and(config('database.connections.legacy_write.host'))->toBe('db.internal') // the reply user uses the same server
        ->and(config('database.connections.legacy.port'))->toBe(3307)
        ->and(config('database.connections.legacy.password'))->toBe('s3cret')
        ->and(config('crm.legacy.enabled'))->toBeTrue()
        ->and(DB::table('crm_settings')->where('key', 'legacy_password')->value('value'))->not->toContain('s3cret');

    Livewire::actingAs($this->developer)->test(DeveloperSettings::class)
        ->assertFormSet(['legacy_host' => 'db.internal', 'legacy_password' => null]) // secrets are never shown back
        ->fillForm(['legacy_host' => 'db2.internal', 'legacy_password' => ''])
        ->call('save');

    expect(CrmSetting::query()->where('key', 'legacy_password')->sole()->value)->toBe('s3cret')
        ->and(config('database.connections.legacy.host'))->toBe('db2.internal');
});

it('applies saved values on the next boot', function () {
    CrmSettings::save(['legacy_timeout' => 20, 'sms_api_key' => 'k'], null);
    config(['crm.legacy.statement_timeout_seconds' => 5, 'crm.sms.api_key' => null]);

    CrmSettings::apply();

    expect(config('crm.legacy.statement_timeout_seconds'))->toBe(20)->and(config('crm.sms.api_key'))->toBe('k');
});

it('tests a connection without saving it', function () {
    $file = sys_get_temp_dir().'/crm-probe-'.getmypid().'.sqlite';
    touch($file);
    $sqlite = ['driver' => 'sqlite', 'database' => $file, 'prefix' => ''];
    $tester = app(LegacyConnectionTester::class);

    expect($tester->test($sqlite))->toMatchArray(['ok' => false])
        ->and($tester->test($sqlite)['missing'])->toContain('rayan_users');

    expect($tester->test(['driver' => 'sqlite', 'database' => '/nonexistent/dir/x.sqlite', 'prefix' => ''])['message'])->toStartWith('اتصال برقرار نشد');
    expect(CrmSetting::query()->count())->toBe(0);
    @unlink($file);
});

it('is closed to the sales manager', function () {
    $this->actingAs(User::factory()->create()->assignRole(Roles::SALES_MANAGER));

    $this->get(DeveloperSettings::getUrl())->assertForbidden();
});

it('checks the SMS key by reading the credit, without sending', function () {
    Http::fake(['*/v1/credit' => Http::response(['status' => 1, 'data' => 1500]), '*' => Http::response([], 500)]);

    Livewire::actingAs($this->developer)->test(DeveloperSettings::class)
        ->fillForm(['sms_api_key' => 'k', 'sms_base_url' => 'https://api.sms.ir'])
        ->callAction('testSms')
        ->assertNotified();

    Http::assertSentCount(1);
    Http::assertSent(fn ($r) => $r->hasHeader('x-api-key', 'k') && str_ends_with($r->url(), '/v1/credit'));
});
