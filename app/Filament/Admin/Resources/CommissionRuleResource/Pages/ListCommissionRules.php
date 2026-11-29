<?php

namespace App\Filament\Admin\Resources\CommissionRuleResource\Pages;

use App\Filament\Admin\Resources\CommissionRuleResource;
use App\Models\LeadSource;
use App\Services\Commission\CommissionRuleResolver;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListCommissionRules extends ListRecords
{
    protected static string $resource = CommissionRuleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('simulate')
                ->label('شبیه‌ساز')
                ->color('gray')
                ->modalSubmitActionLabel('محاسبه')
                ->form(CommissionRuleResource::sourceSelects())
                ->action(function (array $data) {
                    $rule = (new CommissionRuleResolver)->resolve(
                        $data['original_source_id'] ?? null,
                        $data['reengaged_source_id'] ?? null,
                        $data['sold_source_id'] ?? null,
                    );

                    if ($rule !== null) {
                        $body = "{$rule->name}: {$rule->rate}٪";
                    } else {
                        // Same fallback as CommissionSyncService: sold source rate, else default.
                        $rate = LeadSource::query()->find($data['sold_source_id'] ?? null)?->commission_percent
                            ?? config('crm.commission.default_percent', 2);
                        $body = "قانونی منطبق نیست؛ پیش‌فرض: {$rate}٪";
                    }

                    Notification::make()->title($body)->success()->persistent()->send();
                }),
            Actions\CreateAction::make(),
        ];
    }
}
