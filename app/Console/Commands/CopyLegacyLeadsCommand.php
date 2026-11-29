<?php

namespace App\Console\Commands;

use App\Services\Leads\LegacyCopyService;
use App\Services\Legacy\LegacyGateway;
use Illuminate\Console\Command;

class CopyLegacyLeadsCommand extends Command
{
    protected $signature = 'crm:copy-legacy-leads
        {--adapter= : One adapter (starttraining, ask, …); omit with --all for every adapter}
        {--all : Copy every adapter}
        {--chunk=1000 : Rows per step}
        {--max-steps=200 : Safety limit of steps per adapter}';

    protected $description = 'کپی جدول‌های لید سامانه قدیمی به سرویس لید بر اساس نشانگر شناسه';

    public function handle(LegacyCopyService $service, LegacyGateway $legacy): int
    {
        if (! $legacy->enabled()) {
            $this->error('اتصال سامانه قدیمی غیرفعال است. مقدار LEGACY_DB_ENABLED=true را همراه با LEGACY_DB_HOST/DATABASE/USERNAME/PASSWORD تنظیم کنید.');

            return self::FAILURE;
        }

        $adapters = $this->option('all')
            ? $service->adapters()
            : [(string) $this->option('adapter')];

        if (! $this->option('all') && ! in_array($adapters[0], $service->adapters(), true)) {
            $this->error('آداپتور ناشناخته «'.$adapters[0].'». موارد موجود: '.implode(', ', $service->adapters()));

            return self::FAILURE;
        }

        $chunk = max(1, (int) $this->option('chunk'));
        $maxSteps = max(1, (int) $this->option('max-steps'));

        foreach ($adapters as $adapter) {
            $this->info("در حال کپی {$adapter} …");
            $steps = 0;
            $total = 0;

            do {
                $result = $service->step($adapter, $chunk);
                $total += $result['copied'];
                $steps++;

                if ($result['copied'] > 0) {
                    $this->line("  مرحله {$steps}: {$result['copied']} مورد کپی شد (نشانگر: {$result['last_id']})");
                }
            } while (! $result['done'] && $steps < $maxSteps);

            $this->info("  پایان: {$total} ورودی جدید برای {$adapter}");
        }

        return self::SUCCESS;
    }
}
