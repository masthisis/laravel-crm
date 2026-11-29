<?php

namespace App\Services\Leads;

use App\Models\CrmCodeList;
use App\Models\CrmInvoice;
use App\Models\CrmLeadType;
use App\Models\LeadEvent;
use App\Models\LeadSource;
use App\Models\User;
use App\Support\Jalali;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Conversion report «گزارش نرخ تبدیل» (spec 05 §10).
 *
 * Built from lead_assignments, never from the current owner only.
 * Every count is DISTINCT contacts, so re-referrals and snoozes never
 * add leads. Converted = a purchase at or after the referral and inside
 * the purchase range. History view credits every agent the lead was
 * referred to before the purchase; owner view credits only the agent
 * holding the lead at purchase time — unless that agent rejected the
 * referral first.
 */
class ConversionReportService
{
    public const NO_SOURCE_LABEL = 'بدون منبع';

    /**
     * @param  array{from: Carbon, to: Carbon}  $referralRange
     * @param  array{from: Carbon, to: Carbon}  $purchaseRange
     * @param  array{kind: 'order'|'subscription', product_ids?: list<int>}  $purchaseDefinition  subscription = an app plan order (products 62/63/64)
     * @param  'history'|'owner'  $view
     * @param  int|null  $operatorId  only this agent's referrals (an agent's own report)
     * @param  'weekly'|'monthly'|'agent'|'source'|'source_agent'  $grouping
     * @return list<array<string, mixed>>
     */
    public function report(
        array $referralRange,
        array $purchaseRange,
        array $purchaseDefinition,
        string $view = 'history',
        string $grouping = 'agent',
        ?int $operatorId = null,
    ): array {
        // One set-based query: every referral in range with its source and a
        // "converted" flag computed by EXISTS (no per-row queries in PHP).
        $rows = $this->assignmentRows($referralRange, $purchaseRange, $purchaseDefinition, $view, $operatorId);

        $operators = User::query()->whereIn('id', $rows->pluck('operator_id')->filter()->unique())->pluck('name', 'id');
        $sources = LeadSource::query()->whereIn('id', $rows->pluck('source_id')->filter()->unique())->get()->keyBy('id');

        $buckets = [];
        foreach ($rows as $row) {
            $at = Carbon::parse($row->created_at);
            [$sourceKey, $sourceLabel, $color] = $this->sourceBucket($row, $sources);
            $agentLabel = $operators[$row->operator_id] ?? 'کارشناس #'.$row->operator_id;

            [$key, $label] = match ($grouping) {
                'agent' => ['op-'.$row->operator_id, $agentLabel],
                'source' => [$sourceKey, $sourceLabel],
                'source_agent' => [$sourceKey.'|'.$row->operator_id, $sourceLabel.' — '.$agentLabel],
                default => [$this->bucketKey($at, $grouping), $this->bucketLabel($at, $grouping)],
            };

            $bucket = &$buckets[$key];
            $bucket ??= [
                'key' => $key, 'label' => $label, 'operator_id' => $row->operator_id,
                'color' => str_starts_with($grouping, 'source') ? $color : null,
                'contacts' => [], 'converted' => [], // DISTINCT contact ids
            ];
            $bucket['contacts'][$row->contact_id] = true;
            if ($row->converted) {
                $bucket['converted'][$row->contact_id] = true;
            }
            unset($bucket);
        }

        return collect($buckets)
            ->map(static function (array $b) {
                $referred = count($b['contacts']);
                $converted = count($b['converted']);

                return [
                    'key' => $b['key'],
                    'operator_id' => $b['operator_id'],
                    'label' => $b['label'],
                    'color' => $b['color'],
                    'referred' => $referred,
                    'converted' => $converted,
                    'buyers' => $converted,
                    'rate' => $referred > 0 ? round($converted / $referred * 100, 1) : 0.0,
                ];
            })
            ->sortByDesc('referred')
            ->values()
            ->all();
    }

    /**
     * The lead source of a referral = the source it was made from
     * (lead_assignments.source_id, copied from crm_referrals.source_id —
     * the same one the commission sync and the agent board use). Legacy
     * referrals have none, so fall back to the lead_type, mapped to the one
     * LeadSource that owns that lead_type when it is unambiguous (done in
     * SQL, see sourceExpression()), else a bucket labelled by the lead type
     * (CrmLeadType::nameOf, as the board does). No lead_type: «بدون منبع».
     *
     * @return array{0: string, 1: string, 2: string} key, label, colour
     */
    private function sourceBucket(object $row, Collection $sources): array
    {
        if ($row->source_id !== null && $sources->has($row->source_id)) {
            $source = $sources[$row->source_id];

            return ['src-'.$source->id, $source->name, $source->color ?? '#64748B'];
        }

        return $row->crm_lead_type
            ? ['lt-'.$row->crm_lead_type, CrmLeadType::nameOf($row->crm_lead_type), '#64748B']
            : ['none', self::NO_SOURCE_LABEL, '#94A3B8'];
    }

    /** @return array{0: string, 1: list<mixed>} SQL + bindings: source id, or the unambiguous source of the lead_type */
    private function sourceExpression(): array
    {
        $map = LeadSource::query()->whereNotNull('crm_lead_type')->get(['id', 'crm_lead_type'])
            ->groupBy('crm_lead_type')->filter(static fn ($g) => $g->count() === 1);

        if ($map->isEmpty()) {
            return ['a.source_id', []];
        }

        $when = $map->map(static fn ($g) => 'when ? then '.(int) $g->first()->id)->implode(' ');

        return ["coalesce(a.source_id, case a.crm_lead_type {$when} end)", $map->keys()->all()];
    }

    /**
     * @param  array{from: Carbon, to: Carbon}  $referralRange
     * @param  array{from: Carbon, to: Carbon}  $purchaseRange
     * @param  array{kind: 'order'|'subscription', product_ids?: list<int>}  $definition
     * @return Collection<int, object>
     */
    private function assignmentRows(array $referralRange, array $purchaseRange, array $definition, string $view, ?int $operatorId): Collection
    {
        $productIds = $definition['kind'] === 'subscription'
            ? CrmCodeList::codes('product_group.app')
            : ($definition['product_ids'] ?? []);

        // A paid purchase of the contact at or after this referral, inside the purchase range.
        $purchase = 'select 1 from crm_invoices i join lead_contacts c on c.customer_id = i.customer_id'
            .' where c.id = a.contact_id and i.status = ? and i.paid_at between ? and ? and i.paid_at >= a.created_at';
        $bindings = [CrmInvoice::STATUS_PAID, $purchaseRange['from']->toDateTimeString(), $purchaseRange['to']->toDateTimeString()];

        if ($productIds !== []) {
            $purchase .= ' and exists (select 1 from crm_invoice_lines ln where ln.crm_invoice_id = i.id and ln.product_id in ('
                .implode(',', array_map('intval', $productIds)).'))';
        }

        if ($view !== 'history') {
            // Owner view: the agent holding the lead at purchase time (latest
            // assignment before it), unless that agent rejected the referral first.
            $purchase .= ' and (select l.operator_id from lead_assignments l where l.contact_id = a.contact_id and l.created_at <= i.paid_at'
                .' order by l.created_at desc, l.id desc limit 1) = a.operator_id'
                .' and not exists (select 1 from lead_events e join lead_assignments ra on ra.crm_referral_id = e.ref_id'
                .' where e.type = ? and e.contact_id = a.contact_id and ra.operator_id = a.operator_id and e.created_at <= i.paid_at)';
            $bindings[] = LeadEvent::TYPE_REJECT;
        }

        [$sourceSql, $sourceBindings] = $this->sourceExpression();

        return DB::table('lead_assignments as a')
            ->selectRaw("a.contact_id, a.operator_id, a.crm_lead_type, a.created_at, {$sourceSql} as source_id, case when exists ({$purchase}) then 1 else 0 end as converted", [...$sourceBindings, ...$bindings])
            ->whereBetween('a.created_at', [$referralRange['from']->toDateTimeString(), $referralRange['to']->toDateTimeString()])
            ->when($operatorId !== null, fn ($q) => $q->where('a.operator_id', $operatorId))
            ->get();
    }

    private function bucketKey(Carbon $at, string $grouping): string
    {
        if ($grouping === 'monthly') {
            return Jalali::monthKey($at);
        }

        // ISO-style week starting Saturday (Iranian week).
        return 'w-'.$at->format('o-W');
    }

    private function bucketLabel(Carbon $at, string $grouping): string
    {
        if ($grouping === 'monthly') {
            return Jalali::monthKey($at);
        }

        return Jalali::format($at->startOfWeek(), 'Y/m/d');
    }
}
