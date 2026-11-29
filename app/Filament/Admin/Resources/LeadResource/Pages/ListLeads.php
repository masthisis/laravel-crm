<?php

namespace App\Filament\Admin\Resources\LeadResource\Pages;

use App\Filament\Admin\Resources\LeadResource;
use App\Models\LeadSource;
use App\Services\Leads\CaptureResult;
use App\Services\Leads\LeadCaptureService;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListLeads extends ListRecords
{
    protected static string $resource = LeadResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // «لید جدید»: a manual lead into an existing source.
            Action::make('newLead')
                ->label('لید جدید')
                ->icon('heroicon-m-plus')
                ->visible(fn () => (bool) auth()->user()?->can('leads.create'))
                ->form([
                    Forms\Components\Select::make('source_id')->label('منبع لید')->required()
                        ->options(fn () => LeadSource::query()->where('driver', LeadSource::DRIVER_STORED)->where('is_active', true)->orderBy('sort')->pluck('name', 'id'))
                        ->default(fn () => LeadSource::query()->where('slug', 'lead_from_admin')->value('id')),
                    Forms\Components\TextInput::make('phone')->label('موبایل')->required(),
                    Forms\Components\TextInput::make('name')->label('نام و نام خانوادگی'),
                    Forms\Components\Textarea::make('comment')->label('توضیحات')->rows(2),
                ])
                ->action(function (array $data) {
                    $result = app(LeadCaptureService::class)->capture(LeadSource::query()->findOrFail((int) $data['source_id']), [
                        'phone' => $data['phone'],
                        'name' => $data['name'] ?? null,
                        'payload' => array_filter(['comment' => $data['comment'] ?? null, 'created_by' => auth()->id()]),
                    ]);

                    match ($result->status) {
                        CaptureResult::INVALID_PHONE => Notification::make()->title('شماره نامعتبر')->danger()->send(),
                        CaptureResult::REFUSED => Notification::make()->title('این منبع لید ورودی نمی‌پذیرد.')->danger()->send(),
                        default => Notification::make()->title('لید ثبت شد.')->success()->send(),
                    };
                }),
        ];
    }
}
