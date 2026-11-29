<?php

use App\Filament\Admin\Resources\LeadResource\Pages\ViewLead;
use App\Filament\Agent\Pages\CustomerFile;
use App\Filament\Agent\Pages\MyReferrals;
use App\Filament\Agent\Pages\Notes;
use App\Filament\Agent\Pages\Reminders;
use App\Filament\Agent\Widgets\MyDashboardTables;
use App\Models\CrmNote;
use App\Models\CrmOncall;
use App\Models\CrmReferral;
use App\Models\Customer;
use App\Models\LeadContact;
use App\Models\LeadEntry;
use App\Models\LeadSource;
use App\Models\User;
use App\Services\Agent\ReminderAgenda;
use App\Services\Customers\CustomerFileService;
use App\Services\Leads\AgentBoardService;
use App\Services\Leads\LeadCaptureService;
use App\Services\Phone\WorkspaceService;
use App\Support\Roles;
use Database\Seeders\CrmLookupSeeder;
use Database\Seeders\LeadServiceSourceSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\UsesLegacyDatabase;

uses(RefreshDatabase::class, UsesLegacyDatabase::class);

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    (new CrmLookupSeeder)->run();
    (new LeadServiceSourceSeeder)->run();
    $this->bootLegacyDatabase();
    Filament::setCurrentPanel(Filament::getPanel('agent'));
    $this->agent = User::factory()->create(['exten' => '107']);
    $this->agent->assignRole(Roles::SALES_AGENT);
    $this->other = User::factory()->create(['exten' => '109']);
    $this->other->assignRole(Roles::SUPPORT_AGENT);
    $this->admin = User::factory()->create();
    $this->admin->assignRole(Roles::SALES_MANAGER);
    $this->lead = LeadContact::query()->create(['phone' => '9121110001', 'name' => 'علی', 'family' => 'رضایی']);
    $this->ws = app(WorkspaceService::class);
});

function leadCard(string $phone = '9121110001', string $exten = '107'): CrmReferral
{
    return CrmReferral::query()->create(['phone' => $phone, 'reagent_code' => $exten, 'lead_type' => 'app_moshavare', 'status' => '1', 'referred_at' => now()->subDay(), 'name' => 'n']);
}

/** Query count of one call, with the log reset around it. */
function countQueries(callable $call): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $call();
    $n = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $n;
}

it('attaches a note to the explicit lead, else to the lead of the customer phones, else to none', function () {
    $c = Customer::query()->create(['name' => 'x', 'phone' => '9121110001']);
    $explicit = LeadContact::query()->create(['phone' => '9121110009']);

    expect($this->ws->addNote($c->id, $this->agent, 's', 'm', leadContactId: $explicit->id, referralId: 5))
        ->lead_contact_id->toBe($explicit->id)->crm_referral_id->toBe(5)
        ->and($this->ws->addNote($c->id, $this->agent, 's', 'm')->lead_contact_id)->toBe($this->lead->id)
        ->and($this->ws->addNote(0, $this->agent, 's', 'm')->lead_contact_id)->toBeNull();
});

it('resolves a customer with several contacts by the latest owner assignment, never-assigned last', function () {
    $c = Customer::query()->create(['name' => 'x', 'phone' => '9121110003', 'phone2' => '9121110002']);
    $second = LeadContact::query()->create(['phone' => '9121110002', 'owner_assigned_at' => now()->subDay()]);
    $third = LeadContact::query()->create(['phone' => '9121110003', 'customer_id' => $c->id, 'owner_assigned_at' => now()]);

    expect(LeadContact::forPhones(['9121110003', '9121110002'], $c->id)->id)->toBe($third->id);
    $third->update(['owner_assigned_at' => null]);
    expect(LeadContact::forPhones(['9121110003', '9121110002'], $c->id)->id)->toBe($second->id);
});

it('attaches notes written from a referral card, an oncall card, the reminders page and the notes page', function () {
    $ref = leadCard();
    $oncall = CrmOncall::query()->create(['phone' => '9121110001', 'operator_id' => $this->agent->id, 'queued_at' => now()]);

    $board = Livewire::actingAs($this->agent)->test(MyReferrals::class);
    $board->call('saveNote', 'referral', $ref->id, 'کارت', 'متن')->call('saveNote', 'oncall', $oncall->id, 'شماره', 'متن');
    Livewire::actingAs($this->agent)->test(Reminders::class)->call('addNote', '9121110001', 'یادآوری', 'متن');
    Livewire::actingAs($this->agent)->test(Notes::class)->call('compose', '09121110001', 'صفحه', null, null, 'متن');

    $notes = CrmNote::query()->orderBy('id')->get();
    expect($notes)->toHaveCount(4)->and($notes->pluck('lead_contact_id')->unique()->all())->toBe([$this->lead->id])
        ->and($notes[0]->crm_referral_id)->toBe($ref->id)->and($notes[1]->crm_referral_id)->toBeNull();
});

it('records a call outcome against the lead of the phone', function () {
    $oncall = CrmOncall::query()->create(['phone' => '9121110001', 'operator_id' => $this->agent->id, 'queued_at' => now()]);

    $this->ws->recordOutcome($oncall, $this->agent, 1, '');

    expect(CrmNote::query()->firstOrFail()->lead_contact_id)->toBe($this->lead->id);
});

it('lists «یادداشت‌های لید» for the dialog: own for an agent, everyone with the author for an admin', function () {
    $ref = leadCard();
    $this->ws->addNote(0, $this->agent, 'من', str_repeat('الف', 400), leadContactId: $this->lead->id);
    $this->ws->addNote(0, $this->other, 'او', 'متن دیگری', leadContactId: $this->lead->id);

    $mine = Livewire::actingAs($this->agent)->test(MyReferrals::class)->call('leadNotes', 'referral', $ref->id)->effects['returns'][0];
    $all = $this->ws->leadNotes($this->admin, $this->lead->id);

    expect($mine)->toHaveCount(1)->and($mine[0]['subject'])->toBe('من')->and($mine[0])->not->toHaveKey('author')
        ->and(mb_strlen($mine[0]['text']))->toBeLessThanOrEqual(301)
        ->and(array_column($all, 'author'))->toBe([$this->other->name, $this->agent->name]);
    // Someone else's card gives nothing away.
    expect(Livewire::actingAs($this->other)->test(MyReferrals::class)->call('leadNotes', 'referral', $ref->id)->effects['returns'][0])->toBe([]);
});

it('returns the new note from saveNote so the dialog can append it', function () {
    $ref = leadCard();

    $r = Livewire::actingAs($this->agent)->test(MyReferrals::class)->call('saveNote', 'referral', $ref->id, 'جدید', 'متن جدید')->effects['returns'][0];

    expect($r['ok'])->toBeTrue()->and($r['note']['subject'])->toBe('جدید')->and($r['note']['text'])->toBe('متن جدید');
});

it('shows each agent only their own note on the board card and in the agenda «why»', function () {
    leadCard();
    leadCard('9121110001', '109');
    $this->ws->addNote(0, $this->agent, 'یادداشت من', 'm', leadContactId: $this->lead->id);
    $this->ws->addNote(0, $this->other, 'یادداشت او', 'm', leadContactId: $this->lead->id);

    $note = fn (User $u) => collect(app(AgentBoardService::class)->board($u)['columns'])->flatMap(fn ($c) => $c['cards'])->pluck('note')->first();
    expect($note($this->agent))->toBe('یادداشت من')->and($note($this->other))->toBe('یادداشت او');

    $why = fn (User $u) => app(ReminderAgenda::class)->withContext(collect([['phone' => '9121110001', 'note' => null, 'source_id' => null, 'customer_id' => null]]), $u)->first()['why'];
    expect($why($this->agent))->toBe('یادداشت من')->and($why($this->other))->toBe('یادداشت او');
});

it('still previews a note written before notes had a lead (customer fallback)', function () {
    $c = Customer::query()->create(['name' => 'x', 'phone' => '9121110001']);
    $this->lead->update(['customer_id' => $c->id]);
    leadCard();
    $old = $this->ws->addNote($c->id, $this->agent, 'قدیمی', 'm');
    $old->update(['lead_contact_id' => null]);

    expect(collect(app(AgentBoardService::class)->board($this->agent)['columns'])->flatMap(fn ($c) => $c['cards'])->pluck('note')->first())->toBe('قدیمی');
});

it('keeps the board note-preview queries constant from 5 to 40 cards', function () {
    $count = function (int $n): int {
        CrmNote::query()->delete();
        CrmReferral::query()->delete();
        foreach (range(1, $n) as $i) {
            $phone = '91288'.str_pad((string) $i, 5, '0', STR_PAD_LEFT);
            $lead = LeadContact::query()->firstOrCreate(['phone' => $phone]);
            leadCard($phone);
            $this->ws->addNote(0, $this->agent, "s{$i}", 'm', leadContactId: $lead->id);
        }

        return countQueries(fn () => app(AgentBoardService::class)->board($this->agent));
    };

    $count(2); // warm the one-off caches (permissions, schema)
    expect($count(40))->toBe($count(5));
});

it('shows the lead notes in the customer file CRM tab, own for agents, all with authors for admins, also for a phone-only file', function () {
    $this->ws->addNote(0, $this->agent, 'من', 'متن من', leadContactId: $this->lead->id);
    $this->ws->addNote(0, $this->other, 'او', 'متن او', leadContactId: $this->lead->id);
    $subject = ['user' => null, 'user_id' => null, 'phone' => '9121110001', 'phones' => ['9121110001']];
    $files = app(CustomerFileService::class);

    $mine = $files->crm($subject, $this->agent)['notes'];
    $theirs = $files->crm($subject, $this->other)['notes'];
    $all = $files->crm($subject, $this->admin)['notes'];

    expect(array_column($mine, 'subject'))->toBe(['من'])->and(array_column($theirs, 'subject'))->toBe(['او'])
        ->and(array_column($all, 'operator'))->toContain($this->agent->name, $this->other->name);
});

it('backfills notes to a lead without data loss and leaves orphans alone, twice', function () {
    $c = Customer::query()->create(['name' => 'x', 'phone' => '9121110001']);
    $linked = Customer::query()->create(['name' => 'y', 'phone' => '9129999999']);
    $byLink = LeadContact::query()->create(['phone' => '9121110055', 'customer_id' => $linked->id]);
    foreach ([$c->id, $linked->id, 0, 777] as $customerId) {
        CrmNote::query()->create(['customer_id' => $customerId, 'operator_id' => $this->agent->id, 'subject' => 's', 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    $migration = require database_path('migrations/2026_11_24_000001_add_lead_to_crm_notes.php');
    $migration->up();
    $migration->up();

    expect(CrmNote::query()->orderBy('id')->pluck('lead_contact_id')->all())->toBe([$this->lead->id, $byLink->id, null, null])
        ->and(CrmNote::query()->count())->toBe(4);
});

it('adds a note from the lead page of the admin, attached to the lead, and lists all authors', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $source = LeadSource::query()->where('slug', 'starttraining')->firstOrFail();
    $entry = LeadEntry::query()->findOrFail(app(LeadCaptureService::class)->capture($source, ['phone' => '9121110077', 'name' => 'Open', 'origin_ref' => 'o'])->entryId);
    $this->ws->addNote(0, $this->agent, 'از کارشناس', 'متن کارشناس', leadContactId: $entry->contact->id);

    Livewire::actingAs($this->admin)->test(ViewLead::class, ['record' => $entry->id])
        ->assertSee('یادداشت‌های لید')->assertSee('از کارشناس')->assertSee($this->agent->name)
        ->callAction('addNote', ['subject' => 'از مدیر', 'content' => 'متن مدیر'])->assertHasNoActionErrors()
        ->assertSee('از مدیر');

    expect(CrmNote::query()->where('subject', 'از مدیر')->value('lead_contact_id'))->toBe($entry->contact->id);
});

it('labels each notes-page row with its lead, filters by ?lead and keeps the query count constant', function () {
    $other = LeadContact::query()->create(['phone' => '9121110002', 'name' => 'دیگری']);
    $this->ws->addNote(0, $this->agent, 'برای علی', 'm', leadContactId: $this->lead->id);
    $this->ws->addNote(0, $this->agent, 'برای دیگری', 'm', leadContactId: $other->id);

    Livewire::actingAs($this->agent)->test(Notes::class)->assertSee('یادداشت‌های لید')
        ->set('lead', $this->lead->id)->assertSee('برای علی')->assertDontSee('برای دیگری');

    $count = function (int $n): int {
        CrmNote::query()->delete();
        foreach (range(1, $n) as $i) {
            $lead = LeadContact::query()->firstOrCreate(['phone' => '91277'.str_pad((string) $i, 5, '0', STR_PAD_LEFT)]);
            $this->ws->addNote(0, $this->agent, "s{$i}", 'm', leadContactId: $lead->id);
        }
        $page = Livewire::actingAs($this->agent)->test(Notes::class);

        return countQueries(fn () => $page->call('$refresh'));
    };
    expect($count(25))->toBe($count(5));
});

it('loads the dashboard notes panel with a constant number of queries', function () {
    $count = function (int $n): int {
        CrmNote::query()->delete();
        foreach (range(1, $n) as $i) {
            $c = Customer::query()->create(['name' => "c{$i}", 'phone' => '91266'.str_pad((string) $i, 5, '0', STR_PAD_LEFT)]);
            $this->ws->addNote($c->id, $this->agent, "s{$i}", 'm', 1);
        }
        $widget = Livewire::actingAs($this->agent)->test(MyDashboardTables::class, ['panel' => 'notes'])->instance();

        return countQueries(fn () => $widget->rows());
    };

    expect($count(20))->toBe($count(3));
});

it('attaches a customer-file note to the lead of the file, for an account and for a bare phone', function () {
    $userId = $this->legacyInsert('rayan_users', [
        'name' => 'Maryam', 'family' => 'Rahimi', 'phone' => '9121110001', 'phone2' => null, 'phone3' => null,
        'wallet' => 0, 'blocked' => 0, 'kyc' => 1, 'support_days' => 0, 'support_date' => null, 'date' => '2026-01-01 10:00:00',
    ]);
    $page = fn (array $props) => Livewire::actingAs($this->agent)->test(CustomerFile::class, $props);

    $page(['userId' => $userId])->callAction('addNote', ['subject' => 'حساب', 'content' => 'متن'])->assertHasNoActionErrors();
    $phoneOnly = LeadContact::query()->create(['phone' => '9121110088']);
    $page(['phone' => '9121110088'])->callAction('addNote', ['subject' => 'شماره', 'content' => 'متن'])->assertHasNoActionErrors();

    expect(CrmNote::query()->where('subject', 'حساب')->value('lead_contact_id'))->toBe($this->lead->id)
        ->and(CrmNote::query()->where('subject', 'شماره')->value('lead_contact_id'))->toBe($phoneOnly->id);
});
