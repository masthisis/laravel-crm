<?php

namespace App\Filament\Agent\Pages;

use App\Filament\Agent\Widgets\AgentStatsWidget;
use App\Filament\Agent\Widgets\CommissionsBySourceChart;
use App\Filament\Agent\Widgets\MyDashboardTables;
use App\Filament\Agent\Widgets\MyDayWidget;
use App\Filament\Agent\Widgets\RenewalsDueWidget;
use Filament\Pages\Dashboard as BaseDashboard;

class Dashboard extends BaseDashboard
{
    protected static ?string $title = 'داشبورد';

    protected static ?string $navigationLabel = 'داشبورد';

    public function getColumns(): int|string|array
    {
        return 2;
    }

    public function getWidgets(): array
    {
        // Today's work first (doors into each queue), then what needs a call or a payment, then this month's figures.
        return [
            MyDayWidget::class,
            RenewalsDueWidget::class,
            // Spec 04 §3.1 dashboard panels.
            MyDashboardTables::make(['panel' => 'invoices']),
            AgentStatsWidget::class,
            CommissionsBySourceChart::class,
            MyDashboardTables::make(['panel' => 'calls']),
            MyDashboardTables::make(['panel' => 'notes']),
        ];
    }
}
