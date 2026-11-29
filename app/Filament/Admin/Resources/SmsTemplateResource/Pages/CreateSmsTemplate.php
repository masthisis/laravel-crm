<?php

namespace App\Filament\Admin\Resources\SmsTemplateResource\Pages;

use App\Filament\Admin\Resources\SmsTemplateResource;
use Filament\Resources\Pages\CreateRecord;

class CreateSmsTemplate extends CreateRecord
{
    protected static string $resource = SmsTemplateResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['created_by'] = auth()->id();

        return $data;
    }
}
