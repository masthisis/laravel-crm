<?php

use App\Models\LeadLegacyCursor;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------
| Scheduled commands
|--------------------------------------------------------------------
| The external-database sync pulls leads from the foreign database
| configured in config/crm.php (external_sync). It is a no-op unless
| EXTERNAL_SYNC_ENABLED=true.
*/
Schedule::command('crm:sync-external-leads', ['--all'])->hourly()->withoutOverlapping()->onOneServer();

/*
| Daily agent digest: due + overdue follow-ups as database
| notifications (panel bell), 08:00 local time.
*/
Schedule::command('crm:send-followup-digest')->dailyAt('08:00');

/*
| What each lead bought, from the legacy orders (paid invoices also sync
| on arrival; this nightly pass catches anything missed). No-op while
| LEGACY_DB_ENABLED=false.
*/
Schedule::command('crm:sync-lead-purchases')->dailyAt('03:30')->withoutOverlapping()->onOneServer()
    ->when(fn () => (bool) config('crm.legacy.enabled'));

/*
| Leads, accounts, invoices and calls from the legacy DB (spec 03 §4);
| the poller itself never advances past unread rows.
*/
Schedule::command('crm:poll-legacy')->everyMinute()->withoutOverlapping(10)->onOneServer()
    ->when(fn () => (bool) config('crm.legacy.enabled'));

/*
| Commission earnings from paid invoices (spec 09 §2.3, legacy cron: every
| minute). Off until CRM_COMMISSION_START_AT is set.
*/
Schedule::command('crm:commission-sync')->everyMinute()->withoutOverlapping(10)->onOneServer()
    // With alireza3_new connected, wait for the one-time imports it depends on: agents, invoices with
    // their payment times, and the assignment history (the rate comes from the latest assignment).
    ->when(fn () => filled(config('crm.commission.start_at'))
        && (! config('crm.legacy.enabled') || collect(['operators', 'orders', 'referrals'])->every(fn ($s) => LeadLegacyCursor::importFinished($s))));

/*
| «در انتظار پرداخت» referrals unpaid after 14 days return to «تماس گرفته نشده».
*/
Schedule::command('crm:expire-waiting')->daily()->onOneServer();

/*
| Reminders and «پیگیری مجدد» follow-ups due now: a live notification to the agent.
*/
Schedule::command('crm:notify-due-reminders')->everyMinute()->withoutOverlapping(5)->onOneServer();
