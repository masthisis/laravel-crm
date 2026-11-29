<?php

namespace App\Services\Customers;

use App\Models\CrmCallLog;
use App\Models\CrmLeadType;
use App\Models\CrmNote;
use App\Models\CrmReferral;
use App\Models\Customer;
use App\Models\CustomerAdminLog;
use App\Models\LeadContact;
use App\Models\User;
use App\Services\Legacy\Repositories\LegacyActivityRepository;
use App\Services\Legacy\Repositories\LegacyCommerceRepository;
use App\Services\Legacy\Repositories\LegacyOperatorRepository;
use App\Services\Legacy\Repositories\LegacySubscriptionRepository;
use App\Services\Legacy\Repositories\LegacySupportRepository;
use App\Services\Legacy\Repositories\LegacyUserRepository;
use App\Support\PhoneNormalizer;
use App\Support\Roles;
use Illuminate\Support\Carbon;

/**
 * پرونده مشتری (spec 07): one customer, read live from the legacy DB
 * (account, orders, subscription, installments, portfolio, signals,
 * tickets, logins) next to the CRM's own data (lead sources, owner,
 * notes, calls, referrals, panel audit).
 *
 * A "subject" is the account (when there is one) plus its phones; a
 * phone without an account still gets a file with the CRM data.
 *
 * Agents see order amounts only for customers referred to them; the
 * file never shows a total beyond this one customer's own purchases.
 */
class CustomerFileService
{
    /** Talking point: a subscription ending within this many days is a renewal chance. */
    private const RENEWAL_DAYS = 14;

    public function __construct(
        private readonly LegacyUserRepository $users,
        private readonly LegacyCommerceRepository $commerce,
        private readonly LegacySubscriptionRepository $subscriptions,
        private readonly LegacySupportRepository $support,
        private readonly LegacyActivityRepository $activity,
        private readonly LegacyOperatorRepository $operators,
    ) {}

    /** @return list<array{user_id: int, name: string, phone: ?string, lastlogin: ?string}> */
    public function search(string $term): array
    {
        return array_map(fn (object $u) => [
            'user_id' => (int) $u->id,
            'name' => trim($u->name.' '.$u->family) ?: 'بدون نام',
            'phone' => $u->phone,
            'lastlogin' => $u->lastlogin,
        ], $this->users->search($term));
    }

    /**
     * @return array{user: ?object, user_id: ?int, phone: ?string, phones: list<string>}|null
     */
    public function subject(?int $userId, ?string $phone): ?array
    {
        $user = $userId !== null ? $this->users->findById($userId) : $this->users->findByPhone($phone);
        $canonical = PhoneNormalizer::canonical($user->phone ?? $phone);

        if ($user === null && $canonical === null) {
            return null;
        }

        $phones = $user === null ? [$canonical] : array_values(array_unique(array_filter(array_map(
            fn ($p) => PhoneNormalizer::canonical($p),
            [$user->phone, $user->phone2, $user->phone3],
        ))));

        return ['user' => $user, 'user_id' => $user !== null ? (int) $user->id : null, 'phone' => $canonical, 'phones' => $phones];
    }

    /** Whether $viewer may see order amounts of this customer. */
    public function canSeeAmounts(User $viewer, array $subject): bool
    {
        if ($viewer->hasAnyRole(Roles::managers())) {
            return true;
        }

        return LeadContact::query()->whereIn('phone', $subject['phones'])->where('owner_operator_id', $viewer->id)->exists()
            || ($viewer->exten !== null && CrmReferral::query()->whereIn('phone', $subject['phones'])->where('reagent_code', $viewer->exten)->exists());
    }

    /** @return array<string, mixed> */
    public function header(array $subject): array
    {
        $user = $subject['user'];
        $contact = LeadContact::query()->whereIn('phone', $subject['phones'])->with('ownerOperator')->orderByDesc('owner_assigned_at')->first();
        $legacyOwners = $user === null ? [] : $this->operators->namesByIds(array_map('intval', array_filter([$user->operator_id, $user->crm_id])));
        $customer = $subject['user_id'] !== null ? Customer::query()->find($subject['user_id']) : null;

        return [
            'name' => $user !== null ? (trim($user->name.' '.$user->family) ?: 'بدون نام') : ($contact?->name ?? 'حساب کاربری ندارد'),
            'phones' => $subject['phones'],
            'has_account' => $user !== null,
            'user_id' => $subject['user_id'],
            'signup' => $user?->date,
            'lastlogin' => $user?->lastlogin,
            'kyc' => $user !== null && (int) $user->kyc === 1,
            'blocked' => $user !== null && (int) $user->blocked === 1,
            'telegram' => $user?->telegram_id,
            'email' => $user?->email,
            'wallet' => $user !== null ? (int) $user->wallet : null,
            'wallet_referral' => $user !== null ? (int) $user->wallet_referral : null,
            'crm_owner' => $contact?->ownerOperator?->name ?? ($legacyOwners[(int) ($user?->operator_id)] ?? null),
            'owner_assigned_at' => $contact?->owner_assigned_at,
            'reminder_at' => $customer?->reminder_at ?? $user?->reminder,
            'reminder_operator' => $customer?->reminder_operator_id !== null
                ? User::query()->whereKey($customer->reminder_operator_id)->value('name')
                : ($legacyOwners[(int) ($user?->crm_id)] ?? null),
            'support_id' => $user?->support_id,
            'support_date' => $user?->support_date,
            'support_days' => $user?->support_days,
            'add_from' => $user?->add_from,
        ];
    }

    /** @return array{summary: array<string, mixed>, orders: list<array<string, mixed>>, amounts: bool} */
    public function purchases(array $subject, bool $amounts): array
    {
        $orders = $subject['user_id'] === null ? [] : $this->commerce->ordersForUser($subject['user_id']);
        $paid = array_values(array_filter($orders, fn ($o) => $o['paid']));

        if (! $amounts) {
            $orders = array_map(fn ($o) => array_merge($o, ['total' => null, 'price_before_discount' => null, 'discount_amount' => null, 'wallet_used' => null,
                'items' => array_map(fn ($i) => array_merge($i, ['price' => null]), $o['items'])]), $orders);
        }

        return [
            'summary' => [
                'paid_count' => count($paid),
                'spent' => $amounts ? array_sum(array_column($paid, 'total')) : null,
                'first_paid_at' => $paid === [] ? null : end($paid)['paid_at'],
                'last_paid_at' => $paid[0]['paid_at'] ?? null,
                'unpaid_count' => count(array_filter($orders, fn ($o) => $o['status'] === 1)),
                'discount_codes' => array_values(array_unique(array_filter(array_column($paid, 'discount_code')))),
            ],
            'orders' => $orders,
            'amounts' => $amounts,
        ];
    }

    /** @return array{rows: list<array<string, mixed>>, summary: array<string, mixed>} */
    public function subscription(array $subject): array
    {
        $rows = $subject['user_id'] === null ? [] : $this->subscriptions->forUser($subject['user_id']);

        return ['rows' => $rows, 'summary' => LegacySubscriptionRepository::summary($rows)];
    }

    /** @return list<array<string, mixed>> */
    public function installments(array $subject, bool $amounts): array
    {
        $rows = $subject['user_id'] === null ? [] : $this->commerce->installmentsForUser($subject['user_id']);

        return $amounts ? $rows : array_map(fn ($r) => array_merge($r, ['amount' => null]), $rows);
    }

    /** CRM data: lead sources, notes, calls and referrals (local tables). @return array<string, mixed> */
    public function crm(array $subject, User $viewer): array
    {
        $contacts = LeadContact::query()->whereIn('phone', $subject['phones'])->with(['contactSources.source', 'ownerOperator'])->get();

        return [
            'sources' => $contacts->flatMap(fn ($c) => $c->contactSources->map(fn ($s) => [
                'source' => $s->source?->name ?? '—',
                'first_at' => $s->first_at,
                'last_at' => $s->last_at,
                'entries' => $s->entries,
            ]))->values()->all(),
            // The lead's notes (a phone-only file has them too) plus the customer's older ones; agents see only their own.
            'notes' => $this->notes($subject, $viewer, $contacts->pluck('id')->all()),
            // Matched by phone only: the legacy call log's user_id is meaningless (spec 07 §2).
            'calls' => CrmCallLog::query()->whereIn('phone', $subject['phones'])->orderByDesc('called_at')->limit(50)->get()
                ->map(fn (CrmCallLog $c) => [
                    'direction' => $c->type === 'incoming' ? 'ورودی' : 'خروجی',
                    'operator' => User::query()->where('exten', $c->accepted_call ?: $c->exten)->value('name') ?? ($c->accepted_call ?: 'کارشناس نامشخص'),
                    'duration' => $c->durationLabel() ?: 'بی‌پاسخ',
                    'called_at' => $c->called_at,
                ])->all(),
            'referrals' => CrmReferral::query()->whereIn('phone', $subject['phones'])->orderByDesc('id')->limit(20)->get()
                ->map(fn (CrmReferral $r) => [
                    'lead_type' => CrmLeadType::nameOf((string) $r->lead_type),
                    'operator' => User::query()->where('exten', $r->reagent_code)->value('name') ?? $r->reagent_code,
                    'open' => (string) $r->status === '1',
                    'agent_description' => $r->agent_description,
                    'course' => $r->course,
                    'referred_at' => $r->referred_at,
                ])->all(),
        ];
    }

    /** @return list<array{subject: string, operator: string, created_at: ?Carbon, messages: list<string>}> */
    private function notes(array $subject, User $viewer, array $leadIds): array
    {
        $customerIds = collect([$subject['user_id']])->merge(Customer::query()->whereIn('phone', $subject['phones'])->pluck('id'))->filter()->unique()->all();

        return CrmNote::query()->visibleTo($viewer)
            ->where(fn ($q) => $q->whereIn('lead_contact_id', $leadIds)->orWhereIn('customer_id', $customerIds))
            ->with(['operator:id,name', 'replies'])->latest('created_at')->limit(30)->get()
            ->map(fn (CrmNote $n) => [
                'subject' => $n->subject,
                'operator' => $n->operator?->name ?? '—',
                'created_at' => $n->created_at,
                'messages' => $n->replies->pluck('message')->all(),
            ])->all();
    }

    /** @return array<string, mixed> */
    public function portfolio(array $subject): array
    {
        return $subject['user_id'] === null ? ['total' => 0, 'holdings' => [], 'by_risk' => [], 'target' => null, 'risk_test' => null]
            : $this->activity->portfolio($subject['user_id']);
    }

    /** @return array{counts: array<string, int>, items: list<array<string, mixed>>} */
    public function signals(array $subject): array
    {
        return $subject['user_id'] === null ? ['counts' => [], 'items' => []]
            : $this->activity->signals($subject['user_id'], $this->subscription($subject)['rows']);
    }

    /** @return list<array<string, mixed>> */
    public function tickets(array $subject): array
    {
        return $subject['user_id'] === null ? [] : $this->support->ticketsForUser($subject['user_id']);
    }

    /** @return array<string, mixed> */
    public function activity(array $subject): array
    {
        return [
            'weekly_logins' => $subject['user_id'] === null ? [] : $this->activity->weeklyLogins($subject['user_id']),
            'logins' => $subject['user_id'] === null ? [] : $this->activity->recentLogins($subject['user_id']),
            'audit' => $subject['user_id'] === null ? [] : CustomerAdminLog::query()->where('customer_id', $subject['user_id'])
                ->latest('id')->limit(20)->get()->map(fn (CustomerAdminLog $l) => [
                    'admin' => User::query()->whereKey($l->admin_id)->value('name') ?? '—',
                    'action' => $l->action,
                    'details' => $l->details,
                    'at' => $l->created_at,
                ])->all(),
        ];
    }

    /**
     * «نکات تماس»: the few facts that matter for this call.
     *
     * @return list<string>
     */
    public function talkingPoints(array $subject): array
    {
        $points = [];
        $sub = $this->subscription($subject)['summary'];
        if ($sub['state'] === 'active' && $sub['days_left'] <= self::RENEWAL_DAYS) {
            $points[] = 'اشتراک '.$sub['plan'].' '.$sub['days_left'].' روز دیگر تمام می‌شود؛ فرصت تمدید.';
        } elseif ($sub['state'] === 'expired') {
            $points[] = 'اشتراک '.$sub['plan'].' '.$sub['days_since_end'].' روز است تمام شده و تمدید نکرده.';
        }

        if ($subject['user_id'] !== null) {
            $orders = $this->commerce->ordersForUser($subject['user_id'], 20);
            $lastPaid = collect($orders)->firstWhere('paid', true);
            $cart = collect($orders)->first(fn ($o) => $o['status'] === 1 && ($lastPaid === null || $o['id'] > $lastPaid['id']));
            if ($cart !== null) {
                $points[] = 'سبد پرداخت‌نشده بعد از آخرین خرید ('.implode('، ', array_column($cart['items'], 'name')).')';
            }

            $overdue = array_filter($this->commerce->installmentsForUser($subject['user_id']), fn ($i) => $i['overdue']);
            if ($overdue !== []) {
                $points[] = count($overdue).' قسط سررسید گذشته و پرداخت‌نشده';
            }

            $signals = $this->signals($subject);
            if (($signals['counts']['unanswered'] ?? 0) > 0) {
                $points[] = $signals['counts']['unanswered'].' سیگنال را دیده ولی نگفته انجام داده یا نه.';
            }

            $portfolio = $this->portfolio($subject);
            if ($portfolio['holdings'] === []) {
                $points[] = 'پرتفوی خود را در اپ ثبت نکرده است.';
            }
            if ($portfolio['risk_test'] === null) {
                $points[] = 'تست شخصیت‌شناسی را انجام نداده است.';
            }
        }

        $header = $this->header($subject);
        if ($header['reminder_at'] !== null && Carbon::parse($header['reminder_at'])->isPast()) {
            $points[] = 'یادآوری پیگیری ('.($header['reminder_operator'] ?? 'کارشناس نامشخص').') رسیده است.';
        }

        return $points;
    }
}
