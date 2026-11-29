<?php

use App\Models\Customer;
use App\Models\LeadSource;
use App\Models\User;
use App\Services\Leads\LeadCaptureService;
use App\Services\Leads\ReferralService;
use App\Support\Roles;
use Database\Seeders\LeadServiceSourceSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\artisan;

uses(RefreshDatabase::class);

/** Agents hear about new referrals and their due reminders in the panel bell. */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    (new LeadServiceSourceSeeder)->run();
    $this->source = LeadSource::query()->where('slug', 'starttraining')->firstOrFail();
    $this->agent = User::factory()->create(['exten' => '107']);
    $this->agent->assignRole(Roles::SALES_AGENT);
});

it('notifies each agent once per ارجاع batch with their count', function () {
    $second = User::factory()->create(['exten' => '108']);
    $second->assignRole(Roles::SUPPORT_AGENT);
    $capture = app(LeadCaptureService::class);
    $ids = collect(range(1, 3))->map(fn ($i) => $capture->capture($this->source, ['phone' => '912111000'.$i, 'origin_ref' => "n{$i}"])->entryId)->all();

    app(ReferralService::class)->assign($this->source, $ids, [$this->agent->id, $second->id], 'round_robin', null, true);

    $titles = collect([$this->agent, $second])->map(fn (User $u) => $u->notifications()->sole()->data['title'])->sort()->values()->all();

    expect($titles)->toBe(['1 لید جدید در ارجاع روز', '2 لید جدید در ارجاع روز']);
});

it('sends the morning digest only to agents with reminders due today', function () {
    $idle = User::factory()->create(['exten' => '109']);
    $idle->assignRole(Roles::SALES_AGENT);
    Customer::query()->create(['name' => 'X', 'phone' => '9121234567', 'reminder_at' => now()->setTime(10, 0), 'reminder_operator_id' => $this->agent->id]);

    artisan('crm:send-followup-digest')->assertSuccessful();

    expect($this->agent->notifications()->count())->toBe(1)
        ->and($idle->notifications()->count())->toBe(0);
});
