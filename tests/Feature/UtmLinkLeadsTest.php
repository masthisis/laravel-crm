<?php

use App\Filament\Admin\Resources\LeadResource\Pages\ListLeads;
use App\Filament\Admin\Resources\LeadResource\Pages\ViewLead;
use App\Filament\Admin\Resources\UtmLinkResource\Pages\ListUtmLinks;
use App\Models\LeadEntry;
use App\Models\User;
use App\Models\UtmLink;
use App\Services\Intake\UtmLinkSync;
use App\Services\Leads\LegacyCopyService;
use App\Services\Leads\ReferralService;
use App\Support\Roles;
use Database\Seeders\LeadServiceSourceSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\UsesLegacyDatabase;

uses(RefreshDatabase::class, UsesLegacyDatabase::class);

/** UTM dashboard links and their leads (U1–U5). */
beforeEach(function () {
    (new LeadServiceSourceSeeder)->run();
    $this->bootLegacyDatabase();
    $this->sync = app(UtmLinkSync::class);

    $this->legacyInsert('utm_link', ['id' => 1, 'display_name' => 'Instagram autumn', 'destination_url' => 'https://x.test/a', 'utm_source' => 'instagram', 'utm_campaign' => 'autumn', 'origin' => 'dashboard', 'created_at' => '2026-11-01 08:00:00']);
    $this->legacyInsert('utm_link', ['id' => 2, 'display_name' => null, 'utm_source' => 'google', 'origin' => 'automatic', 'created_at' => '2026-11-01 08:00:00']);
    $this->legacyInsert('rayan_users', ['id' => 50, 'name' => 'Sara', 'family' => 'A', 'phone' => '9125550000']);
});

function visit(int $id, int $linkId, array $attributes = []): void
{
    DB::connection('legacy')->table('utm_record')->insert($attributes + [
        'id' => $id, 'link_id' => $linkId, 'visitor_token_hash' => str_repeat('a', 64), 'visit_id' => 'v'.$id, 'utm_source' => 'instagram',
        'utm_campaign' => 'autumn', 'landing_path' => '/plans', 'created_at' => now('UTC')->subDay()->format('Y-m-d H:i:s'),
    ]);
}

it('mirrors only dashboard links and turns identified visits into leads once', function () {
    visit(1, 1, ['phone' => '9121112222', 'identification_type' => 'lead', 'identified_at' => '2026-11-20 06:30:00']);
    visit(2, 1, ['user_id' => 50, 'identification_type' => 'signup', 'identified_at' => '2026-11-20 07:00:00']);
    visit(3, 1); // anonymous: no lead
    visit(4, 2, ['phone' => '9121113333', 'identification_type' => 'lead', 'identified_at' => '2026-11-20 07:00:00']); // automatic link

    expect($this->sync->syncLinks())->toBe(1)
        ->and(UtmLink::query()->pluck('legacy_id')->all())->toBe([1]);

    expect($this->sync->importVisitsChunk(0))->toMatchArray(['processed' => 2, 'done' => true]);
    $this->sync->importVisitsChunk(0); // a re-run adds nothing

    $entries = LeadEntry::query()->whereHas('source', fn ($q) => $q->where('slug', 'utm_link'))->with('contact', 'facets')->orderBy('origin_ref')->get();
    expect($entries)->toHaveCount(2)
        ->and($entries[0]->contact->phone)->toBe('9121112222')
        ->and($entries[1]->contact->phone)->toBe('9125550000') // phone of the signed-up account
        ->and($entries[1]->facets->pluck('value', 'field')->all())->toMatchArray(['link_id' => '1', 'identification_type' => 'signup', 'utm_source' => 'instagram'])
        ->and($entries[0]->captured_at->format('H:i'))->toBe('10:00'); // UTC 06:30 = Tehran 10:00
});

it('finds a visit identified after the last pass', function () {
    visit(1, 1);
    expect($this->sync->pollIdentified())->toBe(0);

    DB::connection('legacy')->table('utm_record')->where('id', 1)
        ->update(['phone' => '9121112222', 'identification_type' => 'order', 'identified_at' => now('UTC')->format('Y-m-d H:i:s')]);

    expect($this->sync->pollIdentified())->toBe(1)
        ->and(LeadEntry::query()->where('origin_ref', '1')->sole()->payload['identification_type'])->toBe('order');
});

it('lists links with their lead counts, opens a link\'s leads and filters them', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $manager = User::factory()->create()->assignRole(Roles::CRM_MANAGER);
    $agent = User::factory()->create(['exten' => '107'])->assignRole(Roles::SALES_AGENT);
    $this->legacyInsert('utm_link', ['id' => 3, 'display_name' => 'Telegram', 'utm_source' => 'telegram', 'origin' => 'dashboard', 'created_at' => '2026-11-02 08:00:00']);
    visit(1, 1, ['phone' => '9121112222', 'identification_type' => 'lead', 'identified_at' => '2026-11-20 06:30:00']);
    visit(2, 1, ['user_id' => 50, 'identification_type' => 'login', 'identified_at' => '2026-11-20 07:00:00']);
    visit(3, 3, ['phone' => '9121114444', 'identification_type' => 'lead', 'identified_at' => '2026-11-20 07:00:00']);
    $this->sync->syncLinks();
    $this->sync->importVisitsChunk(0);
    $telegramLead = LeadEntry::query()->where('origin_ref', '3')->sole();
    app(ReferralService::class)->assign('utm_link', [$telegramLead->id], [$agent->id], 'single', null, true);

    $autumn = UtmLink::query()->where('legacy_id', 1)->sole();
    $telegram = UtmLink::query()->where('legacy_id', 3)->sole();
    Livewire::actingAs($manager)->test(ListUtmLinks::class)
        ->assertCanSeeTableRecords([$autumn])
        ->assertCanNotSeeTableRecords([$telegram]) // its only lead is referred
        ->assertTableColumnStateSet('leads_count', 2, $autumn->getKey())
        ->assertTableColumnStateSet('open_count', 2, $autumn->getKey())
        ->assertTableColumnStateSet('visits', 2, $autumn->getKey())
        ->removeTableFilter('has_open')
        ->assertCanSeeTableRecords([$autumn, $telegram])
        ->filterTable('utm_source', 'telegram')
        ->assertCanSeeTableRecords([$telegram])->assertCanNotSeeTableRecords([$autumn]);

    $formLead = LeadEntry::query()->where('origin_ref', '1')->sole();
    $loginLead = LeadEntry::query()->where('origin_ref', '2')->sole();
    Livewire::actingAs($manager)->test(ListLeads::class)
        ->filterTable('utm_link', ['1'])
        ->assertCanSeeTableRecords([$formLead, $loginLead])->assertCanNotSeeTableRecords([$telegramLead])
        ->filterTable('identification_type', 'lead')
        ->assertCanSeeTableRecords([$formLead])->assertCanNotSeeTableRecords([$loginLead]);
});

it('shows the organic first touch on the lead page', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $manager = User::factory()->create()->assignRole(Roles::SALES_MANAGER);
    $this->legacyInsert('rayan_starttraining', ['id' => 9, 'name' => 'Ali', 'phone' => '09121234567', 'status' => 0, 'date' => '2026-11-20 10:00:00']);
    $this->legacyInsert('source_attribution', ['origin_table' => 'starttraining', 'origin_id' => 9, 'form' => 'footer', 'event_at' => '2026-11-20 06:30:00',
        'ft_channel' => 'search', 'ft_source' => 'google', 'ft_path' => '/blog/x', 'ft_at' => '2026-11-18 06:30:00', 'vt_channel' => 'direct']);
    app(LegacyCopyService::class)->step('starttraining');
    $entry = LeadEntry::query()->where('origin_ref', '9')->sole();

    Livewire::actingAs($manager)->test(ViewLead::class, ['record' => $entry->getRouteKey()])
        ->assertSee('search · google · /blog/x')
        ->assertSee('direct');
});
