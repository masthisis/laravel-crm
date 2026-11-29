<?php

use App\Filament\Agent\Pages\Notes;
use App\Models\CrmNote;
use App\Models\CrmNoteReply;
use App\Models\Customer;
use App\Models\User;
use App\Services\Phone\WorkspaceService;
use App\Support\Roles;
use Database\Seeders\CrmLookupSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    (new CrmLookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('agent'));
    $this->agent = User::factory()->create(['exten' => '107']);
    $this->agent->assignRole(Roles::SALES_AGENT);
    $this->other = User::factory()->create(['exten' => '109']);
    $this->other->assignRole(Roles::SALES_AGENT);
    $this->customer = Customer::query()->create(['name' => 'مریم', 'phone' => '9121234567']);
});

function agendaNote(User $by, int $customerId, string $subject, array $extra = []): CrmNote
{
    return app(WorkspaceService::class)->addNote($customerId, $by, $subject, 'متن '.$subject, null, null, $extra['status'] ?? CrmNote::STATUS_NOTE);
}

it('lists only my notes and finds them by subject or customer', function () {
    agendaNote($this->agent, $this->customer->id, 'قیمت اپ');
    agendaNote($this->other, $this->customer->id, 'یادداشت دیگری');

    Livewire::actingAs($this->agent)->test(Notes::class)
        ->assertSee('قیمت اپ')->assertDontSee('یادداشت دیگری')
        ->set('search', 'مریم')->assertSee('قیمت اپ')
        ->set('search', 'ناموجود')->assertDontSee('قیمت اپ')->assertSee('داده‌ای یافت نشد.');
});

it('shows an orphan note (customer 0) with a dash and no broken link', function () {
    agendaNote($this->agent, 0, 'یتیم');

    $html = Livewire::actingAs($this->agent)->test(Notes::class)->assertSee('یتیم')->html();

    expect($html)->not->toContain('customer-file?user=0')->and($html)->toContain('<span>—</span>');
});

it('filters by type and by needs-reply, and loads more', function () {
    $mine = agendaNote($this->agent, $this->customer->id, 'منتظر پاسخ');
    app(WorkspaceService::class)->reply($mine, $this->other, 'جواب مدیر');
    agendaNote($this->agent, $this->customer->id, 'وضعیت تماس', ['status' => CrmNote::STATUS_CALL_NOTE]);
    foreach (range(1, 40) as $i) {
        agendaNote($this->agent, $this->customer->id, "n{$i}");
    }

    $page = Livewire::actingAs($this->agent)->test(Notes::class);
    expect(substr_count($page->html(), 'class="ag-subject"'))->toBe(30);
    $page->call('loadMore');
    expect(substr_count($page->html(), 'class="ag-subject"'))->toBe(42);

    $page->set('needs_reply', true)->assertSee('منتظر پاسخ')->assertDontSee('n5');
    $page->set('needs_reply', false)->set('kind', 'call')->assertSee('وضعیت تماس')->assertDontSee('n5');
});

it('opens a thread and replies, only on my own notes', function () {
    $note = agendaNote($this->agent, $this->customer->id, 'گفتگو');
    $theirs = agendaNote($this->other, $this->customer->id, 'مال دیگری');

    $page = Livewire::actingAs($this->agent)->test(Notes::class);
    $thread = $page->instance()->thread($note->id);
    expect($thread['subject'])->toBe('گفتگو')->and($thread['messages'])->toHaveCount(1)->and($thread['messages'][0]['mine'])->toBeTrue();
    expect($page->instance()->thread($theirs->id)['messages'])->toBe([]);

    expect($page->instance()->reply($note->id, 'پاسخ من')['ok'])->toBeTrue()
        ->and($page->instance()->reply($note->id, '  ')['ok'])->toBeFalse()
        ->and($page->instance()->reply($theirs->id, 'x')['ok'])->toBeFalse()
        ->and(CrmNoteReply::query()->where('crm_note_id', $note->id)->count())->toBe(2);
});

it('composes a note for any number', function () {
    $page = Livewire::actingAs($this->agent)->test(Notes::class);
    expect($page->instance()->compose('09121234567', 'عنوان', null, null, 'متن')['ok'])->toBeTrue()
        ->and($page->instance()->compose('abc', 'عنوان', null, null, 'متن')['ok'])->toBeFalse()
        ->and($page->instance()->compose('09121234567', '', null, null, 'متن')['ok'])->toBeFalse();

    expect(CrmNote::query()->where('customer_id', $this->customer->id)->count())->toBe(1);
});

it('keeps the notes query count constant from 5 to 60 notes', function () {
    $count = function (int $n): int {
        CrmNote::query()->delete();
        foreach (range(1, $n) as $i) {
            $c = Customer::query()->create(['name' => "c{$i}", 'phone' => '91299'.str_pad((string) $i, 5, '0', STR_PAD_LEFT)]);
            $note = agendaNote($this->agent, $c->id, "s{$i}");
            app(WorkspaceService::class)->reply($note, $this->other, 'r');
        }
        $page = Livewire::actingAs($this->agent)->test(Notes::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $page->call('$refresh');
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    expect($count(25))->toBe($count(5));
});
