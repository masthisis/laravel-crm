<?php

use App\Filament\Admin\Pages\InitialImports;
use App\Jobs\RunInitialImport;
use App\Models\CrmReferral;
use App\Models\LeadAssignment;
use App\Models\LeadContact;
use App\Models\User;
use App\Services\Intake\InitialImportService;
use App\Services\Legacy\LegacyReferralImporter;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Concerns\UsesLegacyDatabase;

uses(RefreshDatabase::class, UsesLegacyDatabase::class);

function legacyRef(mixed $t, int $id, string $date, string $exten = '107', string $status = '1', string $phone = '09121434278'): void
{
    DB::connection('legacy')->table('rayan_lead_referal')->insert(['id' => $id, 'lead_type' => 'lead_webinar', 'reagent_code' => $exten, 'date_refer_to' => $date,
        'phone' => $phone, 'name' => 'علی', 'family' => 'رضایی', 'status' => $status, 'description' => 'd', 'course' => null, 'agent_description' => 'x', 'user_id' => 1]);
}

beforeEach(function () {
    $this->bootLegacyDatabase();
    $this->a = User::factory()->create(['exten' => '107']);
    $this->b = User::factory()->create(['exten' => '108']);
    $this->importer = app(LegacyReferralImporter::class);
});

it('maps fields, closes status 2 and owns by the latest referral', function () {
    legacyRef($this, 1, '2026-01-01 10:00:00', '107');
    legacyRef($this, 2, '2026-02-01 10:00:00', '108');
    legacyRef($this, 3, '2026-03-01 10:00:00', '107', '2', '09010724050');

    $r = $this->importer->importChunk(0, 500);

    expect($r['inserted'])->toBe(3)->and($r['done'])->toBeTrue();
    $closed = CrmReferral::query()->where('legacy_id', 3)->first();
    expect($closed->status)->toBe('2')->and($closed->closed_at->toDateString())->toBe('2026-03-01')->and($closed->referred_by)->toBeNull()
        ->and($closed->phone)->toBe('9010724050');
    $c = LeadContact::query()->where('phone', '9121434278')->first();
    expect($c->owner_operator_id)->toBe($this->b->id)
        ->and(LeadAssignment::query()->count())->toBe(3)
        ->and(CrmReferral::query()->where('legacy_id', 1)->first()->context)->not->toBeNull();
});

it('does not override a newer owner and is idempotent', function () {
    legacyRef($this, 1, '2026-01-01 10:00:00', '107');
    $contact = LeadContact::create(['phone' => '9121434278', 'owner_operator_id' => $this->b->id, 'owner_code' => '108', 'owner_assigned_at' => '2026-06-01 00:00:00']);

    $this->importer->importChunk(0, 500);
    expect($contact->fresh()->owner_operator_id)->toBe($this->b->id);

    $before = [CrmReferral::count(), LeadAssignment::count()];
    $local = CrmReferral::first();
    $local->update(['stage' => 2, 'follow_up_at' => now()]);
    $r = $this->importer->importChunk(0, 500);
    expect($r['inserted'])->toBe(0)->and($r['updated'])->toBe(0)
        ->and([CrmReferral::count(), LeadAssignment::count()])->toBe($before)
        ->and($local->fresh()->stage)->toBe(2)->and($local->fresh()->follow_up_at)->not->toBeNull();
});

it('counts unmapped extens and attaches them once a user exists', function () {
    legacyRef($this, 1, '2026-01-01 10:00:00', '999');
    $this->importer->importChunk(0, 500);

    expect($this->importer->unmappedExtens())->toBe(['999' => 1])->and(LeadAssignment::count())->toBe(0);

    $u = User::factory()->create(['exten' => '999']);
    $this->importer->importChunk(0, 500);
    expect($this->importer->unmappedExtens())->toBe([])
        ->and(LeadContact::first()->owner_operator_id)->toBe($u->id);
});

it('gates the imports page to the developer', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->actingAs(User::factory()->create()->assignRole('sales_manager'));
    expect(InitialImports::canAccess())->toBeFalse();

    $this->actingAs(User::factory()->create()->assignRole('developer'));
    expect(InitialImports::canAccess())->toBeTrue();
});

it('imports the history from the start in queued runs until done', function () {
    Queue::fake();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->actingAs(User::factory()->create()->assignRole('developer'));
    foreach (range(1, 5) as $i) {
        legacyRef($this, $i, '2026-01-0'.$i.' 10:00:00', '107', '1', '0912143427'.$i);
    }

    Livewire::test(InitialImports::class)->call('run', 'referrals');
    Queue::assertPushed(RunInitialImport::class, fn (RunInitialImport $job) => $job->step === 'referrals');
    $imports = app(InitialImportService::class);
    expect($imports->start('referrals'))->toBeFalse(); // a second click while it runs is refused

    (new RunInitialImport('referrals'))->handle($imports);

    expect(CrmReferral::query()->count())->toBe(5)
        ->and($imports->isRunning('referrals'))->toBeFalse()
        ->and($imports->state('referrals')->finished_at)->not->toBeNull()
        ->and($imports->position('referrals'))->toBe(5);
});

it('links an agent\'s imported referrals when the agent gets the extension later', function () {
    legacyRef($this, 1, '2026-01-01 10:00:00', '130');
    $this->importer->importChunk(0, 500);
    expect(LeadAssignment::query()->count())->toBe(0); // no agent had 130 yet

    $late = User::factory()->create(['exten' => '130']); // the saved hook links the history

    expect(LeadAssignment::query()->where('operator_id', $late->id)->count())->toBe(1)
        ->and(LeadContact::query()->where('phone', '9121434278')->value('owner_operator_id'))->toBe($late->id);
});
