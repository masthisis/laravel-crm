<?php

namespace App\Console\Commands;

use App\Filament\Agent\Pages\Reminders;
use App\Models\User;
use App\Services\Agent\ReminderAgenda;
use App\Support\Roles;
use Filament\Notifications\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Console\Command;

/**
 * Morning digest: each agent's due reminders («یاداوری های روزانه»,
 * spec 04 §3.6) as a panel notification.
 */
class SendFollowUpDigestCommand extends Command
{
    protected $signature = 'crm:send-followup-digest';

    protected $description = 'ارسال خلاصه یادآوری‌های امروز برای هر کارشناس';

    public function handle(): int
    {
        // Overdue + today, not done: the same number as the page and the dashboard (ReminderAgenda).
        $agenda = app(ReminderAgenda::class);
        $agents = User::query()->role(Roles::agents())->where('is_active', true)->get()
            ->map(fn (User $a) => [$a, $agenda->dueCount($a)])->filter(fn (array $p) => $p[1] > 0);

        foreach ($agents as [$agent, $count]) {

            Notification::make()
                ->title("{$count} یادآوری برای امروز")
                ->icon('heroicon-o-phone')
                ->color($count > 5 ? 'danger' : 'warning')
                ->actions([Action::make('open')->label('یاداوری های روزانه')->url(Reminders::getUrl(panel: 'agent'))])
                ->sendToDatabase($agent, isEventDispatched: true);
        }

        $this->info("خلاصه یادآوری‌ها برای {$agents->count()} کارشناس ارسال شد.");

        return self::SUCCESS;
    }
}
