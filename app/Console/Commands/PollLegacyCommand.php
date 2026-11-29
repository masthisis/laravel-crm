<?php

namespace App\Console\Commands;

use App\Services\Intake\PollLegacyService;
use App\Services\Legacy\LegacyGateway;
use Illuminate\Console\Command;

class PollLegacyCommand extends Command
{
    protected $signature = 'crm:poll-legacy
        {--daemon : Keep polling every CRM_POLL_INTERVAL seconds}
        {--once : One pass (default)}';

    protected $description = 'بررسی دوره‌ای جدول‌های قدیمی بر اساس نشانگر شناسه یا بازه وضعیت و ارسال به ورودی';

    public function handle(PollLegacyService $service, LegacyGateway $legacy): int
    {
        if (! $legacy->enabled()) {
            $this->error('اتصال سامانه قدیمی غیرفعال است. مقدار LEGACY_DB_ENABLED=true را همراه با LEGACY_DB_HOST/DATABASE/USERNAME/PASSWORD تنظیم کنید.');

            return self::FAILURE;
        }

        $interval = max(5, (int) config('crm.events.poll_interval', 60));

        do {
            $counts = $service->pollAll();
            $total = array_sum($counts);

            if ($total > 0) {
                foreach ($counts as $cursor => $count) {
                    if ($count > 0) {
                        $this->line("  {$cursor}: {$count}");
                    }
                }
                $this->info("بررسی کامل شد: {$total} ردیف به ورودی ارسال شد");
            }

            if (! $this->option('daemon')) {
                return self::SUCCESS;
            }

            sleep($interval);
        } while (true);
    }
}
