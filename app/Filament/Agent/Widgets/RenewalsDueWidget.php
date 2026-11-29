<?php

namespace App\Filament\Agent\Widgets;

use App\Filament\Agent\Pages\CustomerFile;
use App\Models\LeadContact;
use App\Services\Legacy\LegacyDisabled;
use App\Services\Legacy\LegacyQueryTimeout;
use App\Services\Legacy\Repositories\LegacySubscriptionRepository;
use App\Support\Jalali;
use Filament\Widgets\Widget;

/** App subscriptions of MY leads that end within the renewal window: a reason to call. */
class RenewalsDueWidget extends Widget
{
    protected static string $view = 'filament.agent.widgets.renewals-due';

    protected int|string|array $columnSpan = 'full';

    public function getViewData(): array
    {
        $contacts = LeadContact::query()->where('owner_operator_id', auth()->id())->whereNotNull('customer_id')
            ->limit(5000)->get(['customer_id', 'name', 'phone'])->keyBy('customer_id');

        try {
            $ending = $contacts->isEmpty() ? [] : app(LegacySubscriptionRepository::class)
                ->endingBetween($contacts->keys()->all(), now(), now()->addDays((int) config('crm.subscriptions.renewal_window', 30)));
        } catch (LegacyDisabled|LegacyQueryTimeout) {
            $ending = [];
        }

        return ['renewals' => array_map(fn (array $s) => [
            'customer' => $contacts[$s['user_id']]->name ?: $contacts[$s['user_id']]->phone,
            'url' => CustomerFile::getUrl(['user' => $s['user_id']], panel: 'agent'),
            'text' => 'اشتراک '.$s['plan'].' — پایان اشتراک '.Jalali::format($s['end_date']),
        ], $ending)];
    }
}
