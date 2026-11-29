<?php

namespace App\Console\Commands;

use App\Services\Phone\PbxService;
use Illuminate\Console\Command;

class VerifyCdrCommand extends Command
{
    protected $signature = 'crm:verify-cdr {--minutes=40 : بازه بررسی تماس‌های تأییدنشده (دقیقه)}';

    protected $description = 'تکمیل مدت و نتیجه تماس‌ها از پل CDR مرکز تلفن';

    public function handle(PbxService $pbx): int
    {
        if (! $pbx->bridgeEnabled()) {
            $this->error('پل مرکز تلفن تنظیم نشده است (CRM_PBX_BRIDGE).');

            return self::FAILURE;
        }

        $verified = $pbx->verifyCdr((int) $this->option('minutes'));

        $this->info("{$verified} تماس تأیید شد.");

        return self::SUCCESS;
    }
}
