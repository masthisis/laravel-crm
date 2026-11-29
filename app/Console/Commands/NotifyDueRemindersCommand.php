<?php

namespace App\Console\Commands;

use App\Filament\Agent\Pages\Reminders;
use App\Models\CrmReferral;
use App\Models\Customer;
use App\Models\User;
use Carbon\Carbon;
use Filament\Notifications\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Every minute: a customer reminder or a referral follow-up («پیگیری مجدد»)
 * whose time has come is announced to its agent, live in the panel. Sent
 * once per reminder time; a reminder moved to a later time is announced again.
 */
class NotifyDueRemindersCommand extends Command
{
    protected $signature = 'crm:notify-due-reminders';

    protected $description = 'Notify agents of reminders and follow-ups that are due now';

    /** A reminder older than this when first seen (e.g. right after a deploy) is left to the morning digest. */
    private const MAX_LATE_HOURS = 12;

    public function handle(): int
    {
        $now = now();
        $since = $now->copy()->subHours(self::MAX_LATE_HOURS);
        $sent = 0;
        /** @var array<string, true> $announced agent id + customer id + time already announced as a customer reminder */
        $announced = [];

        $due = fn (Builder $q, string $at, string $notified) => $q->whereNotNull($at)->whereBetween($at, [$since, $now])
            ->where(fn ($w) => $w->whereNull($notified)->orWhereColumn($notified, '<', $at));

        $due(Customer::query()->whereNotNull('reminder_operator_id')->whereNull('reminder_done_at'), 'reminder_at', 'reminder_notified_at')
            ->with('reminderOperator')->chunkById(200, function ($customers) use (&$sent, &$announced, $now) {
                foreach ($customers as $customer) {
                    /** @var Customer $customer */
                    if ($customer->reminderOperator?->is_active) {
                        $this->notify($customer->reminderOperator, $customer->name ?: $customer->phone, $customer->reminder_note);
                        $sent++;
                        $announced[$this->key($customer->reminder_operator_id, $customer->id, $customer->reminder_at)] = true;
                    }
                    $customer->forceFill(['reminder_notified_at' => $now])->saveQuietly();
                }
            });

        $agents = User::query()->whereNotNull('exten')->where('is_active', true)->get()->keyBy(fn (User $u) => $u->operatorCode());
        $due(CrmReferral::query()->where('status', CrmReferral::STATUS_OPEN), 'follow_up_at', 'follow_up_notified_at')
            ->with('contact:id,phone,customer_id')
            ->chunkById(200, function ($referrals) use (&$sent, $announced, $now, $agents) {
                foreach ($referrals as $referral) {
                    /** @var CrmReferral $referral */
                    $agent = $agents[trim((string) $referral->reagent_code)] ?? null;
                    // A board follow-up also writes its linked customer's reminder (same agent, same time): announce it once.
                    $customerId = $referral->contact?->customer_id;
                    if ($agent !== null && ($customerId === null || ! isset($announced[$this->key($agent->id, $customerId, $referral->follow_up_at)]))) {
                        $this->notify($agent, trim($referral->name.' '.$referral->family) ?: $referral->phone, 'پیگیری مجدد');
                        $sent++;
                    }
                    $referral->forceFill(['follow_up_notified_at' => $now])->saveQuietly();
                }
            });

        $this->info("{$sent} reminder(s) notified.");

        return self::SUCCESS;
    }

    private function key(?int $agentId, int $customerId, mixed $at): string
    {
        return $agentId.'|'.$customerId.'|'.Carbon::parse($at)->format('Y-m-d H:i');
    }

    private function notify(User $agent, ?string $who, ?string $note): void
    {
        $notification = Notification::make()
            ->title('یادآوری: '.($who ?: 'بدون نام'))
            ->body($note)
            ->icon('heroicon-o-bell-alert')
            ->warning()
            ->actions([Action::make('open')->label('یاداوری های روزانه')->url(Reminders::getUrl(panel: 'agent'))]);

        $notification->sendToDatabase($agent, isEventDispatched: true); // the bell updates live
        $notification->broadcast($agent); // and a toast pops up if the panel is open
    }
}
