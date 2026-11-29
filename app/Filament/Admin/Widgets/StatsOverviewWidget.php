<?php

namespace App\Filament\Admin\Widgets;

use App\Filament\Admin\Resources\LeadResource;
use App\Models\LeadContact;
use App\Models\LeadEntry;
use App\Services\Leads\ConversionReportService;
use App\Support\Jalali;
use App\Support\Persian;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Lead flow at a glance — counts only; no income figure exists anywhere in the CRM. */
class StatsOverviewWidget extends BaseWidget
{
    protected function getStats(): array
    {
        [$from, $to] = Jalali::monthRange(Jalali::monthKey(now()));
        $rows = collect(app(ConversionReportService::class)->report(['from' => $from, 'to' => $to], ['from' => $from, 'to' => now()], ['kind' => 'order'], 'owner', 'agent'));
        $referred = (int) $rows->sum('referred');
        $converted = (int) $rows->sum('converted');
        $n = fn (int|float $v) => Persian::toPersian((string) $v);

        return [
            Stat::make('لید امروز', $n(LeadEntry::query()->whereNotNull('contact_id')->whereDate('captured_at', today())->count()))
                ->icon('heroicon-o-user-plus')->color('primary')->extraAttributes(['class' => 'an-tone-accent']),
            Stat::make('ارجاع نشده', $n(LeadContact::query()->whereNull('owner_operator_id')->whereHas('entries')->count()))
                ->icon('heroicon-o-inbox')->extraAttributes(['class' => 'an-tone-warning'])->url(LeadResource::getUrl()),
            Stat::make('لیدهای ارجاع‌شده', $n($referred))->description('این ماه')->icon('heroicon-o-arrow-right-circle')->extraAttributes(['class' => 'an-tone-aqua']),
            Stat::make('نرخ تبدیل', $n($referred > 0 ? round($converted * 100 / $referred, 1) : 0).'٪')
                ->description($n($converted).' خریدار — این ماه')->icon('heroicon-o-chart-bar')->color('success')->extraAttributes(['class' => 'an-tone-success']),
        ];
    }
}
