<?php

namespace App\Filament\Admin\Widgets;

use App\Models\CrmCallLog;
use App\Models\User;
use App\Services\Commission\AgentSalesReport;
use App\Services\Leads\ConversionReportService;
use App\Support\Jalali;
use Filament\Widgets\Widget;

/**
 * This Jalali month per agent: referred leads, buyers, conversion and
 * calls for both managers; sales amount and commission (with «جمع کل»)
 * only for the sales manager.
 */
class AgentPerformanceWidget extends Widget
{
    protected static string $view = 'filament.admin.widgets.agent-performance';

    protected int|string|array $columnSpan = 'full';

    public function getViewData(): array
    {
        $month = Jalali::monthKey(now());
        [$from, $to] = Jalali::monthRange($month);
        $withMoney = (bool) auth()->user()?->can('analytics.sales_all');

        $conversion = collect(app(ConversionReportService::class)->report(['from' => $from, 'to' => $to], ['from' => $from, 'to' => now()], ['kind' => 'order'], 'owner', 'agent'))
            ->keyBy('operator_id');
        $sales = $withMoney ? collect(app(AgentSalesReport::class)->byAgent($month))->keyBy('agent_id') : collect();

        $agents = User::query()->eligibleOperators()->get()->map(function (User $agent) use ($conversion, $sales, $from) {
            $c = $conversion[$agent->id] ?? ['referred' => 0, 'converted' => 0, 'rate' => 0];
            $s = $sales[$agent->id] ?? ['sales' => 0, 'sales_amount' => 0, 'commission' => 0];

            return [
                'name' => $agent->name,
                'referred' => $c['referred'],
                'converted' => $c['converted'],
                'rate' => $c['rate'],
                'calls' => CrmCallLog::query()->where('exten', $agent->operatorCode())->where('called_at', '>=', $from)->count(),
            ] + $s;
        })->sortByDesc('referred')->values()->all();

        return [
            'agents' => $agents,
            'withMoney' => $withMoney,
            'total' => AgentSalesReport::total($agents),
        ];
    }
}
