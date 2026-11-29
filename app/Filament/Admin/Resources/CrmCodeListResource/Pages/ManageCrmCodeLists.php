<?php

namespace App\Filament\Admin\Resources\CrmCodeListResource\Pages;

use App\Filament\Admin\Resources\CrmCodeListResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageCrmCodeLists extends ManageRecords
{
    protected static string $resource = CrmCodeListResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
