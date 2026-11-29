<?php

use App\Models\CrmReferral;
use App\Models\Customer;
use App\Models\User;
use App\Support\Roles;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Notifications\Events\DatabaseNotificationsSent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

/** Scheduled notifications reach the agent live (DatabaseNotificationsSent is broadcast over Reverb). */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->agent = User::factory()->create(['exten' => '107'])->assignRole(Roles::SALES_AGENT);
});

it('notifies a due reminder and a due follow-up once, live, and again when moved later', function () {
    Event::fake([DatabaseNotificationsSent::class]);
    $customer = Customer::query()->create(['name' => 'Sara', 'phone' => '9121110001', 'reminder_operator_id' => $this->agent->id, 'reminder_at' => now()->subMinute(), 'reminder_note' => 'تماس درباره اشتراک']);
    CrmReferral::query()->create(['name' => 'Ali', 'phone' => '9121110002', 'reagent_code' => '107', 'status' => CrmReferral::STATUS_OPEN, 'referred_at' => now()->subDay(), 'follow_up_at' => now()->subMinute()]);
    Customer::query()->create(['name' => 'Later', 'phone' => '9121110003', 'reminder_operator_id' => $this->agent->id, 'reminder_at' => now()->addHour()]);

    $this->artisan('crm:notify-due-reminders')->assertSuccessful();
    $this->artisan('crm:notify-due-reminders')->assertSuccessful(); // nothing twice

    expect($this->agent->notifications()->count())->toBe(2)
        ->and($this->agent->notifications()->get()->pluck('data.title')->all())->toContain('یادآوری: Sara', 'یادآوری: Ali');
    Event::assertDispatched(DatabaseNotificationsSent::class); // pushed over the socket

    $customer->update(['reminder_at' => now()->addSecond()]); // moved later: announced again at the new time
    $this->travel(2)->seconds();
    $this->artisan('crm:notify-due-reminders');

    expect($this->agent->notifications()->count())->toBe(3);
});

it('tells the agent when «در انتظار پرداخت» leads go back', function () {
    CrmReferral::query()->create(['name' => 'Ali', 'phone' => '9121110002', 'reagent_code' => '107', 'status' => CrmReferral::STATUS_OPEN, 'referred_at' => now()->subMonth(), 'stage' => 10, 'stage_at' => now()->subDays(30)]);

    $this->artisan('crm:expire-waiting')->assertSuccessful();

    expect(CrmReferral::query()->value('stage'))->toBeNull()
        ->and($this->agent->notifications()->first()?->data['title'])->toStartWith('1 لید');
});
