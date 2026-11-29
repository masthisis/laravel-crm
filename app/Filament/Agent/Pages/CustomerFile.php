<?php

namespace App\Filament\Agent\Pages;

use App\Filament\Concerns\ShowsCustomerFile;
use Filament\Pages\Page;

/** پرونده مشتری in the agent panel (spec 07). */
class CustomerFile extends Page
{
    use ShowsCustomerFile;

    protected static ?string $navigationIcon = 'heroicon-o-identification';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'customer-file';

    protected static string $view = 'filament.pages.customer-file';
}
