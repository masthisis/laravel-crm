<?php

namespace App\Services\Commission;

use App\Models\CommissionEarning;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * What agents sold, from commission earnings only: a sale exists here
 * only when it is attributed to an agent's code (spec 09). Nothing in the
 * CRM sums the platform's income; «جمع کل» is the sum of these rows.
 *
 * A row: sales (count), sales_amount (what the customers paid), commission.
 */
class AgentSalesReport
{
    /** @return list<array{agent_id: int, agent: string, sales: int, sales_amount: int, commission: int, review: int}> */
    public function byAgent(?string $month = null): array
    {
        $rows = $this->earnings($month)->whereNotNull('agent_id')
            ->selectRaw("agent_id, sum(case when status = 'ok' then 1 else 0 end) as sales,
                sum(case when status = 'ok' then paid_amount else 0 end) as sales_amount,
                sum(case when status = 'ok' then amount else 0 end) as commission,
                sum(case when status = 'review' then 1 else 0 end) as review")
            ->groupBy('agent_id')->get();

        $names = User::query()->whereKey($rows->pluck('agent_id'))->pluck('name', 'id');

        return $rows->map(fn ($r) => [
            'agent_id' => (int) $r->agent_id,
            'agent' => $names[$r->agent_id] ?? '#'.$r->agent_id,
            'sales' => (int) $r->sales,
            'sales_amount' => (int) $r->sales_amount,
            'commission' => (int) $r->commission,
            'review' => (int) $r->review,
        ])->sortByDesc('sales_amount')->values()->all();
    }

    /**
     * «به تفکیک منبع لید»: the lead source each sale came through.
     *
     * @return list<array{source: string, sales: int, sales_amount: int, commission: int}>
     */
    public function bySource(?string $month = null, ?int $agentId = null): array
    {
        return $this->earnings($month)->where('status', 'ok')
            ->when($agentId !== null, fn (Builder $q) => $q->where('agent_id', $agentId))
            ->selectRaw('source_name, count(*) as sales, sum(paid_amount) as sales_amount, sum(amount) as commission')
            ->groupBy('source_name')->get()
            ->map(fn ($r) => [
                'source' => filled($r->source_name) ? $r->source_name : 'بدون منبع',
                'sales' => (int) $r->sales,
                'sales_amount' => (int) $r->sales_amount,
                'commission' => (int) $r->commission,
            ])->sortByDesc('sales_amount')->values()->all();
    }

    /**
     * «جمع کل» of rows from byAgent() or bySource().
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{sales: int, sales_amount: int, commission: int}
     */
    public static function total(array $rows): array
    {
        return [
            'sales' => array_sum(array_column($rows, 'sales')),
            'sales_amount' => array_sum(array_column($rows, 'sales_amount')),
            'commission' => array_sum(array_column($rows, 'commission')),
        ];
    }

    /** @return Builder<CommissionEarning> */
    private function earnings(?string $month): Builder
    {
        return CommissionEarning::query()->when(filled($month), fn (Builder $q) => $q->where('month', $month));
    }
}
