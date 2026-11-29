<?php

namespace App\Services\Legacy;

use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;

/**
 * «آزمایش اتصال»: tries connection settings before they are saved, on a
 * throw-away connection. Reads only: it connects, checks the tables the
 * CRM needs and reads one row count. The ticket-reply user is only
 * connected, never used to write.
 */
class LegacyConnectionTester
{
    /** Tables every import and poll needs; a missing one is reported, not fatal. */
    public const REQUIRED_TABLES = ['rayan_users', 'rayan_starttraining', 'rayan_prefactor_group', 'rayan_prefactor_sub', 'rayan_lead_referal',
        'rayan_discount', 'rayan_crmoperator', 'utm_link', 'utm_record', 'source_attribution'];

    private const PROBE = 'legacy_probe';

    /**
     * @param  array<string, mixed>  $connection  a database.connections entry
     * @return array{ok: bool, message: string, missing: list<string>}
     */
    public function test(array $connection, bool $checkTables = true): array
    {
        config(['database.connections.'.self::PROBE => $connection + ['options' => [PDO::ATTR_TIMEOUT => 5]]]);
        DB::purge(self::PROBE);

        try {
            $db = DB::connection(self::PROBE);
            $db->select('SELECT 1');
            if (! $checkTables) {
                return ['ok' => true, 'message' => 'اتصال برقرار شد.', 'missing' => []];
            }

            $missing = array_values(array_filter(self::REQUIRED_TABLES, fn (string $t) => ! $db->getSchemaBuilder()->hasTable($t)));
            $users = in_array('rayan_users', $missing, true) ? null : (int) ($db->table('rayan_users')->max('id') ?? 0);

            return [
                'ok' => $missing === [],
                'message' => $missing === []
                    ? 'اتصال برقرار شد؛ همه جدول‌ها پیدا شدند'.($users !== null ? " (آخرین شناسه کاربر: {$users})." : '.')
                    : 'اتصال برقرار شد ولی این جدول‌ها پیدا نشدند یا دسترسی ندارند: '.implode('، ', $missing),
                'missing' => $missing,
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'اتصال برقرار نشد: '.$e->getMessage(), 'missing' => []];
        } finally {
            DB::purge(self::PROBE);
        }
    }
}
