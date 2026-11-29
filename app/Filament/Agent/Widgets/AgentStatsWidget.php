<?php

namespace App\Filament\Agent\Widgets;

use App\Services\Commission\AgentSalesReport;
use App\Services\Leads\ConversionReportService;
use App\Support\Jalali;
use App\Support\Persian;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * This Jalali month for me only: leads referred to me, how many bought
 * (owner at purchase, spec 05 §10), my sales and my commission.
 */
class AgentStatsWidget extends BaseWidget
{
    protected int|string|array $columnSpan = 'full';

    protected function getStats(): array
    {
        $month = Jalali::monthKey(now());
        [$from, $to] = Jalali::monthRange($month);

        $conversion = app(ConversionReportService::class)->report(
            ['from' => $from, 'to' => $to], ['from' => $from, 'to' => now()], ['kind' => 'order'], 'owner', 'agent', auth()->id(),
        )[0] ?? ['referred' => 0, 'converted' => 0, 'rate' => 0];

        $sales = AgentSalesReport::total(app(AgentSalesReport::class)->bySource($month, auth()->id()));

        return [
            Stat::make('لیدهای ارجاع‌شده', Persian::toPersian((string) $conversion['referred']))->description('این ماه')
                ->icon('heroicon-o-arrow-right-circle')->extraAttributes(['class' => 'an-tone-accent']),
            Stat::make('خریداران', Persian::toPersian((string) $conversion['converted']))
                ->description('نرخ تبدیل '.Persian::toPersian((string) $conversion['rate']).'٪')->color('success')
                ->icon('heroicon-o-check-badge')->extraAttributes(['class' => 'an-tone-success']),
            Stat::make('تعداد فروش', Persian::toPersian((string) $sales['sales']))->description(Persian::toman($sales['sales_amount']))
                ->icon('heroicon-o-shopping-cart')->extraAttributes(['class' => 'an-tone-aqua']),
            Stat::make('پورسانت', Persian::toman($sales['commission']))->description('این ماه')->color('warning')
                ->icon('heroicon-o-banknotes')->extraAttributes(['class' => 'an-tone-warning']),
        ];
    }
}
