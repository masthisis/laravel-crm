<?php

namespace App\Filament\Agent\Widgets;

use App\Filament\Concerns\AnalyticsChart;
use App\Services\Commission\AgentSalesReport;
use App\Support\Jalali;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Collection;

/** My sales «به تفکیک منبع لید» for a Jalali month (own figures only). */
class CommissionsBySourceChart extends ChartWidget
{
    use AnalyticsChart;

    protected static ?string $heading = 'فروش من به تفکیک منبع لید';

    protected int|string|array $columnSpan = 'full';

    protected static ?string $maxHeight = '260px';

    protected function getFilters(): ?array
    {
        return ['current' => 'ماه جاری', 'all' => 'کل'];
    }

    private function rows(): Collection
    {
        $month = ($this->filter ?? 'current') === 'all' ? null : Jalali::monthKey(now());

        return collect(app(AgentSalesReport::class)->bySource($month, auth()->id()));
    }

    // An empty month says so in words instead of leaving a blank plot.
    public function getDescription(): ?string
    {
        return $this->rows()->isEmpty() ? 'داده‌ای یافت نشد.' : null;
    }

    protected function getData(): array
    {
        $rows = $this->rows();

        return [
            'datasets' => [[
                'label' => 'تعداد فروش',
                'data' => $rows->pluck('sales')->all(),
            ]],
            'labels' => $rows->pluck('source')->all(),
        ];
    }
}
