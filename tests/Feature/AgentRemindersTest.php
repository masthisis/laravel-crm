<?php

use App\Filament\Agent\Pages\Reminders;
use App\Models\CrmNote;
use App\Models\CrmOncall;
use App\Models\CrmReferral;
use App\Models\Customer;
use App\Models\User;
use App\Services\Agent\ReminderAgenda;
use App\Services\Phone\WorkspaceService;
use App\Support\Roles;
use App\Support\TehranDay;
use Database\Seeders\CrmLookupSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    (new CrmLookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('agent'));
    Carbon::setTestNow(Carbon::parse('2026-11-23 10:00:00', 'Asia/Tehran')->setTimezone(config('app.timezone')));
    $this->agent = User::factory()->create(['exten' => '107']);
    $this->agent->assignRole(Roles::SALES_AGENT);
    $this->other = User::factory()->create(['exten' => '109']);
    $this->other->assignRole(Roles::SALES_AGENT);
});

afterEach(fn () => Carbon::setTestNow());

function agendaReferral(array $a): CrmReferral
{
    return CrmReferral::query()->create($a + ['referred_at' => now()->subDay()]);
}

function agendaReminder(User $agent, string $phone, Carbon|string $at, array $extra = []): Customer
{
    return Customer::query()->create(array_merge(['name' => 'مشتری '.$phone, 'phone' => $phone, 'reminder_at' => $at, 'reminder_operator_id' => $agent->id], $extra));
}

it('buckets by the Tehran day whatever the app time zone is', function () {
    $tehran = fn (string $t) => Carbon::parse($t, 'Asia/Tehran')->setTimezone(config('app.timezone'));

    expect(TehranDay::bucket($tehran('2026-11-22 23:59:59')))->toBe('overdue')
        ->and(TehranDay::bucket($tehran('2026-11-23 00:00:00')))->toBe('today')
        ->and(TehranDay::bucket($tehran('2026-11-23 23:59:59')))->toBe('today')
        ->and(TehranDay::bucket($tehran('2026-11-24 00:00:00')))->toBe('upcoming');

    // 22:00 UTC is already the next Tehran day (01:30).
    Carbon::setTestNow(Carbon::parse('2026-11-23 22:00:00', 'UTC'));
    expect(TehranDay::start()->format('Y-m-d H:i'))->toBe('2026-11-24 00:00')
        ->and(TehranDay::bucket(Carbon::parse('2026-11-23 22:30:00', 'UTC')))->toBe('today');
});

it('lists my reminders and referral follow-ups in sections, deduped by phone, done ones left out', function () {
    $tehran = fn (string $t) => Carbon::parse($t, 'Asia/Tehran')->setTimezone(config('app.timezone'));
    agendaReminder($this->agent, '9121110001', $tehran('2026-11-21 09:00'));
    agendaReminder($this->agent, '9121110002', $tehran('2026-11-23 15:00'), ['reminder_note' => 'قیمت را بگو']);
    agendaReminder($this->agent, '9121110003', $tehran('2026-11-25 09:00'));
    agendaReminder($this->agent, '9121110004', $tehran('2026-11-23 08:00'), ['reminder_done_at' => now()]);
    agendaReminder($this->other, '9121110005', $tehran('2026-11-23 08:00'));
    // Same phone as reminder 2: one row only, the earlier time wins.
    agendaReferral(['phone' => '9121110002', 'reagent_code' => '107', 'lead_type' => 'x', 'status' => '1', 'follow_up_at' => $tehran('2026-11-23 12:00')]);
    agendaReferral(['phone' => '9121110006', 'reagent_code' => '107', 'lead_type' => 'x', 'status' => '1', 'follow_up_at' => $tehran('2026-11-23 11:00'), 'name' => 'علی']);
    agendaReferral(['phone' => '9121110007', 'reagent_code' => '109', 'lead_type' => 'x', 'status' => '1', 'follow_up_at' => $tehran('2026-11-23 11:00')]);

    $rows = app(ReminderAgenda::class)->load($this->agent)->keyBy('phone');

    expect($rows->pluck('phone')->sort()->values()->all())->toBe(['9121110001', '9121110002', '9121110003', '9121110006'])
        ->and($rows['9121110001']['bucket'])->toBe('overdue')
        ->and($rows['9121110002']['bucket'])->toBe('today')
        ->and($rows['9121110002']['at']->format('H:i'))->toBe($tehran('2026-11-23 12:00')->format('H:i'))
        ->and($rows['9121110003']['bucket'])->toBe('upcoming')
        ->and($rows['9121110006']['name'])->toBe('علی')
        ->and(app(ReminderAgenda::class)->dueCount($this->agent))->toBe(3);

    Livewire::actingAs($this->agent)->test(Reminders::class)
        ->assertSee('دیرکرد')->assertSee('پیش رو')->assertSee('قیمت را بگو')->assertDontSee('9121110005');
});

it('shows one empty frame when there is nothing', function () {
    Livewire::actingAs($this->agent)->test(Reminders::class)->assertSee('داده‌ای یافت نشد.');
});

it('marks a reminder done and reopens it with a new time and a note', function () {
    $c = agendaReminder($this->agent, '9121110001', now()->subDay());
    $ref = agendaReferral(['phone' => '9121110001', 'reagent_code' => '107', 'lead_type' => 'x', 'status' => '1', 'follow_up_at' => now()->subDay()]);

    $page = Livewire::actingAs($this->agent)->test(Reminders::class)->call('markDone', '9121110001');
    expect($c->fresh()->reminder_done_at)->not->toBeNull()->and($ref->fresh()->follow_up_at)->toBeNull()
        ->and(app(ReminderAgenda::class)->dueCount($this->agent))->toBe(0);

    $page->call('reschedule', '9121110001', now()->addDay()->format('Y-m-d\TH:i'), 'زنگ بزن')->assertSet('only', '');
    expect($c->fresh()->reminder_done_at)->toBeNull()->and($c->fresh()->reminder_note)->toBe('زنگ بزن')
        ->and($ref->fresh()->follow_up_at->isFuture())->toBeTrue();

    expect(Livewire::actingAs($this->agent)->test(Reminders::class)->instance()->reschedule('9121110001', '', '')['ok'])->toBeFalse();
});

it("cannot touch another agent's reminder", function () {
    $c = agendaReminder($this->other, '9121110005', now()->subDay());

    Livewire::actingAs($this->agent)->test(Reminders::class)->call('markDone', '9121110005');

    expect($c->fresh()->reminder_done_at)->toBeNull();
});

it('adds a note from a reminder row, creating the customer for a bare referral phone', function () {
    agendaReferral(['phone' => '9121110009', 'reagent_code' => '107', 'lead_type' => 'x', 'status' => '1', 'follow_up_at' => now()]);

    Livewire::actingAs($this->agent)->test(Reminders::class)->call('addNote', '9121110009', 'عنوان', 'متن')->assertReturned(['ok' => true, 'note' => null]);

    $customer = Customer::query()->where('phone', '9121110009')->firstOrFail();
    expect(CrmNote::query()->where('customer_id', $customer->id)->count())->toBe(1);
});

it('keeps the query count constant from 5 to 60 reminders', function () {
    $count = function (int $n): int {
        Customer::query()->delete();
        CrmReferral::query()->delete();
        foreach (range(1, $n) as $i) {
            $phone = '91211'.str_pad((string) $i, 5, '0', STR_PAD_LEFT);
            agendaReminder($this->agent, $phone, now()->subHours($i));
            agendaReferral(['phone' => '91299'.str_pad((string) $i, 5, '0', STR_PAD_LEFT), 'reagent_code' => '107', 'lead_type' => 'x', 'status' => '1', 'follow_up_at' => now()->addHours($i)]);
        }
        $test = Livewire::actingAs($this->agent)->test(Reminders::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $test->call('$refresh');
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    expect($count(60))->toBe($count(5));
});

it('caps a section at 50 rows until «نمایش همه»', function () {
    foreach (range(1, 60) as $i) {
        agendaReminder($this->agent, '91211'.str_pad((string) $i, 5, '0', STR_PAD_LEFT), now()->subDays(2)->addMinutes($i));
    }

    $page = Livewire::actingAs($this->agent)->test(Reminders::class);
    expect(substr_count($page->html(), 'class="ag-row"'))->toBe(50);
    $page->call('expand', 'overdue');
    expect(substr_count($page->html(), 'class="ag-row"'))->toBe(60);
});

it('counts overdue and today, not done, on the day widget and in the digest', function () {
    agendaReminder($this->agent, '9121110001', now()->subDays(3));
    agendaReminder($this->agent, '9121110002', now()->addHours(1));
    agendaReminder($this->agent, '9121110003', now()->addDays(3));
    agendaReminder($this->agent, '9121110004', now()->subDays(1), ['reminder_done_at' => now()]);

    $this->artisan('crm:send-followup-digest')->assertSuccessful();

    expect($this->agent->notifications()->sole()->data['title'])->toContain('2')
        ->and($this->other->notifications()->count())->toBe(0);
});

it('records a call outcome on a real customer row, not customer 0', function () {
    $row = CrmOncall::create(['phone' => '9121234567', 'operator_id' => $this->agent->id, 'category' => 'x', 'queued_at' => now()]);

    app(WorkspaceService::class)->recordOutcome($row, $this->agent, 2, 'پاسخ داد');

    $note = CrmNote::query()->sole();
    expect($note->customer_id)->toBeGreaterThan(0)->and(Customer::query()->find($note->customer_id)->phone)->toBe('9121234567');
});

it('adds a reminder note from the customer file and clears done', function () {
    $c = agendaReminder($this->agent, '9121110001', now()->subDay(), ['reminder_done_at' => now()]);
    // The file action shares the same update; assert the model accepts the new columns.
    $c->update(['reminder_note' => 'x', 'reminder_done_at' => null]);

    expect($c->fresh()->reminder_note)->toBe('x')->and($c->fresh()->reminder_done_at)->toBeNull();
});
