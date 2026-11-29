<?php

namespace App\Services\Commission;

use App\Models\CommissionRule;
use App\Models\LeadEntry;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Picks the commission rule for an (original, reengaged, sold) source
 * combination: every non-null rule source must equal the given one; the
 * most specific wins (original +4, reengaged +2, sold +2), then priority,
 * then the newest rule.
 */
class CommissionRuleResolver
{
    /** @var Collection<int, CommissionRule>|null */
    private ?Collection $rules = null;

    public function resolve(?int $original, ?int $reengaged, ?int $sold): ?CommissionRule
    {
        $this->rules ??= CommissionRule::query()->where('is_active', true)->get();

        return $this->rules
            ->filter(fn (CommissionRule $r) => $this->matches($r->original_source_id, $original)
                && $this->matches($r->reengaged_source_id, $reengaged)
                && $this->matches($r->sold_source_id, $sold))
            ->sortByDesc(fn (CommissionRule $r) => [$this->score($r), $r->priority, $r->id])
            ->first();
    }

    /**
     * Original = first entry's source; reengaged = latest entry's source
     * when it is a different entry (same cut as EngagementService::profile).
     * With $asOf, only entries captured by then count: a sale's rate must not
     * change because the buyer came back through another source afterwards.
     *
     * @return array{0: int|null, 1: int|null}
     */
    public function entrySources(int $contactId, ?CarbonInterface $asOf = null): array
    {
        $entries = LeadEntry::query()
            ->where('contact_id', $contactId)->where('invalid_phone', false)
            ->when($asOf !== null, fn ($q) => $q->where('captured_at', '<=', $asOf))
            ->orderBy('captured_at')->orderBy('id')
            ->get(['id', 'source_id']);

        if ($entries->isEmpty()) {
            return [null, null];
        }

        $first = $entries->first();
        $latest = $entries->last();

        return [$first->source_id, $latest->id !== $first->id ? $latest->source_id : null];
    }

    private function matches(?int $ruleSource, ?int $given): bool
    {
        return $ruleSource === null || $ruleSource === $given;
    }

    private function score(CommissionRule $r): int
    {
        return ($r->original_source_id ? 4 : 0) + ($r->reengaged_source_id ? 2 : 0) + ($r->sold_source_id ? 2 : 0);
    }
}
