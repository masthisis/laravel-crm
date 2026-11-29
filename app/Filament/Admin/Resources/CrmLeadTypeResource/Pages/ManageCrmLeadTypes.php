<?php

namespace App\Filament\Admin\Resources\CrmLeadTypeResource\Pages;

use App\Filament\Admin\Resources\CrmLeadTypeResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageCrmLeadTypes extends ManageRecords
{
    protected static string $resource = CrmLeadTypeResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
