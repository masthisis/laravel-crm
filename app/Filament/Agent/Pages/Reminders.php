<?php

namespace App\Filament\Agent\Pages;

use App\Models\CrmReferral;
use App\Models\Customer;
use App\Models\LeadContact;
use App\Services\Agent\ReminderAgenda;
use App\Services\Customers\CustomerIdentityResolver;
use App\Services\Phone\PbxService;
use App\Services\Phone\WorkspaceService;
use App\Support\PhoneNormalizer;
use App\Support\TehranDay;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Renderless;

/**
 * «یاداوری های روزانه»: who must I call or follow up today, and what is overdue? One agenda of my customer
 * reminders and my open board follow-ups (04 §3.6), sections دیرکرد / امروز / پیش رو.
 */
class Reminders extends Page
{
    public const SECTIONS = ['overdue' => 'دیرکرد', 'today' => 'امروز', 'upcoming' => 'پیش رو'];

    public const LIMIT = 50;

    protected static ?string $navigationIcon = 'heroicon-o-bell-alert';

    protected static ?string $title = 'یاداوری های روزانه';

    protected static ?int $navigationSort = 2;

    protected static string $view = 'filament.agent.pages.reminders';

    public string $search = '';

    /** Optional range (Gregorian ISO from the Jalali picker); empty = everything open. */
    public ?string $date_start = null;

    public ?string $date_end = null;

    /** Show one section only ('' = all). */
    public string $only = '';

    /** @var list<string> sections whose cap is lifted («نمایش همه») */
    public array $expanded = [];

    protected function getViewData(): array
    {
        $agenda = app(ReminderAgenda::class);
        $rows = $agenda->load(auth()->user(), $this->search, $this->bound($this->date_start, false), $this->bound($this->date_end, true));
        $groups = $rows->groupBy('bucket');

        $sections = [];
        foreach (self::SECTIONS as $key => $label) {
            $all = $groups->get($key, collect());
            $sections[$key] = ['label' => $label, 'count' => $all->count(), 'rows' => $all->take(in_array($key, $this->expanded, true) ? PHP_INT_MAX : self::LIMIT)];
        }
        // Context for the shown rows only, in one pass.
        $shown = $agenda->withContext(collect($sections)->flatMap(fn ($s) => $s['rows'])->values(), auth()->user())->keyBy('phone');
        foreach ($sections as $key => $s) {
            $sections[$key]['rows'] = $s['rows']->map(fn ($r) => $shown[$r['phone']])->all();
        }

        return [
            'sections' => $sections,
            'total' => $rows->count(),
            'pbx' => PbxService::enabled() && auth()->user()->operatorCode() !== null,
            'dayStart' => TehranDay::start(),
        ];
    }

    public function expand(string $section): void
    {
        $this->expanded[] = $section;
    }

    public function showOnly(string $section): void
    {
        $this->only = $this->only === $section || ! isset(self::SECTIONS[$section]) ? '' : $section;
    }

    /** «انجام شد»: the reminder leaves the agenda; a board follow-up just loses its date. */
    public function markDone(string $phone): void
    {
        Customer::query()->where('phone', $phone)->where('reminder_operator_id', auth()->id())->update(['reminder_done_at' => now()]);
        $this->myReferrals($phone)->update(['follow_up_at' => null]);
    }

    /** «یادآوری» again, with an optional note; a new time reopens a done reminder. */
    public function reschedule(string $phone, string $at, string $note = ''): array
    {
        try {
            $when = trim($at) === '' ? throw new \InvalidArgumentException : Carbon::parse($at);
        } catch (\Throwable) {
            return ['ok' => false, 'error' => 'تاریخ یاداوری را وارد کنید'];
        }

        $customer = app(CustomerIdentityResolver::class)->ensureForPhone($phone, auth()->id());
        if ($customer === null) {
            return ['ok' => false, 'error' => 'شماره نامعتبر است'];
        }
        $customer->update(['reminder_at' => $when, 'reminder_operator_id' => auth()->id(), 'reminder_note' => mb_substr(trim($note), 0, 255) ?: null, 'reminder_done_at' => null]);
        $this->myReferrals($phone)->update(['follow_up_at' => $when]);

        return ['ok' => true];
    }

    #[Renderless]
    public function addNote(string $phone, string $subject, string $content): array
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

        $leadId = LeadContact::forPhones([PhoneNormalizer::canonical($phone)])?->id;
        $workspace = app(WorkspaceService::class);
        $workspace->addNote($customer->id, auth()->user(), $subject, $content, leadContactId: $leadId);
        Notification::make()->title('یادداشت ثبت شد.')->success()->send();

        return ['ok' => true, 'note' => $workspace->leadNotes(auth()->user(), $leadId, 1)[0] ?? null];
    }

    /** «یادداشت‌های لید» for the add-note dialog (own notes for an agent). */
    #[Renderless]
    public function leadNotes(string $phone): array
    {
        return app(WorkspaceService::class)->leadNotes(auth()->user(), LeadContact::forPhones([PhoneNormalizer::canonical($phone)])?->id);
    }

    #[Renderless]
    public function dial(string $phone): void
    {
        $result = app(PbxService::class)->callFromCrm(auth()->user(), $phone, LeadContact::query()->where('phone', $phone)->value('name'));

        if (! ($result['ok'] ?? false)) {
            Notification::make()->title('تماس برقرار نشد: '.($result['error'] ?? 'خطای سرویس تماس'))->danger()->send();
        }
    }

    /** My open referrals of this phone (ownership by extension). */
    private function myReferrals(string $phone)
    {
        return CrmReferral::query()->where('reagent_code', auth()->user()->operatorCode() ?? '-')->where('phone', $phone)->where('status', CrmReferral::STATUS_OPEN);
    }

    private function bound(?string $value, bool $end): ?Carbon
    {
        if (blank($value)) {
            return null;
        }
        try {
            $d = Carbon::parse($value, TehranDay::ZONE);
        } catch (\Throwable) {
            return null;
        }

        return $end ? $d->endOfDay() : $d->startOfDay();
    }
}
