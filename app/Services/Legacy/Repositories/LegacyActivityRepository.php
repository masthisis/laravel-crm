<?php

namespace App\Services\Legacy\Repositories;

use App\Models\CrmCodeList;
use App\Services\Legacy\LegacyGateway;
use Illuminate\Support\Carbon;

/**
 * App activity for پرونده مشتری (spec 07 §2): logins, the declared
 * portfolio and risk test, and signal answers. Legacy app tables keep
 * user_id as text, so ids are bound as strings to use their indexes.
 */
class LegacyActivityRepository
{
    public function __construct(private readonly LegacyGateway $legacy) {}

    /** @return list<array{date: string, ip: ?string, browser: ?string}> */
    public function recentLogins(int $userId, int $limit = 20): array
    {
        return $this->legacy->get($this->legacy->table('rayan_historylogin')->select(['date', 'ip', 'browser'])
            ->where('user_id', $userId)->orderByDesc('id')->limit(min($limit, 50)))
            ->map(fn (object $l) => ['date' => $l->date, 'ip' => $l->ip, 'browser' => $l->browser])->all();
    }

    /** @return array<string, int> week start (Y-m-d) => logins, oldest first, $weeks weeks */
    public function weeklyLogins(int $userId, int $weeks = 26): array
    {
        $start = now()->startOfWeek(Carbon::SATURDAY)->subWeeks($weeks - 1);
        $series = [];
        for ($w = 0; $w < $weeks; $w++) {
            $series[$start->copy()->addWeeks($w)->toDateString()] = 0;
        }

        $dates = $this->legacy->get($this->legacy->table('rayan_historylogin')->select(['date'])
            ->where('user_id', $userId)->where('date', '>=', $start->format('Y-m-d H:i:s'))->limit(5000))->pluck('date');
        foreach ($dates as $date) {
            $key = Carbon::parse($date)->startOfWeek(Carbon::SATURDAY)->toDateString();
            if (isset($series[$key])) {
                $series[$key]++;
            }
        }

        return $series;
    }

    /**
     * The portfolio the customer declared in the app: value per asset =
     * amount × latest asset price, else the value the user entered.
     *
     * @return array{total: int, holdings: list<array<string, mixed>>, by_risk: array<string, int>, target: ?array<string, float>, risk_test: ?array<string, mixed>}
     */
    public function portfolio(int $userId): array
    {
        $key = (string) $userId;
        $rows = $this->legacy->get($this->legacy->table('rayan_app_user_financials as f')
            ->leftJoin('arm_asset as a', 'a.id', '=', 'f.asset_id')
            ->leftJoin('arm_asset_type as t', 't.id', '=', 'a.type_id')
            ->leftJoin('arm_asset_price as p', 'p.asset_id', '=', 'a.id')
            ->select(['f.financial', 'f.unit', 'f.financial_value', 'f.arzesh', 'f.updated_at', 'a.title as asset', 't.title as type', 't.risk_level', 'p.price'])
            ->where('f.user_id', $key)->orderByDesc('f.id')->limit(200));

        $holdings = [];
        $byRisk = [];
        foreach ($rows as $row) {
            $amount = (float) $row->financial_value;
            $value = (float) $row->price > 0 ? $amount * (float) $row->price : (float) $row->arzesh;
            $risk = CrmCodeList::label('risk_level', (int) $row->risk_level, 'نامشخص');
            $holdings[] = ['asset' => $row->asset ?: trim((string) $row->financial), 'type' => $row->type ?: 'سایر', 'risk' => $risk, 'amount' => $amount, 'unit' => $row->unit, 'value' => (int) round($value)];
            $byRisk[$risk] = ($byRisk[$risk] ?? 0) + (int) round($value);
        }
        usort($holdings, fn ($a, $b) => $b['value'] <=> $a['value']);

        $target = $this->legacy->first($this->legacy->table('rayan_app_portfolio')->select(['low', 'medium', 'high'])->where('user_id', $key)->orderByDesc('id'));

        return [
            'total' => array_sum($byRisk),
            'holdings' => $holdings,
            'by_risk' => $byRisk,
            'target' => $target === null ? null : [CrmCodeList::label('risk_level', 1, '1') => (float) $target->low, CrmCodeList::label('risk_level', 2, '2') => (float) $target->medium, CrmCodeList::label('risk_level', 3, '3') => (float) $target->high],
            'risk_test' => $this->riskTest($key),
        ];
    }

    /** @return array{level: ?int, label: ?string, score: mixed, date: ?string}|null */
    public function riskTest(string|int $userId): ?array
    {
        $row = $this->legacy->first($this->legacy->table('rayan_app_users_test_answers')->select(['risk_type', 'score', 'level', 'created_at'])
            ->where('user_id', (string) $userId)->orderByDesc('id'));
        if ($row === null) {
            return null;
        }

        $levels = CrmCodeList::entries('risk_test_level');
        $level = isset($levels[(int) $row->level]) ? (int) $row->level : null;
        foreach ($level === null ? $levels : [] as $number => $entry) {
            if (strcasecmp((string) $entry['alias'], trim((string) $row->risk_type)) === 0) {
                $level = (int) $number; // older rows: only the English risk_type
            }
        }

        return ['level' => $level, 'label' => $level !== null ? ($levels[$level]['label'] ?? null) : null, 'score' => $row->score, 'date' => $row->created_at];
    }

    /**
     * Every signal the customer opened or answered, plus those published
     * while subscribed, classed as done / not done / seen without an
     * answer / not seen (spec 07 §2).
     *
     * @param  list<array{start_date: ?string, end_date: ?string}>  $subscriptions
     * @return array{counts: array<string, int>, items: list<array<string, mixed>>}
     */
    public function signals(int $userId, array $subscriptions): array
    {
        $log = [];
        foreach ($this->legacy->get($this->legacy->table('rayan_app_signal_activity_log')->select(['id', 'signal_id', 'event_type', 'action', 'created_at'])
            ->where('user_id', $userId)->whereNotNull('signal_id')->orderBy('id')->limit(5000)) as $e) {
            $entry = $log[(int) $e->signal_id] ?? ['views' => 0, 'action' => null];
            if ($e->event_type === 'detail_opened') {
                $entry['views']++;
            } elseif ($e->event_type === 'signal_action') {
                $entry['action'] = $e->action; // newest answer wins
            }
            $log[(int) $e->signal_id] = $entry;
        }

        $checks = $this->legacy->get($this->legacy->table('rayan_app_check_signals')->select(['signal_id', 'check1', 'check2'])
            ->where('user_id', (string) $userId)->limit(5000))->keyBy(fn ($c) => (int) $c->signal_id);

        $ids = array_values(array_unique([...array_keys($log), ...$checks->keys()->all()]));
        $since = $subscriptions === [] ? null : min(array_column($subscriptions, 'start_date'));
        $counts = ['done' => 0, 'not_done' => 0, 'unanswered' => 0, 'unseen' => 0];
        if ($ids === [] && $since === null) {
            return ['counts' => $counts, 'items' => []];
        }

        $signals = $this->legacy->get($this->legacy->table('rayan_app_signals')->select(['id', 'title', 'financial', 'create_at'])
            ->where(fn ($q) => $q->whereIn('id', $ids ?: [0])->when($since !== null, fn ($q) => $q->orWhere('create_at', '>=', $since)))
            ->orderByDesc('create_at')->limit(300));

        $items = [];
        foreach ($signals as $signal) {
            $entry = $log[(int) $signal->id] ?? null;
            $check = $checks[(int) $signal->id] ?? null;
            if ($entry === null && $check === null && ! self::during($signal->create_at, $subscriptions)) {
                continue;
            }

            $action = $entry['action'] ?? null;
            $answer = in_array($action, ['done', 'not_done'], true) ? $action
                : ($check !== null && (string) $check->check2 === '1' && $action !== 'recalculate' ? 'done' : null);
            $viewed = ($entry['views'] ?? 0) > 0 || $check !== null;
            $state = $answer ?? ($viewed ? 'unanswered' : 'unseen');
            $counts[$state]++;
            $items[] = ['title' => $signal->title, 'asset' => $signal->financial, 'published_at' => $signal->create_at, 'views' => $entry['views'] ?? 0, 'state' => $state, 'state_label' => CrmCodeList::label('signal_state', $state, $state)];
        }

        return ['counts' => $counts, 'items' => $items];
    }

    /** @param  list<array{start_date: ?string, end_date: ?string}>  $subscriptions */
    private static function during(?string $date, array $subscriptions): bool
    {
        foreach ($subscriptions as $s) {
            if ($date !== null && $date >= $s['start_date'] && $date <= $s['end_date']) {
                return true;
            }
        }

        return false;
    }
}
