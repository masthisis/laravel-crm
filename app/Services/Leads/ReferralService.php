<?php

namespace App\Services\Leads;

use App\Filament\Agent\Pages\MyReferrals;
use App\Models\CrmReferral;
use App\Models\Customer;
use App\Models\LeadAssignment;
use App\Models\LeadContact;
use App\Models\LeadEntry;
use App\Models\LeadEvent;
use App\Models\LeadSource;
use App\Models\ReferralBatch;
use App\Models\User;
use App\Support\Roles;
use Filament\Notifications\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Assignment engine (spec 05 §5) + CRM follow-up events (§9).
 *
 * Per batch: re-check targets, keep one row per phone (the latest entry
 * is the trigger), ask for confirmation when the phone was assigned in
 * the last 30 days unless force, distribute single / round_robin, and in
 * one transaction write the referral, the assignment history, the owner
 * update and the frozen engagement context.
 */
class ReferralService
{
    public function __construct(
        private readonly EngagementService $engagement,
        private readonly int $duplicateWindowDays = 30,
        private readonly int $maxTargets = 2000,
    ) {}

    /** @return array<int, array{id: int, name: ?string, exten: ?string}> */
    public function eligibleOperators(): array
    {
        return User::query()->eligibleOperators()
            ->get(['id', 'name', 'exten'])
            ->map(static fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'exten' => $u->operatorCode(),
            ])
            ->all();
    }

    /**
     * Assign the given entries to operators.
     *
     * @param  list<int>  $entryIds  selected entry ids (re-checked server side)
     * @param  list<int>  $operatorIds  in choice order (round robin uses it)
     * @param  string  $strategy  single | round_robin
     * @param  string|null  $note  admin note ≤ 255 (referral description keeps 100)
     * @param  bool  $force  re-assign despite the 30-day duplicate window
     * @param  int  $rotation  round-robin start, so a multi-source run keeps one rotation instead of restarting at the first operator
     * @return array{status: string, assigned?: int, by_operator?: array<string, int>, duplicates?: list<array<string, mixed>>, count?: int, targets?: int}
     */
    public function assign(
        LeadSource|int|string $source,
        array $entryIds,
        array $operatorIds,
        string $strategy = LeadAssignment::STRATEGY_SINGLE,
        ?string $note = null,
        bool $force = false,
        ?int $assignedBy = null,
        int $rotation = 0,
    ): array {
        $source = match (true) {
            $source instanceof LeadSource => $source,
            is_int($source) => LeadSource::query()->findOrFail($source),
            default => LeadSource::query()->where('slug', $source)->firstOrFail(),
        };

        if (count($entryIds) > $this->maxTargets) {
            throw new RuntimeException('تعداد مقصدها بیش از حد است (حداکثر '.$this->maxTargets.')');
        }

        $strategy = in_array($strategy, [LeadAssignment::STRATEGY_SINGLE, LeadAssignment::STRATEGY_ROUND_ROBIN], true)
            ? $strategy
            : LeadAssignment::STRATEGY_SINGLE;

        // 1. Eligible operators only.
        $operators = User::query()->eligibleOperators()->whereIn('id', $operatorIds)->get();
        if ($operators->isEmpty()) {
            throw new RuntimeException('هیچ اپراتور واجد شرایطی انتخاب نشده است (فعال، مجاز به دریافت ارجاع و دارای داخلی)');
        }

        // 2. Targets re-checked: the entries must still exist; entries
        //    whose contact already bought (paid invoice) since capture
        //    are still assignable — the admin decides.
        $entries = LeadEntry::query()
            ->whereIn('id', $entryIds)
            ->whereHas('contact')
            ->with('contact')
            ->orderByDesc('captured_at')
            ->orderByDesc('id')
            ->get();

        if ($entries->isEmpty()) {
            throw new RuntimeException('مقصد معتبری وجود ندارد');
        }

        // 3. Unique by phone: keep the latest entry as the trigger.
        $targets = [];
        foreach ($entries as $entry) {
            $phone = (string) $entry->contact->phone;
            if (! isset($targets[$phone])) {
                $targets[$phone] = $entry;
            }
        }

        // 4. Duplicate window: 30 days without force → confirm first.
        if (! $force) {
            $duplicates = $this->findDuplicates(array_keys($targets));
            if ($duplicates !== []) {
                return [
                    'status' => 'confirm',
                    'duplicates' => $duplicates,
                    'count' => count($duplicates),
                    'targets' => count($targets), // none of them were assigned
                ];
            }
        }

        // 5. Distribute, in the order the operators were chosen (not the database order).
        $operatorList = $operators->sortBy(fn (User $u) => array_search($u->id, $operatorIds))->values();
        $assigned = [];
        $byOperator = [];

        foreach (array_values($targets) as $index => $entry) {
            /** @var User $operator */
            $operator = $strategy === LeadAssignment::STRATEGY_ROUND_ROBIN
                ? $operatorList[($rotation + $index) % $operatorList->count()]
                : $operatorList[0];

            $referral = $this->assignOne($source, $entry, $operator, $strategy, $note, $assignedBy);
            $assigned[] = $referral;
            $code = $operator->operatorCode() ?? '';
            $byOperator[$code] = ($byOperator[$code] ?? 0) + 1;
        }

        // 7. Tell each agent what landed in their «ارجاع روز».
        foreach ($operatorList as $operator) {
            $count = $byOperator[$operator->operatorCode() ?? ''] ?? 0;
            if ($count > 0) {
                Notification::make()
                    ->title($count.' لید جدید در ارجاع روز')
                    ->icon('heroicon-o-inbox-arrow-down')
                    ->actions([Action::make('open')->label('لیست ارجاع های روز')
                        ->url(MyReferrals::getUrl(panel: 'agent'))])
                    ->sendToDatabase($operator, isEventDispatched: true);
            }
        }

        // 8. Answer.
        return [
            'status' => 'assigned',
            'assigned' => count($assigned),
            'by_operator' => $byOperator,
        ];
    }

    /**
     * Bulk ارجاع of entries from any sources: runs assign() per source and
     * records ONE referral_batches row for the whole run (when anything was assigned).
     *
     * @param  list<int>  $entryIds
     * @param  list<int>  $operatorIds
     * @return array{assigned: int, duplicates: int, skipped: int}
     */
    public function assignMany(
        array $entryIds,
        array $operatorIds,
        ?string $note = null,
        bool $force = false,
        ?int $assignedBy = null,
        ?string $sourceNote = null,
    ): array {
        $strategy = count($operatorIds) > 1 ? LeadAssignment::STRATEGY_ROUND_ROBIN : LeadAssignment::STRATEGY_SINGLE;
        $assigned = 0;
        $duplicates = 0;
        $skipped = 0;
        $perAgent = [];

        try {
            $bySource = LeadEntry::query()->whereIn('id', $entryIds)->get(['id', 'source_id'])->groupBy('source_id');
            foreach ($bySource as $sourceId => $entries) {
                $result = $this->assign((int) $sourceId, $entries->pluck('id')->all(), $operatorIds, $strategy, $note, $force, $assignedBy, $assigned);
                $assigned += $result['assigned'] ?? 0;
                $duplicates += $result['count'] ?? 0;
                $skipped += $result['targets'] ?? 0;
                foreach ($result['by_operator'] ?? [] as $code => $n) {
                    $perAgent[$code] = ($perAgent[$code] ?? 0) + $n;
                }
            }
        } finally {
            // Written even when a later source throws: earlier sources were already assigned.
            if ($assigned > 0) {
                $names = User::query()->whereIn('exten', array_keys($perAgent))->pluck('name', 'exten');
                ReferralBatch::create([
                    'user_id' => $assignedBy,
                    'strategy' => $strategy === LeadAssignment::STRATEGY_SINGLE ? ReferralBatch::STRATEGY_SINGLE : ReferralBatch::STRATEGY_DISTRIBUTE,
                    'total' => $assigned,
                    'per_agent' => collect($perAgent)->mapWithKeys(fn ($n, $code) => [($names[$code] ?? '—')." ({$code})" => $n])->all(),
                    'source_note' => $sourceNote,
                ]);
            }
        }

        return ['assigned' => $assigned, 'duplicates' => $duplicates, 'skipped' => $skipped];
    }

    /**
     * One assignment, in a transaction (05 §5 step 6).
     */
    public function assignOne(
        LeadSource $source,
        LeadEntry $entry,
        User $operator,
        string $strategy,
        ?string $note,
        ?int $assignedBy,
    ): CrmReferral {
        return DB::transaction(function () use ($source, $entry, $operator, $strategy, $note, $assignedBy) {
            $contact = $entry->contact;
            $exten = $operator->operatorCode();
            if ($exten === null) {
                throw new RuntimeException('اپراتور داخلی ندارد');
            }

            $leadType = $source->resolveLeadType($entry->payload) ?? 'lead_from_admin';

            /** @var CrmReferral $referral */
            $referral = CrmReferral::create([
                'name' => mb_substr((string) ($entry->name ?? $contact->name ?? ''), 0, 100) ?: null,
                'family' => $contact->family,
                'reagent_code' => $exten,
                'phone' => $contact->phone,
                'lead_type' => $leadType,
                'status' => CrmReferral::STATUS_OPEN,
                'description' => $note !== null ? mb_substr($note, 0, 100) : null,
                'referred_by' => $assignedBy,
                'source_id' => $source->id,
                'entry_id' => $entry->id,
                'referred_at' => now(),
            ]);

            LeadAssignment::create([
                'contact_id' => $contact->id,
                'source_id' => $source->id,
                'entry_id' => $entry->id,
                'operator_id' => $operator->id,
                'operator_code' => $exten,
                'crm_lead_type' => $leadType,
                'strategy' => $strategy,
                'note' => $note,
                'assigned_by' => $assignedBy,
                'crm_referral_id' => $referral->id,
            ]);

            $contact->fill([
                'owner_operator_id' => $operator->id,
                'owner_code' => $exten,
                'owner_assigned_at' => now(),
            ])->save();

            // 6. Freeze the engagement context (complete for live assignments).
            $this->engagement->captureReferralContext($referral, $source, $entry);

            return $referral;
        });
    }

    /**
     * Copy a referral written by a legacy page (trackReferral, 05 §5):
     * find-or-create the contact, derive the source from lead_type,
     * record the assignment, update the owner, context = inferred.
     */
    public function trackReferral(CrmReferral $referral): ?LeadAssignment
    {
        if (LeadAssignment::query()->where('crm_referral_id', $referral->id)->exists()) {
            return null; // already tracked
        }

        $contact = LeadContact::query()->where('phone', $referral->phone)->first()
            ?? LeadContact::create([
                'phone' => $referral->phone,
                'name' => $referral->name,
                'family' => $referral->family,
                'first_seen_at' => $referral->referred_at ?? now(),
                'last_seen_at' => $referral->referred_at ?? now(),
            ]);

        $operator = User::query()->where('exten', $referral->reagent_code)->first();

        $assignment = LeadAssignment::create([
            'contact_id' => $contact->id,
            'source_id' => $referral->source_id,
            'operator_id' => $operator?->id,
            'operator_code' => $referral->reagent_code,
            'crm_lead_type' => $referral->lead_type,
            'strategy' => null,
            'note' => $referral->description,
            'assigned_by' => $referral->referred_by,
            'crm_referral_id' => $referral->id,
        ]);

        $contact->fill([
            'owner_operator_id' => $operator?->id,
            'owner_code' => $referral->reagent_code,
            'owner_assigned_at' => $referral->referred_at ?? now(),
        ])->save();

        $this->engagement->rebuildReferralContext($referral, $contact);

        return $assignment;
    }

    /** Reminder written by an operator → lead_event snooze (05 §9). */
    public function trackSnooze(LeadContact|int $contact, User|int|null $operator, Carbon $until): LeadEvent
    {
        $contact = $contact instanceof LeadContact ? $contact : LeadContact::query()->findOrFail($contact);
        $operatorModel = $operator instanceof User ? $operator : ($operator !== null ? User::query()->find($operator) : null);

        return LeadEvent::create([
            'contact_id' => $contact->id,
            'type' => LeadEvent::TYPE_SNOOZE,
            'operator_id' => $operatorModel?->id,
            'operator_code' => $operatorModel?->operatorCode(),
            'until_at' => $until,
        ]);
    }

    /**
     * «عدم خرید» (close as lost) with the ownership check the legacy
     * code was missing (11 #5): only the assigned operator or an admin
     * may close a referral.
     */
    /**
     * An agent leaves: close their open referrals and either hand the
     * leads to other agents (round robin, despite the duplicate window)
     * or release them, so they show as «ارجاع نشده» in the lead list.
     *
     * @param  list<int>  $toOperatorIds  empty = release
     * @return int referrals handed over or released
     */
    public function handOver(User $agent, array $toOperatorIds = [], ?int $by = null): int
    {
        $code = $agent->operatorCode();
        if ($code === null) {
            return 0;
        }

        $open = CrmReferral::query()->where('reagent_code', $code)->where('status', CrmReferral::STATUS_OPEN)->get();
        if ($open->isEmpty()) {
            return 0;
        }

        DB::transaction(function () use ($open, $agent) {
            CrmReferral::query()->whereKey($open->modelKeys())->update(['status' => CrmReferral::STATUS_CLOSED, 'closed_at' => now()]);
            LeadContact::query()->whereIn('phone', $open->pluck('phone'))->where('owner_operator_id', $agent->id)
                ->update(['owner_operator_id' => null, 'owner_code' => null, 'owner_assigned_at' => null]);
        });

        if ($toOperatorIds !== []) {
            foreach ($open->whereNotNull('entry_id')->groupBy('source_id') as $sourceId => $referrals) {
                $this->assign((int) $sourceId, $referrals->pluck('entry_id')->map(fn ($id) => (int) $id)->all(), $toOperatorIds,
                    count($toOperatorIds) > 1 ? LeadAssignment::STRATEGY_ROUND_ROBIN : LeadAssignment::STRATEGY_SINGLE, null, true, $by);
            }
        }

        return $open->count();
    }

    public function reject(int|CrmReferral $referral, string $course, string $reason, ?User $operator = null): CrmReferral
    {
        $referral = $referral instanceof CrmReferral ? $referral : CrmReferral::query()->findOrFail($referral);

        if ($operator !== null && ! $operator->hasAnyRole(Roles::managers())) {
            // Imported legacy referrals have no assignment row: the agent code on the referral is ownership too.
            $mine = ($operator->operatorCode() !== null && $operator->operatorCode() === $referral->reagent_code)
                || LeadAssignment::query()
                    ->where('crm_referral_id', $referral->id)
                    ->where('operator_id', $operator->id)
                    ->exists();

            if (! $mine) {
                throw new RuntimeException('این ارجاع به شما اختصاص داده نشده است');
            }
        }

        $followUp = $referral->follow_up_at;
        $referral->fill([
            'status' => CrmReferral::STATUS_CLOSED,
            'course' => $course,
            'agent_description' => $reason,
            'closed_at' => now(),
        ])->save();

        // The customer reminder written with this referral's follow-up closes with it (the notifier skips closed referrals).
        if ($followUp !== null && ($customerId = $referral->contact?->customer_id) !== null) {
            Customer::query()->whereKey($customerId)->where('reminder_at', $followUp)->whereNull('reminder_done_at')
                ->update(['reminder_done_at' => now()]);
        }

        $assignment = LeadAssignment::query()->where('crm_referral_id', $referral->id)->first();
        $operatorModel = $operator ?? ($assignment !== null ? User::query()->find($assignment->operator_id) : null);

        LeadEvent::create([
            'contact_id' => (int) (LeadContact::query()->where('phone', $referral->phone)->value('id') ?? 0),
            'type' => LeadEvent::TYPE_REJECT,
            'operator_id' => $operatorModel?->id,
            'operator_code' => $operatorModel?->operatorCode() ?? $referral->reagent_code,
            'ref_id' => $referral->id,
        ]);

        return $referral;
    }

    /**
     * Phones assigned within the duplicate window (05 §5 step 4).
     *
     * @param  list<string>  $phones
     * @return list<array<string, mixed>>
     */
    private function findDuplicates(array $phones): array
    {
        $since = now()->subDays($this->duplicateWindowDays);

        return LeadAssignment::query()
            ->whereIn('contact_id', function ($query) use ($phones) {
                $query->from('lead_contacts')
                    ->select('id')
                    ->whereIn('phone', $phones);
            })
            ->where('created_at', '>=', $since)
            ->with(['contact', 'operator'])
            ->get()
            ->map(static fn (LeadAssignment $a) => [
                'phone' => $a->contact?->phone,
                'name' => $a->contact?->name,
                'operator' => $a->operator?->name,
                'assigned_at' => $a->created_at?->toDateTimeString(),
            ])
            ->all();
    }
}
