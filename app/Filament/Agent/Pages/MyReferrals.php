<?php

namespace App\Filament\Agent\Pages;

use App\Models\CrmCodeList;
use App\Models\CrmOncall;
use App\Models\CrmReferral;
use App\Models\Customer;
use App\Models\LeadContact;
use App\Services\Customers\CustomerIdentityResolver;
use App\Services\Leads\AgentBoardService;
use App\Services\Leads\ReferralService;
use App\Services\Phone\PbxService;
use App\Services\Phone\WorkspaceService;
use App\Services\Sms\SmsService;
use App\Support\Jalali;
use App\Support\Persian;
use App\Support\PhoneNormalizer;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\MaxWidth;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Renderless;

/**
 * «ارجاع روز» — the agent's work board (kanban): open referrals and
 * «شماره ها» rows by stage, «خرید» derived from paid invoices, «عدم خرید»
 * through the reject dialog (spec 04 §3.5). Data: AgentBoardService.
 */
class MyReferrals extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-inbox-arrow-down';

    protected static ?string $title = 'ارجاع روز';

    protected static ?int $navigationSort = 1;

    protected static string $view = 'filament.agent.pages.my-referrals';

    /** Board filters. */
    public string $period = 'all'; // today | week | all

    public string $search = '';

    public bool $due_only = false;

    /** @var list<string> columns whose cap is lifted («نمایش همه») */
    public array $expanded = [];

    /** The board uses the whole screen: four work columns plus a rail need the room. */
    public function getMaxContentWidth(): MaxWidth|string|null
    {
        return MaxWidth::Full;
    }

    protected function getViewData(): array
    {
        return app(AgentBoardService::class)->board(auth()->user(), $this->period, $this->search, $this->due_only, $this->expanded);
    }

    public function expand(string $key): void
    {
        $this->expanded[] = $key;
    }

    /** My open referral only (ownership = my extension). */
    private function myReferral(int $id): ?CrmReferral
    {
        $exten = auth()->user()->operatorCode();

        return $exten === null ? null : CrmReferral::query()->whereKey($id)->where('reagent_code', $exten)->where('status', CrmReferral::STATUS_OPEN)->first();
    }

    private function myOncall(int $id): ?CrmOncall
    {
        return CrmOncall::query()->whereKey($id)->where('operator_id', auth()->id())->first();
    }

    /** @return array{ok: false} */
    private function refuse(string $why): array
    {
        Notification::make()->title($why)->danger()->send();

        return ['ok' => false];
    }

    /**
     * Move a card to a stage column (drag or the «انتقال به» menu). Renderless: the browser moves the card
     * itself and this only validates and saves, so a drag costs a few hundred bytes instead of a board re-render.
     * Every refusal says why (notification) and returns ok = false; ask = follow|reject means the browser must
     * collect the date / the reason first.
     *
     * @return array{ok: bool, ask?: string, meta?: ?string}
     */
    #[Renderless]
    public function moveCard(string $type, int $id, string $stage): array
    {
        $board = app(AgentBoardService::class);
        if ($type === 'referral') {
            $exten = auth()->user()->operatorCode();
            $any = $exten === null ? null : CrmReferral::query()->whereKey($id)->where('reagent_code', $exten)->first();
            if ($any !== null && $any->status !== CrmReferral::STATUS_OPEN) {
                return $this->refuse(AgentBoardService::WHY_CLOSED);
            }
            if ($any !== null && $board->isBought(auth()->user(), $id)) {
                return $this->refuse(AgentBoardService::WHY_BOUGHT);
            }
        }

        $card = $type === 'oncall' ? $this->myOncall($id) : ($type === 'referral' ? $this->myReferral($id) : null);
        if ($card === null) {
            return $this->refuse('این مورد به شما اختصاص داده نشده است');
        }

        if ($stage === AgentBoardService::BOUGHT) {
            return $this->refuse(AgentBoardService::WHY_BOUGHT_COLUMN);
        }

        if ($type === 'oncall' && in_array($stage, [AgentBoardService::NONE, AgentBoardService::LOST], true)) {
            return $this->refuse(AgentBoardService::WHY_ONCALL);
        }

        if ($type === 'oncall' && $stage === AgentBoardService::WAITING) {
            return $this->refuse(AgentBoardService::WHY_ONCALL_WAIT);
        }

        if ($stage === AgentBoardService::LOST) {
            return ['ok' => false, 'ask' => 'reject'];
        }

        if (! in_array($stage, $board->movableKeys(), true)) {
            return $this->refuse('انتقال به این ستون ممکن نیست');
        }

        if ($type === 'referral' && (int) $stage === AgentBoardService::followUpStage()) {
            return ['ok' => false, 'ask' => 'follow'];
        }

        if ($type === 'oncall') {
            app(WorkspaceService::class)->recordOutcome($card, auth()->user(), (int) $stage, '');

            return ['ok' => true, 'meta' => null];
        }

        $waiting = $stage === AgentBoardService::WAITING;
        $followUp = $card->follow_up_at;
        $card->fill(['stage' => $stage === AgentBoardService::NONE ? null : ($waiting ? AgentBoardService::STAGE_WAITING : (int) $stage), 'stage_at' => now(), 'follow_up_at' => null])->save();
        // The customer reminder saveFollowUp() wrote with this follow-up goes with it, or it would still fire.
        if ($followUp !== null && ($customerId = $card->contact?->customer_id) !== null) {
            Customer::query()->whereKey($customerId)->where('reminder_operator_id', auth()->id())->where('reminder_at', $followUp)->whereNull('reminder_done_at')
                ->update(['reminder_done_at' => now()]);
        }

        return ['ok' => true, 'meta' => $waiting ? Persian::toPersian('0').' روز' : null];
    }

    /** «پیگیری مجدد»: the follow-up date-time is required. */
    #[Renderless]
    public function saveFollowUp(int $id, string $at): array
    {
        $referral = $this->myReferral($id);
        if ($referral === null) {
            return $this->refuse('این مورد به شما اختصاص داده نشده است');
        }
        try {
            // Carbon::parse('') is "now": an empty date must be refused, not saved as a follow-up right now.
            $when = trim($at) === '' ? throw new \InvalidArgumentException : Carbon::parse($at);
        } catch (\Throwable) {
            return $this->refuse('تاریخ یاداوری را وارد کنید');
        }

        $referral->fill(['stage' => AgentBoardService::followUpStage(), 'stage_at' => now(), 'follow_up_at' => $when])->save();

        $customerId = $referral->contact?->customer_id;
        if ($customerId !== null) {
            Customer::query()->whereKey($customerId)->update(['reminder_at' => $when, 'reminder_operator_id' => auth()->id(), 'reminder_done_at' => null, 'reminder_note' => null]);
        }

        return ['ok' => true, 'meta' => 'پیگیری '.Jalali::format($when, 'Y/m/d H:i'), 'late' => $when->isPast()];
    }

    #[Renderless]
    public function saveNote(string $type, int $id, string $subject, string $content): array
    {
        $subject = trim($subject);
        $content = trim($content);
        if ($subject === '' || $content === '' || mb_strlen($subject) > 255) {
            return $this->refuse('عنوان و متن یادداشت را وارد کنید');
        }

        [$phone, $contactId, $referralId] = $this->leadOf($type, $id);
        if ($phone === null) {
            return $this->refuse('این مورد به شما اختصاص داده نشده است');
        }

        $customer = app(CustomerIdentityResolver::class)->ensureForPhone($phone, auth()->id());
        if ($customer === null) {
            return $this->refuse('شماره نامعتبر است');
        }

        app(WorkspaceService::class)->addNote($customer->id, auth()->user(), $subject, $content, leadContactId: $contactId, referralId: $referralId);
        Notification::make()->title('یادداشت ثبت شد.')->success()->send();

        return ['ok' => true, 'note' => app(WorkspaceService::class)->leadNotes(auth()->user(), $contactId, 1)[0] ?? null];
    }

    /**
     * «ارسال پیام» dialog data of one of my open referral cards: templates, my own valid discount codes and the
     * names the client needs to fill the read-only preview. One small call per card (the browser caches it).
     *
     * @return array{templates: list<array<string, mixed>>, suggestions: list<string>, lead: string, agent: array{name: string, code: string}, can: bool, why: string}
     */
    #[Renderless]
    public function smsOptions(string $type, int $id): array
    {
        $none = fn (string $why) => ['templates' => [], 'suggestions' => [], 'lead' => '', 'agent' => ['name' => '', 'code' => ''], 'can' => false, 'why' => $why];
        $sms = app(SmsService::class);
        if (! $sms->enabled()) {
            return $none('ارسال پیامک فعال نیست.');
        }
        $referral = $this->smsCard($type, $id);
        if ($referral === null) {
            return $none('این مورد به شما اختصاص داده نشده است');
        }
        $user = auth()->user();
        $lead = trim(trim((string) $referral->contact?->name).' '.trim((string) $referral->contact?->family)) ?: trim(trim((string) $referral->name).' '.trim((string) $referral->family));

        return [
            'templates' => $sms->templatesFor($user)->values()->all(),
            'suggestions' => $sms->discountSuggestions($user),
            'lead' => $lead,
            'agent' => ['name' => (string) $user->name, 'code' => (string) $user->operatorCode()],
            'can' => true,
            'why' => '',
        ];
    }

    /** Only a template id, my card and the typed discount code travel here; the text is never accepted. */
    #[Renderless]
    public function sendSms(string $type, int $id, int $templateId, ?string $discountCode = null): array
    {
        $referral = $this->smsCard($type, $id);
        if ($referral === null) {
            return $this->refuse('این مورد به شما اختصاص داده نشده است');
        }

        $result = app(SmsService::class)->send(auth()->user(), $templateId, (string) $referral->phone, $referral->id, $discountCode);
        Notification::make()->title($result['message'])->{$result['ok'] ? 'success' : 'danger'}()->send();

        return $result + ['at' => Jalali::format(now())];
    }

    /** My open, unbought referral card (SMS is for work in progress, not for closed or oncall cards). */
    private function smsCard(string $type, int $id): ?CrmReferral
    {
        $referral = $type === 'referral' ? $this->myReferral($id) : null;

        return $referral !== null && ! app(AgentBoardService::class)->isBought(auth()->user(), $id) ? $referral : null;
    }

    /** «یادداشت‌های لید» of one of my cards (own notes for an agent): one small call when the note dialog opens. */
    #[Renderless]
    public function leadNotes(string $type, int $id): array
    {
        return app(WorkspaceService::class)->leadNotes(auth()->user(), $this->leadOf($type, $id)[1]);
    }

    /** @return array{0: ?string, 1: ?int, 2: ?int} phone, lead contact id and referral id of one of my cards (phone null = not mine) */
    private function leadOf(string $type, int $id): array
    {
        if ($type === 'oncall') {
            $phone = $this->myOncall($id)?->phone;

            return [$phone, $phone === null ? null : LeadContact::forPhones([PhoneNormalizer::canonical($phone)])?->id, null];
        }

        $referral = $this->myReferral($id);

        return [$referral?->phone, $referral?->contact?->id, $referral?->id];
    }

    /** «عدم خرید»: close as lost (04 §3.5) with ownership enforced. */
    #[Renderless]
    public function confirmReject(int $id, string $course, string $reason): array
    {
        // Only the choices of the editable lists (کدها: reject_course / reject_reason), not free text from the browser.
        if (! array_key_exists($course, CrmCodeList::entries('reject_course')) || ! array_key_exists($reason, CrmCodeList::entries('reject_reason'))) {
            return $this->refuse('دوره و دلیل را انتخاب کنید');
        }
        if ($this->myReferral($id) === null) {
            return $this->refuse('این ارجاع به شما اختصاص داده نشده است');
        }
        // Re-checked at submit: the invoice may have been paid while the dialog was open.
        if (app(AgentBoardService::class)->isBought(auth()->user(), $id)) {
            return $this->refuse(AgentBoardService::WHY_BOUGHT);
        }

        try {
            app(ReferralService::class)->reject($id, $course, $reason, auth()->user());
        } catch (\RuntimeException $e) {
            return $this->refuse($e->getMessage());
        }

        return ['ok' => true];
    }

    /** Click-to-call through the call app (CRM → app API; the app reports the finished call back). */
    #[Renderless]
    public function dial(string $phone): void
    {
        $result = app(PbxService::class)->callFromCrm(
            auth()->user(),
            $phone,
            LeadContact::query()->where('phone', $phone)->value('name'),
        );

        if (! ($result['ok'] ?? false)) {
            Notification::make()->title('تماس برقرار نشد: '.($result['error'] ?? 'خطای سرویس تماس'))->danger()->send();
        }
    }
}
