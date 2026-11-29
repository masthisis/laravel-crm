<?php

namespace App\Console\Commands;

use App\Services\Legacy\LegacyReferralImporter;
use Illuminate\Console\Command;

class ImportLegacyReferralsCommand extends Command
{
    protected $signature = 'crm:import-legacy-referrals {--chunk=500}';

    protected $description = 'Import the whole legacy assignment history (rayan_lead_referal), idempotent';

    public function handle(LegacyReferralImporter $importer): int
    {
        $after = 0; // rescan from 0: existing rows only refresh their close fields
        $total = ['read' => 0, 'inserted' => 0, 'updated' => 0];
        do {
            $r = $importer->importChunk($after, max(1, (int) $this->option('chunk')));
            $after = $r['last_id'];
            foreach ($total as $k => $_) {
                $total[$k] += $r[$k];
            }
            $this->line("... up to legacy id {$after}");
        } while (! $r['done']);

        $this->info("read {$total['read']}, inserted {$total['inserted']}, updated {$total['updated']}");
        foreach ($importer->unmappedExtens() as $exten => $n) {
            $this->warn("unmapped exten {$exten}: {$n}");
        }

        return self::SUCCESS;
    }
}
