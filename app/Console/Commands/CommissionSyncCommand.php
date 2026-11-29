<?php

namespace App\Console\Commands;

use App\Services\Commission\CommissionSyncService;
use Illuminate\Console\Command;

class CommissionSyncCommand extends Command
{
    protected $signature = 'crm:commission-sync {--batch=500}';

    protected $description = 'همگام‌سازی فاکتورهای پرداخت‌شده با درآمد پورسانت (فقط درج)';

    public function handle(): int
    {
        $service = new CommissionSyncService((int) $this->option('batch'));

        if (! $service->enabled()) {
            $this->error('همگام‌سازی پورسانت غیرفعال است: مقدار CRM_COMMISSION_START_AT را تنظیم کنید (مثلاً «2026-12-01 00:00:00»).');

            return self::FAILURE;
        }

        $result = $service->sync();

        if ($result['skipped']) {
            $this->line('همگام‌سازی دیگری در حال اجراست — رد شد.');

            return self::SUCCESS;
        }

        $this->info("{$result['processed']} درآمد پورسانت ثبت شد.");

        return self::SUCCESS;
    }
}
