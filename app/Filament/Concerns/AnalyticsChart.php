<?php

namespace App\Filament\Concerns;

use Filament\Support\RawJs;

/**
 * Chart.js options that draw like the analytics dashboard's Recharts charts (AssetsChart.jsx): one
 * category colour per bar (cat-1…cat-7), value grid lines only, 11px muted ticks, rounded bar ends and the
 * analytics tooltip. Colours are scriptable, read from the theme's CSS variables at draw time, so the chart
 * follows the light/dark switch (window.crmCss is defined in resources/views/filament/shell/scripts.blade.php).
 */
trait AnalyticsChart
{
    protected function getType(): string
    {
        return 'bar';
    }

    protected function getOptions(): RawJs
    {
        return RawJs::make(<<<'JS'
            {
                indexAxis: 'y',
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        rtl: true,
                        textDirection: 'rtl',
                        displayColors: false,
                        cornerRadius: 10,
                        padding: 10,
                        borderWidth: 1,
                        backgroundColor: () => window.crmCss('--surface-raised'),
                        borderColor: () => window.crmCss('--border'),
                        titleColor: () => window.crmCss('--foreground'),
                        bodyColor: () => window.crmCss('--secondary'),
                        titleFont: { size: 12, weight: '600' },
                        bodyFont: { size: 12 },
                    },
                },
                datasets: {
                    bar: {
                        backgroundColor: (context) => window.crmCss('--cat-' + ((context.dataIndex % 7) + 1)),
                        borderWidth: 0,
                        borderRadius: 4,
                        borderSkipped: 'start',
                        maxBarThickness: 22,
                    },
                },
                scales: {
                    x: {
                        beginAtZero: true,
                        border: { display: false },
                        grid: { display: true, color: () => window.crmCss('--grid') },
                        ticks: { precision: 0, color: () => window.crmCss('--muted'), font: { size: 11 } },
                    },
                    y: {
                        border: { display: true, color: () => window.crmCss('--baseline') },
                        grid: { display: false },
                        ticks: { color: () => window.crmCss('--foreground'), font: { size: 11 } },
                    },
                },
            }
        JS);
    }
}
