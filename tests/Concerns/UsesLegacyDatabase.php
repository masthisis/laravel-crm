<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Points the `legacy` and `legacy_write` connections at one temporary
 * sqlite file holding every legacy table the CRM reads
 * (tests/Fixtures/legacy_schema.php). Call bootLegacyDatabase() in
 * beforeEach; pass $without to simulate a partial deployment.
 */
trait UsesLegacyDatabase
{
    protected string $legacyFile;

    /** @param  list<string>  $without  tables to leave out */
    protected function bootLegacyDatabase(array $without = []): void
    {
        $this->legacyFile = sys_get_temp_dir().'/crm-legacy-'.getmypid().'.sqlite';
        File::delete($this->legacyFile);
        touch($this->legacyFile);

        $connection = ['driver' => 'sqlite', 'database' => $this->legacyFile, 'prefix' => '', 'foreign_key_constraints' => false];

        config([
            'database.connections.legacy' => $connection,
            'database.connections.legacy_write' => $connection,
            'crm.legacy.enabled' => true,
            'crm.legacy.connection' => 'legacy',
            'crm.legacy.write_connection' => 'legacy_write',
        ]);
        DB::purge('legacy');
        DB::purge('legacy_write');

        foreach (require base_path('tests/Fixtures/legacy_schema.php') as $table => $columns) {
            if (in_array($table, $without, true)) {
                continue;
            }

            $definitions = array_map(
                fn (string $c) => $c === 'id' ? 'id INTEGER PRIMARY KEY AUTOINCREMENT' : '"'.$c.'"',
                $columns,
            );
            DB::connection('legacy')->statement('CREATE TABLE "'.$table.'" ('.implode(', ', $definitions).')');
        }

        $this->beforeApplicationDestroyed(function () {
            DB::purge('legacy');
            DB::purge('legacy_write');
            File::delete($this->legacyFile);
        });
    }

    /** @param  array<string, mixed>|list<array<string, mixed>>  $rows */
    protected function legacyInsert(string $table, array $rows): int
    {
        DB::connection('legacy')->table($table)->insert($rows);

        return (int) DB::connection('legacy')->table($table)->max('id');
    }
}
