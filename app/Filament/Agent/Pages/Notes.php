<?php

namespace App\Filament\Agent\Pages;

use App\Models\CrmDepartment;
use App\Models\CrmNote;
use App\Models\CrmNoteCategory;
use App\Models\CrmNoteReply;
use App\Models\Customer;
use App\Models\LeadContact;
use App\Services\Customers\CustomerIdentityResolver;
use App\Services\Phone\WorkspaceService;
use App\Support\Jalali;
use App\Support\Persian;
use App\Support\PhoneNormalizer;
use App\Support\TehranDay;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;

/**
 * «یادداشت ها» (spec 04 §3.9): what did I write and discuss, and what needs a reply? A feed of my notes with
 * search, filters, a thread panel with replies, and a quick compose.
 */
class Notes extends Page
{
    public const PAGE = 30;

    protected static ?string $navigationIcon = 'heroicon-o-pencil-square';

    protected static ?string $title = 'یادداشت ها';

    protected static ?int $navigationSort = 6;

    protected static string $view = 'filament.agent.pages.notes';

    public string $search = '';

    /** '' = all, 'note' = یادداشت, 'call' = وضعیت تماس */
    public string $kind = '';

    public bool $needs_reply = false;

    public ?string $date_start = null;

    public ?string $date_end = null;

    public ?int $department_id = null;

    public ?int $category_id = null;

    /** Only this lead's notes (lead contact id), from the lead link on a row. */
    #[Url]
    public ?int $lead = null;

    public int $limit = self::PAGE;

    public function updated(string $name): void
    {
        if ($name !== 'limit') {
            $this->limit = self::PAGE;
        }
    }

    public function loadMore(): void
    {
        $this->limit += self::PAGE;
    }

    public function resetFilters(): void
    {
        $this->reset('search', 'kind', 'needs_reply', 'date_start', 'date_end', 'department_id', 'category_id', 'limit', 'lead');
    }

    protected function getViewData(): array
    {
        $me = auth()->id();
        $lastReply = fn (string $column) => CrmNoteReply::query()->select($column)->whereColumn('crm_note_id', 'crm_notes.id')->orderByDesc('id')->limit(1);

        $notes = $this->filtered()
            ->select('crm_notes.*')->withCount('replies')
            ->addSelect(['last_message' => $lastReply('message'), 'last_by' => $lastReply('operator_id')])
            ->with(['customer:id,name,phone', 'leadContact:id,name,family,phone'])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit($this->limit + 1)->get();

        $mine = CrmNote::query()->where('operator_id', $me);

        return [
            'departments' => CrmDepartment::query()->pluck('name', 'id'),
            'categories' => CrmNoteCategory::query()->pluck('name', 'id'),
            'today' => (clone $mine)->whereBetween('created_at', [TehranDay::dbStart(), TehranDay::dbEnd()])->count(),
            'awaiting' => $this->needsReply(clone $mine)->count(),
            'notes' => $notes->take($this->limit),
            'more' => $notes->count() > $this->limit,
            'filtered' => $this->search !== '' || $this->kind !== '' || $this->needs_reply || $this->date_start || $this->date_end || $this->department_id || $this->category_id || $this->lead,
            'leadFilter' => $this->lead === null ? null : LeadContact::query()->find($this->lead, ['id', 'name', 'family', 'phone']),
        ];
    }

    /** One note with all its messages, for the thread panel. */
    #[Renderless]
    public function thread(int $id): array
    {
        $note = CrmNote::query()->where('operator_id', auth()->id())->with('customer:id,name,phone')->find($id);
        if ($note === null) {
            return ['id' => 0, 'subject' => '', 'customer' => null, 'url' => null, 'messages' => []];
        }

        $messages = CrmNoteReply::query()->where('crm_note_id', $id)->with('operator:id,name')->orderBy('id')->get()
            ->map(fn (CrmNoteReply $m) => $this->message($m))->all();

        return [
            'id' => $note->id,
            'subject' => $note->subject,
            'customer' => $note->customer?->name ?: $note->customer?->phone,
            'url' => $note->customer_id ? CustomerFile::getUrl(['user' => $note->customer_id], panel: 'agent') : null,
            'messages' => $messages,
        ];
    }

    /** «ارسال پاسخ». Renderless: the list is refreshed when the panel closes. */
    #[Renderless]
    public function reply(int $id, string $message): array
    {
        $message = trim($message);
        $note = CrmNote::query()->where('operator_id', auth()->id())->find($id);
        if ($note === null) {
            return ['ok' => false, 'error' => 'این یادداشت متعلق به شما نیست'];
        }
        if ($message === '' || mb_strlen($message) > 5000) {
            return ['ok' => false, 'error' => 'متن پاسخ را وارد کنید'];
        }

        $reply = app(WorkspaceService::class)->reply($note, auth()->user(), $message)->setRelation('operator', auth()->user());

        return ['ok' => true, 'message' => $this->message($reply)];
    }

    /** «افزودن یادداشت» for any number: the customer row is found or created from the phone. */
    public function compose(string $phone, string $subject, ?int $department, ?int $category, string $content): array
    {
        $subject = trim($subject);
        $content = trim($content);
        if ($subject === '' || $content === '' || mb_strlen($subject) > 255) {
            return ['ok' => false, 'error' => 'عنوان و متن یادداشت را وارد کنید'];
        }
        $customer = app(CustomerIdentityResolver::class)->ensureForPhone($phone, auth()->id());
        if ($customer === null) {
            return ['ok' => false, 'error' => 'شماره نامعتبر است'];
        }

        app(WorkspaceService::class)->addNote($customer->id, auth()->user(), $subject, $content, $department ?: null, $category ?: null,
            leadContactId: LeadContact::forPhones([PhoneNormalizer::canonical($phone)])?->id);

        return ['ok' => true];
    }

    /** @return Builder<CrmNote> */
    private function filtered()
    {
        $term = trim($this->search);

        return CrmNote::query()->where('operator_id', auth()->id())
            ->when($this->lead, fn ($q, $lead) => $q->where('lead_contact_id', $lead))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('subject', 'like', "%{$term}%")
                ->orWhereIn('customer_id', Customer::query()->select('id')->where('name', 'like', "%{$term}%")->orWhere('phone', 'like', '%'.ltrim((string) Persian::digits($term), '0').'%'))))
            ->when($this->kind === 'note', fn ($q) => $q->where('status', CrmNote::STATUS_NOTE))
            ->when($this->kind === 'call', fn ($q) => $q->where('status', CrmNote::STATUS_CALL_NOTE))
            ->when($this->needs_reply, fn ($q) => $this->needsReply($q))
            ->when($this->department_id, fn ($q) => $q->where('department_id', $this->department_id))
            ->when($this->category_id, fn ($q) => $q->where('category_id', $this->category_id))
            ->when($this->day($this->date_start), fn ($q, $d) => $q->where('created_at', '>=', $d->startOfDay()->setTimezone(config('app.timezone'))))
            ->when($this->day($this->date_end), fn ($q, $d) => $q->where('created_at', '<=', $d->endOfDay()->setTimezone(config('app.timezone'))));
    }

    /** The latest message is someone else's: it waits for my answer. */
    private function needsReply($query)
    {
        return $query->whereRaw('(select operator_id from crm_note_replies where crm_note_id = crm_notes.id order by id desc limit 1) <> ?', [auth()->id()]);
    }

    private function day(?string $value): ?Carbon
    {
        if (blank($value)) {
            return null;
        }
        try {
            return Carbon::parse($value, TehranDay::ZONE);
        } catch (\Throwable) {
            return null;
        }
    }

    private function message(CrmNoteReply $m): array
    {
        return [
            'id' => $m->id,
            'who' => $m->operator_id === auth()->id() ? 'شما' : ($m->operator?->name ?: '—'),
            'mine' => $m->operator_id === auth()->id(),
            'at' => Persian::toPersian(Jalali::format($m->created_at, 'Y/m/d H:i')),
            'text' => $m->message,
        ];
    }
}
