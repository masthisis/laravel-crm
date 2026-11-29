<?php

namespace App\Services\Legacy\Repositories;

use App\Models\CrmCodeList;
use App\Services\Legacy\LegacyGateway;
use Illuminate\Support\Carbon;

/**
 * App subscriptions (rayan_app_subscriptions). The state comes from the
 * dates, never from `status`: the app does not update it (spec 01 §2.5).
 */
class LegacySubscriptionRepository
{
    public function __construct(private readonly LegacyGateway $legacy) {}

    /** @return list<array<string, mixed>> newest end date first */
    public function forUser(int $userId): array
    {
        return $this->legacy->get($this->legacy->table('rayan_app_subscriptions')
            ->select(['plan_type', 'start_date', 'end_date', 'type', 'is_renewal', 'created_at'])
            ->where('user_id', $userId)->orderByDesc('end_date')->limit(50))
            ->map(fn (object $s) => [
                'plan' => CrmCodeList::label('subscription_plan', (string) $s->plan_type, (string) $s->plan_type),
                'type' => $s->type,
                'start_date' => $s->start_date,
                'end_date' => $s->end_date,
                'is_renewal' => (bool) $s->is_renewal,
            ])->all();
    }

    /**
     * Subscriptions of these users ending in [$from, $to] (renewal chances).
     *
     * @param  list<int>  $userIds
     * @return list<array{user_id: int, plan: string, end_date: string}>
     */
    public function endingBetween(array $userIds, Carbon $from, Carbon $to): array
    {
        $rows = [];
        foreach (array_chunk(array_values(array_unique($userIds)), 500) as $chunk) {
            foreach ($this->legacy->get($this->legacy->table('rayan_app_subscriptions')->select(['user_id', 'plan_type', 'end_date'])
                ->whereIn('user_id', $chunk)->whereBetween('end_date', [$from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s')])
                ->orderBy('end_date')->limit(500)) as $s) {
                $rows[] = ['user_id' => (int) $s->user_id, 'plan' => CrmCodeList::label('subscription_plan', (string) $s->plan_type, (string) $s->plan_type), 'end_date' => $s->end_date];
            }
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $rows  from forUser()
     * @return array{state: string, plan: ?string, end_date: ?string, days_left: int, days_since_end: ?int, renewals: int, first_start: ?string, count: int}
     */
    public static function summary(array $rows, ?Carbon $now = null): array
    {
        if ($rows === []) {
            return ['state' => 'none', 'plan' => null, 'end_date' => null, 'days_left' => 0, 'days_since_end' => null, 'renewals' => 0, 'first_start' => null, 'count' => 0];
        }

        $now ??= now();
        $end = Carbon::parse($rows[0]['end_date']);
        $active = $end->greaterThan($now);

        return [
            'state' => $active ? 'active' : 'expired',
            'plan' => $rows[0]['plan'],
            'end_date' => $rows[0]['end_date'],
            'days_left' => $active ? (int) ceil($now->diffInSeconds($end) / 86400) : 0,
            'days_since_end' => $active ? null : (int) floor($end->diffInSeconds($now) / 86400),
            'renewals' => count(array_filter(array_column($rows, 'is_renewal'))),
            'first_start' => min(array_column($rows, 'start_date')),
            'count' => count($rows),
        ];
    }
}
