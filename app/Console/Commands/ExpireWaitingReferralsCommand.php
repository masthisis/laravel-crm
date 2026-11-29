<?php

namespace App\Console\Commands;

use App\Filament\Agent\Pages\MyReferrals;
use App\Models\CrmReferral;
use App\Models\User;
use App\Services\Leads\AgentBoardService;
use Filament\Notifications\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Console\Command;

/** «در انتظار پرداخت» cards unpaid after the waiting days («تنظیمات فروش») go back to «تماس گرفته نشده» (the board already shows them there). */
class ExpireWaitingReferralsCommand extends Command
{
    protected $signature = 'crm:expire-waiting';

    protected $description = 'Return expired «در انتظار پرداخت» referrals to «تماس گرفته نشده» and tell their agents';

    public function handle(): int
    {
        $expired = CrmReferral::query()->where('stage', AgentBoardService::STAGE_WAITING)
            ->where('stage_at', '<', now()->subDays(AgentBoardService::waitingDays()));
        $perExten = (clone $expired)->selectRaw('reagent_code, COUNT(*) AS n')->groupBy('reagent_code')->pluck('n', 'reagent_code');
        $n = $expired->update(['stage' => null]);

        // Each agent hears how many of their «در انتظار پرداخت» leads went back.
        $agents = User::query()->whereIn('exten', $perExten->keys())->where('is_active', true)->get();
        foreach ($agents as $agent) {
            Notification::make()
                ->title(($perExten[$agent->exten] ?? 0).' لید «در انتظار پرداخت» به «تماس گرفته نشده» برگشت')
                ->body('مهلت پرداخت ('.AgentBoardService::waitingDays().' روز) تمام شد.')
                ->icon('heroicon-o-arrow-uturn-left')
                ->warning()
                ->actions([Action::make('open')->label('ارجاع روز')->url(MyReferrals::getUrl(panel: 'agent'))])
                ->sendToDatabase($agent, isEventDispatched: true);
        }
        $this->info("Returned {$n} referral(s).");

        return self::SUCCESS;
    }
}
