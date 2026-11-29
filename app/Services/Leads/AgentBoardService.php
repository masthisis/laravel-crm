<?php

namespace App\Services\Leads;

use App\Models\CommissionEarning;
use App\Models\CrmCodeList;
use App\Models\CrmInvoice;
use App\Models\CrmLeadType;
use App\Models\CrmNote;
use App\Models\CrmOncall;
use App\Models\CrmOncallCategory;
use App\Models\CrmReferral;
use App\Models\CrmSmsMessage;
use App\Models\LeadContact;
use App\Models\LeadEntry;
use App\Models\User;
use App\Services\Commission\CommissionRuleResolver;
use App\Services\Commission\CommissionSyncService;
use App\Support\Persian;
use App\Support\PhoneNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The agent's work board («ارجاع روز»): open referrals and «شماره ها» rows
 * laid out by stage. «خرید» is derived from a paid invoice (never stored),
 * «عدم خرید» from a closed referral.
 */
class AgentBoardService
{
    public const NONE = 'none';

    public const BOUGHT = 'bought';

    public const LOST = 'lost';

    /** «در انتظار پرداخت»: the agent says it is sold; stored as stage 10, returns to «تماس گرفته نشده» after waitingDays(). */
    public const WAITING = 'waiting';

    public const STAGE_WAITING = 10;

    /** Days a «در انتظار پرداخت» lead waits (sales setting). */
    public static function waitingDays(): int
    {
        return max(1, (int) config('crm.board.waiting_days', 14));
    }

    /** From this day on a waiting card turns red (sales setting). */
    public static function waitingLateDays(): int
    {
        return max(1, (int) config('crm.board.waiting_late_days', 10));
    }

    public const COMMISSION_PENDING = 'در انتظار محاسبه';

    /** The call-queue category that asks for a follow-up date («پیگیری مجدد»): code list oncall_follow_up_category. */
    public static function followUpStage(): int
    {
        return CrmCodeList::codes('oncall_follow_up_category')[0] ?? 0;
    }

    /** Why a card or a column refuses a move (shown on the card and in the drop notification). */
    public const WHY_BOUGHT = 'خرید با پرداخت فاکتور ثبت می‌شود';

    public const WHY_CLOSED = 'ارجاع بسته شده است';

    public const WHY_BOUGHT_COLUMN = 'ستون «خرید» فقط با پرداخت فاکتور با کد شما پر می‌شود';

    public const WHY_ONCALL = '«شماره ها» را نمی‌توان به «تماس گرفته نشده» یا «عدم خرید» برگرداند';

    public const WHY_ONCALL_WAIT = '«شماره ها» را نمی‌توان به «در انتظار پرداخت» برد';

    public const LIMIT = 50;

    public const LIMIT_RECENT = 20;

    /** Stage keys a card can be moved into (خرید is derived, عدم خرید has its own dialog). */
    public function movableKeys(): array
    {
        return [self::NONE, self::WAITING, ...CrmOncallCategory::query()->orderBy('id')->pluck('id')->map(fn ($id) => (string) $id)->all()];
    }

    /**
     * @param  list<string>  $expanded  column keys whose cap is lifted («نمایش همه»)
     * @return array{columns: list<array<string, mixed>>, due: int}
     */
    public function board(User $agent, string $period = 'all', string $search = '', bool $dueOnly = false, array $expanded = []): array
    {
        $exten = $agent->operatorCode();
        $names = CrmOncallCategory::query()->orderBy('id')->pluck('name', 'id');
        $this->bought = $exten !== null ? $this->boughtMap($exten) : collect();

        $defs = [[self::NONE, 'تماس گرفته نشده']];
        foreach ($names as $id => $name) {
            $defs[] = [(string) $id, $name];
        }
        $defs[] = [self::WAITING, 'در انتظار پرداخت'];
        $defs[] = [self::BOUGHT, 'خرید'];
        $defs[] = [self::LOST, 'عدم خرید'];

        $columns = [];
        foreach ($defs as [$key, $label]) {
            // Each «نمایش همه» click lifts the cap by another 500, so a column past 500 keeps opening up.
            $times = count(array_keys($expanded, $key, true));
            $cap = $times > 0 ? 500 * $times : (in_array($key, [self::BOUGHT, self::LOST], true) ? self::LIMIT_RECENT : self::LIMIT);
            $referrals = $this->referralQuery($exten, $key, $period, $search, $dueOnly);
            $oncalls = $dueOnly || in_array($key, [self::BOUGHT, self::LOST, self::WAITING], true) ? null : $this->oncallQuery($agent, $key, $period, $search);

            $count = $referrals->count() + ($oncalls?->count() ?? 0);
            $ordered = match ($key) {
                self::LOST => $referrals->orderByDesc('closed_at'),
                self::WAITING => $referrals->orderBy('stage_at'),
                default => $referrals->orderByRaw('follow_up_at IS NULL')->orderBy('follow_up_at')->orderByDesc('referred_at'),
            };
            $cards = $ordered->with(['source', 'context', 'contact'])->limit($cap)->get()
                ->map(fn (CrmReferral $r) => ['type' => 'referral', 'model' => $r, 'at' => $r->referred_at]);
            if ($oncalls !== null) {
                // Both card types share the cap: follow-ups first (soonest due), then newest, so 50+ referrals no
                // longer push every «شماره ها» card out of the column.
                $cards = $cards->concat($oncalls->orderByDesc('queued_at')->limit($cap)->get()
                    ->map(fn (CrmOncall $o) => ['type' => 'oncall', 'model' => $o, 'at' => $o->queued_at]))
                    ->sortBy(fn (array $c) => ($c['type'] === 'referral' && $c['model']->follow_up_at !== null)
                        ? [0, $c['model']->follow_up_at->getTimestamp()]
                        : [1, -($c['at']?->getTimestamp() ?? 0)])
                    ->values();
            }

            $columns[] = [
                'key' => $key,
                'label' => $label,
                'count' => $count,
                'cards' => $cards->take($cap)->all(),
                'more' => $count > $cap,
                'cap' => $cap,
            ];
        }

        $this->decorate($columns, $agent);

        return ['columns' => $columns, 'due' => $this->dueCount($exten)];
    }

    public function isBought(User $agent, int $referralId): bool
    {
        $exten = $agent->operatorCode();

        return $exten !== null && $this->boughtMap($exten)->has($referralId);
    }

    /** Follow-ups due by the end of today (open referrals only). */
    public function dueCount(?string $exten): int
    {
        return $exten === null ? 0 : CrmReferral::query()->where('reagent_code', $exten)
            ->where('status', CrmReferral::STATUS_OPEN)->whereNotNull('follow_up_at')
            ->where('follow_up_at', '<=', now()->endOfDay())->count();
    }

    /**
     * Paid invoices attributed to this extension, keyed by invoice id.
     * Same "my sales" rule as the sales pages (CrmInvoice::belongsToExten).
     *
     * @return Collection<int, CrmInvoice>
     */
    private function boughtInvoices(string $exten): Collection
    {
        return CrmInvoice::query()
            ->where('status', CrmInvoice::STATUS_PAID)
            ->where(fn ($q) => $q->where('reagent_code', $exten)->orWhere('discount', 'like', '%'.$exten))
            ->get(['id', 'customer_id', 'phone', 'total', 'discount', 'reagent_code', 'paid_at', 'invoice_date'])
            ->filter(fn (CrmInvoice $i) => $i->belongsToExten($exten))
            ->keyBy('id');
    }

    /**
     * Open referral id => the first paid invoice dated after referred_at, matched on phone or linked customer.
     *
     * @return Collection<int, CrmInvoice>
     */
    private function boughtMap(string $exten): Collection
    {
        $invoices = $this->boughtInvoices($exten);
        if ($invoices->isEmpty()) {
            return collect();
        }

        $byPhone = $invoices->groupBy(fn ($i) => PhoneNormalizer::canonical($i->phone) ?? '');
        $byCustomer = $invoices->whereNotNull('customer_id')->groupBy('customer_id');

        $candidates = $this->openBase($exten)
            ->where(fn ($q) => $q->whereIn('phone', $byPhone->keys()->filter()->all())
                ->orWhereIn('phone', LeadContact::query()->whereIn('customer_id', $byCustomer->keys()->all())->select('phone')))
            ->with('contact:id,phone,customer_id')->get(['id', 'phone', 'referred_at']);

        $map = collect();
        foreach ($candidates as $r) {
            $pool = $byPhone->get($r->phone, collect())->concat($byCustomer->get($r->contact?->customer_id, collect()))->unique('id');
            $hit = $pool->filter(fn ($i) => ($i->paid_at ?? $i->invoice_date) !== null && ($r->referred_at === null || ($i->paid_at ?? $i->invoice_date)->gte($r->referred_at)))
                ->sortBy(fn ($i) => $i->paid_at ?? $i->invoice_date)->first();
            if ($hit !== null) {
                $map->put($r->id, $hit);
            }
        }

        return $map;
    }

    /** @return Builder<CrmReferral> latest open referral per phone for my extension */
    private function openBase(string $exten): Builder
    {
        return CrmReferral::query()->where('reagent_code', $exten)->where('status', CrmReferral::STATUS_OPEN)
            ->whereIn('id', fn ($q) => $q->from('crm_referrals')->selectRaw('MAX(id)')
                ->where('reagent_code', $exten)->where('status', CrmReferral::STATUS_OPEN)->groupBy('phone'));
    }

    /** @var Collection<int, CrmInvoice> open referral id => its purchase */
    private Collection $bought;

    /** @return Builder<CrmReferral> */
    private function referralQuery(?string $exten, string $key, string $period, string $search, bool $dueOnly): Builder
    {
        if ($exten === null) {
            return CrmReferral::query()->whereRaw('1 = 0');
        }

        $boughtIds = $this->bought->keys()->all();

        $q = match ($key) {
            self::LOST => CrmReferral::query()->where('reagent_code', $exten)->where('status', CrmReferral::STATUS_CLOSED),
            self::BOUGHT => $this->openBase($exten)->whereIn('id', $boughtIds),
            self::WAITING => $this->openBase($exten)->whereNotIn('id', $boughtIds)->where('stage', self::STAGE_WAITING)->where('stage_at', '>=', now()->subDays(self::waitingDays())),
            // Lazy return: a waiting card older than 14 days is back here even before crm:expire-waiting ran.
            self::NONE => $this->openBase($exten)->whereNotIn('id', $boughtIds)->where(fn ($w) => $w->whereNull('stage')
                ->orWhere(fn ($x) => $x->where('stage', self::STAGE_WAITING)->where('stage_at', '<', now()->subDays(self::waitingDays())))),
            default => $this->openBase($exten)->whereNotIn('id', $boughtIds)->where('stage', (int) $key),
        };

        $now = now();
        $until = match ($period) {
            'today' => [$now->copy()->startOfDay(), $now->copy()->endOfDay()],
            'week' => [$now->copy()->subDays(6)->startOfDay(), $now->copy()->endOfDay()],
            default => null,
        };
        if ($until !== null) {
            $q->where(fn ($w) => $w->where('referred_at', '>=', $until[0])
                ->orWhere(fn ($d) => $d->whereNotNull('follow_up_at')->where('follow_up_at', '<=', $until[1])));
        }
        if ($dueOnly) {
            $q->whereNotNull('follow_up_at')->where('follow_up_at', '<=', $now->copy()->endOfDay());
        }
        if (($needle = $this->needle($search)) !== null) {
            $q->where(fn ($w) => $w->where('phone', 'like', '%'.$needle['phone'].'%')->orWhere('name', 'like', '%'.$needle['text'].'%'));
        }

        return $q;
    }

    /** @return Builder<CrmOncall> */
    private function oncallQuery(User $agent, string $key, string $period, string $search): Builder
    {
        $q = CrmOncall::query()->where('operator_id', $agent->id);
        $key === self::NONE ? $q->whereNull('status') : $q->where('status', (int) $key);

        if ($period !== 'all') {
            $q->where('queued_at', '>=', now()->subDays($period === 'today' ? 0 : 6)->startOfDay());
        }
        if (($needle = $this->needle($search)) !== null) {
            $q->where('phone', 'like', '%'.$needle['phone'].'%');
        }

        return $q;
    }

    /** @return array{phone: string, text: string}|null */
    private function needle(string $search): ?array
    {
        $search = trim($search);
        if ($search === '') {
            return null;
        }

        return ['phone' => ltrim((string) Persian::digits($search), '0'), 'text' => $search];
    }

    /** Names, customer links, last notes and invoices for the visible cards — a fixed number of queries. */
    private function decorate(array &$columns, User $agent): void
    {
        $oncallPhones = collect($columns)->flatMap(fn ($c) => collect($c['cards'])->where('type', 'oncall')->map(fn ($x) => $x['model']->phone));
        $contacts = LeadContact::query()->whereIn('phone', $oncallPhones->map(fn ($p) => PhoneNormalizer::canonical($p) ?? $p)->unique()->all())
            ->get(['id', 'phone', 'name', 'customer_id'])->keyBy('phone');

        $customerIds = collect($columns)->flatMap(fn ($c) => collect($c['cards']))->map(fn ($x) => $x['type'] === 'referral'
            ? $x['model']->contact?->customer_id
            : $contacts->get(PhoneNormalizer::canonical($x['model']->phone) ?? $x['model']->phone)?->customer_id)->filter()->unique();

        // The newest note of each lead that I may see (my own; every author's for an admin): two grouped queries.
        // Notes written before they carried a lead (lead_contact_id null) fall back to their customer.
        $leadIds = collect($columns)->flatMap(fn ($c) => collect($c['cards']))->map(fn ($x) => $x['type'] === 'referral'
            ? $x['model']->contact?->id
            : $contacts->get(PhoneNormalizer::canonical($x['model']->phone) ?? $x['model']->phone)?->id)->filter()->unique();
        $latest = fn (string $key, $ids, bool $legacy) => $ids->isEmpty() ? collect() : CrmNote::query()->visibleTo($agent)
            ->whereIn('id', CrmNote::query()->visibleTo($agent)->whereIn($key, $ids->all())->when($legacy, fn ($q) => $q->whereNull('lead_contact_id'))->selectRaw('MAX(id)')->groupBy($key))
            ->pluck('subject', $key);
        $leadNotes = $latest('lead_contact_id', $leadIds, false);
        $customerNotes = $latest('customer_id', $customerIds, true);

        $referrals = collect($columns)->flatMap(fn ($c) => collect($c['cards'])->where('type', 'referral')->pluck('model'));
        $entries = $referrals->isEmpty() ? collect() : LeadEntry::query()
            ->whereIn('contact_id', $referrals->pluck('contact.id')->filter()->unique()->all())->where('invalid_phone', false)
            ->orderBy('captured_at')->orderBy('id')->get(['id', 'contact_id', 'source_id'])->groupBy('contact_id');
        // Last SMS I sent to each referral phone (sent or unknown): one grouped query.
        $smsPhones = $referrals->map(fn ($m) => PhoneNormalizer::canonical($m->phone))->filter()->unique()->all();
        $lastSms = $smsPhones === [] ? collect() : CrmSmsMessage::query()->where('operator_id', $agent->id)->whereIn('status', ['sent', 'unknown'])
            ->whereIn('phone', $smsPhones)->groupBy('phone')->selectRaw('phone, MAX(created_at) as last_at')->pluck('last_at', 'phone');
        $earned = $this->bought->isEmpty() ? collect() : CommissionEarning::query()
            ->whereIn('invoice_id', $this->bought->pluck('id')->all())->pluck('amount', 'invoice_id');
        $resolver = new CommissionRuleResolver;
        $sync = app(CommissionSyncService::class);
        $rates = [];
        $rateFor = function (CrmReferral $m) use ($entries, $resolver, $sync, &$rates): float {
            $list = $entries->get($m->contact?->id, collect());
            $first = $list->first();
            $original = $first?->source_id;
            $reengaged = $list->count() > 1 ? $list->last()->source_id : null;
            $sold = $m->source_id;

            return $rates[$original.'|'.$reengaged.'|'.$sold.'|'.$m->lead_type] ??= $sync->estimateRate(
                $original, $reengaged, $sold, $m->source?->commission_percent !== null ? (float) $m->source->commission_percent : null, $m->lead_type, $resolver,
            );
        };

        foreach ($columns as &$column) {
            $column['cards'] = array_map(function (array $card) use ($contacts, $leadNotes, $customerNotes, $rateFor, $earned, $column, $lastSms) {
                $m = $card['model'];
                if ($card['type'] === 'oncall') {
                    $contact = $contacts->get(PhoneNormalizer::canonical($m->phone) ?? $m->phone);

                    return [
                        'type' => 'oncall', 'id' => $m->id, 'phone' => $m->phone, 'name' => $contact?->name,
                        'customer_id' => $contact?->customer_id, 'at' => $card['at'], 'follow_up_at' => null,
                        'badge' => null, 'note' => $leadNotes[$contact?->id] ?? $customerNotes[$contact?->customer_id] ?? null, 'first' => null,
                        'draggable' => true, 'invoice' => null, 'lock' => null, 'commission' => null, 'waiting_days' => null,
                    ];
                }

                $source = $m->source;
                $ctx = $m->context;
                $invoice = $this->bought->get($m->id);

                $commission = match (true) {
                    $invoice !== null => $earned->has($invoice->id) ? Persian::toman($earned[$invoice->id]) : self::COMMISSION_PENDING,
                    $m->status !== CrmReferral::STATUS_OPEN => null,
                    default => Persian::toPersian(str_replace('.', '٫', rtrim(rtrim(number_format($rateFor($m), 2, '.', ''), '0'), '.'))).'٪',
                };

                return [
                    'type' => 'referral', 'id' => $m->id, 'phone' => $m->phone, 'name' => $m->name ?? $m->contact?->name,
                    'customer_id' => $m->contact?->customer_id, 'at' => $card['at'], 'follow_up_at' => $m->follow_up_at,
                    'badge' => [
                        'label' => $source?->name ?? CrmLeadType::nameOf($m->lead_type),
                        'color' => $source?->color ?? '#64748B', 'text' => $source?->badgeTextColor() ?? '#fff',
                    ],
                    'note' => $leadNotes[$m->contact?->id] ?? $customerNotes[$m->contact?->customer_id] ?? null,
                    'last_sms_at' => ($at = $lastSms->get(PhoneNormalizer::canonical($m->phone))) === null ? null : Carbon::parse($at),
                    'first' => $ctx?->first_label !== null ? ['label' => $ctx->first_label, 'at' => $ctx->first_at] : null,
                    'draggable' => $m->status === CrmReferral::STATUS_OPEN && ! $this->bought->has($m->id),
                    'lock' => $m->status !== CrmReferral::STATUS_OPEN ? self::WHY_CLOSED : ($this->bought->has($m->id) ? self::WHY_BOUGHT : null),
                    'invoice' => $invoice,
                    'commission' => $commission,
                    'waiting_days' => $column['key'] === self::WAITING ? (int) $m->stage_at?->diffInDays(now()) : null,
                ];
            }, $column['cards']);
        }
    }
}
