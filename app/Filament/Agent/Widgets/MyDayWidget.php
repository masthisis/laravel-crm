<?php

namespace App\Filament\Agent\Widgets;

use App\Filament\Agent\Pages\CallLogs;
use App\Filament\Agent\Pages\MyReferrals;
use App\Filament\Agent\Pages\Notes;
use App\Filament\Agent\Pages\Reminders;
use App\Models\CrmCallLog;
use App\Models\CrmNote;
use App\Models\CrmReferral;
use App\Services\Agent\ReminderAgenda;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Today at a glance, as the legacy «پیشخوان» cards (spec 04 §3.1): referrals, reminders, calls, notes. */
class MyDayWidget extends BaseWidget
{
    protected int|string|array $columnSpan = 'full';

    protected function getStats(): array
    {
        $agent = auth()->user();
        $exten = $agent->operatorCode() ?? '-';

        $calls = CrmCallLog::query()->where('exten', $exten)->whereDate('called_at', today())
            ->selectRaw("sum(case when type = 'incoming' then 1 else 0 end) as incoming, sum(case when type = 'outgoing' then 1 else 0 end) as outgoing")
            ->first();

        return [
            Stat::make('ارجاع روز', CrmReferral::query()->where('reagent_code', $exten)->whereDate('referred_at', today())->count())
                ->icon('heroicon-o-inbox-arrow-down')->extraAttributes(['class' => 'an-tone-accent'])->url(MyReferrals::getUrl()),
            Stat::make('یاداوری های روزانه', app(ReminderAgenda::class)->dueCount($agent))
                ->icon('heroicon-o-bell-alert')->extraAttributes(['class' => 'an-tone-warning'])->url(Reminders::getUrl()),
            Stat::make('تماس ورودی', (int) ($calls->incoming ?? 0))
                ->icon('heroicon-o-phone-arrow-down-left')->extraAttributes(['class' => 'an-tone-aqua'])->url(CallLogs::getUrl()),
            Stat::make('تماس خروجی', (int) ($calls->outgoing ?? 0))
                ->icon('heroicon-o-phone-arrow-up-right')->extraAttributes(['class' => 'an-tone-orange'])->url(CallLogs::getUrl()),
            Stat::make('یادداشت ها', CrmNote::query()->where('operator_id', $agent->id)->whereDate('created_at', today())->count())
                ->icon('heroicon-o-pencil-square')->extraAttributes(['class' => 'an-tone-violet'])->url(Notes::getUrl()),
        ];
    }
}
