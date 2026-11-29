<?php

namespace App\Console\Commands;

use App\Services\Leads\LegacyLeadPurchaseSync;
use App\Services\Legacy\LegacyGateway;
use Illuminate\Console\Command;

class SyncLeadPurchasesCommand extends Command
{
    protected $signature = 'crm:sync-lead-purchases';

    protected $description = 'به‌روزرسانی خریدهای هر لید از سفارش‌های سامانه قدیمی';

    public function handle(LegacyLeadPurchaseSync $sync, LegacyGateway $legacy): int
    {
        if (! $legacy->enabled()) {
            $this->error('اتصال سامانه قدیمی غیرفعال است (LEGACY_DB_ENABLED=true را تنظیم کنید).');

            return self::FAILURE;
        }

        $this->info($sync->syncAll().' لید به‌روز شد.');

        return self::SUCCESS;
    }
}
