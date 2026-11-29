<?php

namespace App\Filament\Agent\Pages;

use App\Filament\Admin\Pages\ConversionReport as BaseConversionReport;
use App\Support\Roles;

/** The agent's own گزارش نرخ تبدیل: only the leads referred to them. */
class ConversionReport extends BaseConversionReport
{
    protected static ?int $navigationSort = 9;

    public string $grouping = 'monthly';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasAnyRole(Roles::agents());
    }

    protected function operatorId(): ?int
    {
        return auth()->id();
    }
}
