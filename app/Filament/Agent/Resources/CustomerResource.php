<?php

namespace App\Filament\Agent\Resources;

use App\Filament\Admin\Resources\CustomerResource as AdminCustomerResource;
use App\Filament\Agent\Pages\CustomerFile;
use App\Filament\Agent\Resources\CustomerResource\Pages;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Builder;

/** The agent's own customers: same list, scoped to the logged-in owner. */
class CustomerResource extends AdminCustomerResource
{
    protected static ?int $navigationSort = 4;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->whereHas('leadContacts', fn (Builder $c) => $c->where('owner_operator_id', auth()->id()));
    }

    protected static function fileUrl(Customer $record): string
    {
        return CustomerFile::getUrl(['user' => $record->id]);
    }

    protected static function ownerFilters(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListCustomers::route('/')];
    }
}
