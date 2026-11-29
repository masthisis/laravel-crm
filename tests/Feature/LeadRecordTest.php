<?php

use App\Filament\Admin\Resources\LeadResource;
use App\Filament\Admin\Resources\LeadResource\Pages\ListLeads;
use App\Filament\Admin\Resources\LeadResource\Pages\ViewLead;
use App\Filament\Admin\Resources\ReferralBatchResource\Pages\ListReferralBatches;
use App\Models\CrmReferral;
use App\Models\LeadEntry;
use App\Models\LeadReferralContext;
use App\Models\LeadSource;
use App\Models\ReferralBatch;
use App\Models\User;
use App\Services\Leads\LeadCaptureService;
use App\Support\Roles;
use Database\Seeders\LeadServiceSourceSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    (new LeadServiceSourceSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->manager = User::factory()->create();
    $this->manager->assignRole(Roles::CRM_MANAGER);
    $this->agent = User::factory()->create(['exten' => '107']);
    $this->agent->assignRole(Roles::SALES_AGENT);

    $source = LeadSource::query()->where('slug', 'starttraining')->firstOrFail();
    $this->entry = LeadEntry::query()->findOrFail(app(LeadCaptureService::class)
        ->capture($source, ['phone' => '9121110001', 'name' => 'Open Lead', 'origin_ref' => 'o'])->entryId);
});

it('shows the record page to leads.view_all only', function () {
    Livewire::actingAs($this->manager)->test(ViewLead::class, ['record' => $this->entry->id])
        ->assertSuccessful()->assertSee('9121110001');

    Livewire::actingAs($this->agent)->test(ViewLead::class, ['record' => $this->entry->id])->assertForbidden();
});

it('edits the name', function () {
    Livewire::actingAs($this->manager)->test(ViewLead::class, ['record' => $this->entry->id])
        ->callAction('edit', ['name' => 'New Name']);

    expect($this->entry->contact->fresh()->name)->toBe('New Name');
});

it('reassigns from the record page and logs one batch', function () {
    Livewire::actingAs($this->manager)->test(ViewLead::class, ['record' => $this->entry->id])
        ->callAction('refer', ['operator' => $this->agent->id]);

    expect(CrmReferral::query()->where('phone', '9121110001')->where('reagent_code', '107')->exists())->toBeTrue()
        ->and($this->entry->contact->fresh()->owner_operator_id)->toBe($this->agent->id)
        ->and(ReferralBatch::query()->count())->toBe(1);
});

it('writes one batch row per bulk ارجاع and lists it', function () {
    Livewire::actingAs($this->manager)->test(ListLeads::class)
        ->callTableBulkAction('refer', [$this->entry], ['operators' => [$this->agent->id]]);

    $batch = ReferralBatch::query()->sole();
    expect($batch->total)->toBe(1)->and($batch->strategy)->toBe('single')
        ->and($batch->user_id)->toBe($this->manager->id)->and($batch->per_agent)->toHaveCount(1);

    Livewire::actingAs($this->manager)->test(ListReferralBatches::class)->assertCanSeeTableRecords([$batch]);
    Livewire::actingAs($this->agent)->test(ListReferralBatches::class)->assertForbidden();
});

it('renders the record page over HTTP with a referral context (real-data regression)', function () {
    LeadReferralContext::query()->insert([
        'crm_referral_id' => 1, 'contact_id' => $this->entry->contact_id, 'trigger_label' => 'منبع آزمایشی', 'status' => 'complete',
    ]);

    $this->actingAs($this->manager)->get(LeadResource::getUrl('view', ['record' => $this->entry->id]))
        ->assertOk()->assertSee('منبع آزمایشی');
});
