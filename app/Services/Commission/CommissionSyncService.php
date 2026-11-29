<?php

namespace App\Services\Commission;

use App\Models\CommissionEarning;
use App\Models\CrmDiscount;
use App\Models\CrmInvoice;
use App\Models\CrmLeadType;
use App\Models\LeadAssignment;
use App\Models\LeadContact;
use App\Models\LeadSource;
use App\Support\Jalali;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Commission earning sync (spec 09 §1 + Design A §2.3): read paid
 * invoices, insert-only, idempotent by invoice_id. Recipient = the owner
 * of the used agent discount code (assignment alone earns nothing);
 * ambiguous codes (several owners) get agent NULL + status review.
 * Rate = the matching commission rule (original/reengaged/sold sources),
 * else the buyer's latest assignment's source before payment, else the
 * lead-type rates from the PRD, else the default.
 */
class CommissionSyncService
{
    public const LOCK = 'crm_commission_sync';

    public function __construct(
        private readonly int $batch = 500,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('crm.commission.start_at');
    }

    /**
     * One sync pass; a cache lock lets only one run at a time and
     * concurrent runs skip (Design A §2.3).
     *
     * @return array{processed: int, skipped: bool}
     */
    public function sync(): array
    {
        if (! $this->enabled()) {
            return ['processed' => 0, 'skipped' => true];
        }

        return Cache::lock(self::LOCK, 300)->block(2, function () {
            $startAt = Carbon::parse((string) config('crm.commission.start_at'));

            $invoices = CrmInvoice::query()
                ->where('status', CrmInvoice::STATUS_PAID)
                ->where('invoice_date', '>=', $startAt)
                ->whereNotNull('discount')
                ->where('discount', '!=', '')
                ->where('discount', '!=', '0')
                ->whereNotIn('id', CommissionEarning::query()->select('invoice_id'))
                // Only codes an agent owns: an unowned invoice earns nothing and must not be picked
                // again every pass (it used to fill the batch and stall the sync). It is picked up
                // once its code gets an owner.
                ->whereRaw('LOWER(discount) IN (SELECT LOWER(code) FROM crm_discounts WHERE operatorid > 0)')
                ->orderBy('id')
                ->limit($this->batch)
                ->get();

            $processed = 0;
            $resolver = new CommissionRuleResolver;
            foreach ($invoices as $invoice) {
                if ($this->recordEarning($invoice, $startAt, $resolver)) {
                    $processed++;
                }
            }

            return ['processed' => $processed, 'skipped' => false];
        });
    }

    /**
     * Recompute every earning not yet covered by a recorded payout (agent +
     * month), e.g. after the one-time imports corrected invoices, payment
     * times and assignments. Earnings inside a payout are never touched.
     *
     * @return int earnings removed for recomputation
     */
    public function resetUnpaid(): int
    {
        return CommissionEarning::query()
            ->where(fn ($q) => $q->whereNull('agent_id')->orWhereNotExists(fn ($p) => $p->selectRaw('1')->from('commission_payouts')
                ->whereColumn('commission_payouts.agent_id', 'commission_earnings.agent_id')
                ->whereColumn('commission_payouts.month', 'commission_earnings.month')))
            ->delete();
    }

    /** Record one earning. Returns false when no agent code owns it. */
    public function recordEarning(CrmInvoice $invoice, Carbon $startAt, ?CommissionRuleResolver $resolver = null): bool
    {
        $resolver ??= new CommissionRuleResolver;
        $code = trim((string) $invoice->discount);

        // Owners = the distinct operators owning rows with this code (case-insensitive).
        $owners = CrmDiscount::query()
            ->whereRaw('LOWER(code) = ?', [mb_strtolower($code)])
            ->where('operatorid', '>', 0)
            ->pluck('operatorid')
            ->unique();

        if ($owners->isEmpty()) {
            return false; // no agent code → earns nothing (09 §1)
        }

        $paidAt = $invoice->paid_at ?? $invoice->invoice_date ?? now();
        $buyerId = $invoice->customer_id;
        $buyerPhone = $invoice->phone;

        // Rate: the buyer's latest assignment before payment, whoever held it.
        $assignment = null;
        $contactId = null;
        if ($buyerId !== null || $buyerPhone !== null) {
            $contactQuery = LeadContact::query();
            if ($buyerPhone !== null) {
                $contactQuery->where('phone', $buyerPhone);
            } elseif ($buyerId !== null) {
                $contactQuery->where('customer_id', $buyerId);
            }

            $contactId = $contactQuery->value('id');
            if ($contactId !== null) {
                $assignment = LeadAssignment::query()
                    ->where('contact_id', $contactId)
                    ->where('created_at', '<=', $paidAt)
                    ->orderByDesc('created_at')
                    ->orderByDesc('id')
                    ->first();
            }
        }

        [$original, $reengaged] = $contactId !== null ? $resolver->entrySources($contactId, $paidAt) : [null, null];
        $sold = $assignment?->source_id;
        $rule = $resolver->resolve($original, $reengaged, $sold);

        $source = $sold !== null ? LeadSource::query()->find($sold) : null;
        $rate = $this->estimateRate($original, $reengaged, $sold, $source?->commission_percent, $assignment?->crm_lead_type, $resolver);
        $sourceId = $sold;
        $sourceName = $source?->name;

        $paidAmount = (int) $invoice->total;
        $amount = (int) round($paidAmount * $rate / 100);

        CommissionEarning::create([
            'invoice_id' => $invoice->id,
            // Ambiguous code → review with agent NULL (09 §2.3 step 2).
            'agent_id' => $owners->count() === 1 ? $owners->first() : null,
            'discount_code' => $code,
            'customer_id' => $buyerId,
            'assignment_id' => $assignment?->id,
            'source_id' => $sourceId,
            'source_name' => $sourceName,
            'rate' => $rate,
            'commission_rule_id' => $rule?->id,
            'original_source_id' => $original,
            'reengaged_source_id' => $reengaged,
            'sold_source_id' => $sold,
            'paid_amount' => $paidAmount,
            'amount' => $amount,
            'paid_at' => $paidAt,
            'month' => Jalali::monthKey($paidAt),
            'status' => $owners->count() === 1 ? 'ok' : 'review',
        ]);

        return true;
    }

    /**
     * The rate a lead earns: matching rule > its source's percent > PRD lead-type rate > default (09 §1).
     * Shared with the agent board so the percent on a card cannot drift from the real earning.
     */
    public function estimateRate(?int $original, ?int $reengaged, ?int $sold, ?float $sourcePercent, ?string $leadType, ?CommissionRuleResolver $resolver = null): float
    {
        $default = (float) config('crm.commission.default_percent', 2);
        $rule = ($resolver ?? new CommissionRuleResolver)->resolve($original, $reengaged, $sold);

        return $rule !== null
            ? (float) $rule->rate
            : ($sold !== null ? (float) ($sourcePercent ?? $default) : (CrmLeadType::percentOf($leadType) ?? $default));
    }
}
