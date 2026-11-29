<?php

namespace App\Filament\Admin\Widgets;

use App\Filament\Concerns\AnalyticsChart;
use App\Models\LeadSource;
use Filament\Widgets\ChartWidget;

class LeadsBySourceChart extends ChartWidget
{
    use AnalyticsChart;

    protected static ?string $heading = 'لیدها بر اساس منبع اولیه';

    protected int|string|array $columnSpan = 'full';

    protected static ?string $maxHeight = '260px';

    /** The dropdown shows its first option (۷ روز) on load; without this default the data was all-time. */
    public ?string $filter = '7';

    protected function getFilters(): ?array
    {
        return [
            '7' => '۷ روز',
            '30' => '۳۰ روز',
            '90' => '۹۰ روز',
            'all' => 'کل',
        ];
    }

    protected function periodCutoff(): ?string
    {
        return $this->filter === null || $this->filter === 'all'
            ? null
            : now()->subDays((int) $this->filter)->startOfDay()->toDateTimeString();
    }

    protected function getData(): array
    {
        $cutoff = $this->periodCutoff();

        $counts = LeadSource::query()
            ->withCount(['entries as leads_count' => fn ($query) => $query->whereNotNull('contact_id')->when($cutoff !== null, fn ($q) => $q->where('captured_at', '>=', $cutoff))])
            ->orderByDesc('leads_count')
            ->limit(10)
            ->get();

        return [
            'datasets' => [
                [
                    'label' => 'لیدها',
                    'data' => $counts->pluck('leads_count')->all(),
                ],
            ],
            'labels' => $counts->pluck('name')->all(),
        ];
    }
}
