<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Lookup lists (spec 06 §1.4) with the legacy ids and names: copied call-queue
 * rows and notes carry these ids, so they must match rayan_crmdepartmentsupport,
 * rayan_crmcategorynote and rayan_oncallscategory. Insert-if-missing by id: a
 * re-seed keeps names and rows admins changed or added.
 */
class CrmLookupSeeder extends Seeder
{
    /** @var array<string, array<int, string>> table => legacy id => name */
    public const LISTS = [
        'crm_departments' => [
            1 => 'فروش', 2 => 'دسترسی فایل ها', 3 => 'مشکل پرداخت', 4 => 'دیگر',
            5 => 'پشتیبانی', 6 => 'سبد گردانی', 7 => 'مشکل کانال پشتیبانی', 8 => 'مشکل دوره پرایس اپلیکیشن',
        ],
        'crm_note_categories' => [
            1 => 'دوره اورژانسی ارزهای دیجیتال', 2 => 'شروع قدرتمند بورس', 3 => 'آقای معامله گر', 4 => 'پکیج دوستان نزدیک',
            5 => 'دوره جامع صفر تا ثروت', 6 => 'دوره معجزه نوسان گیری', 7 => 'هیچکدام', 8 => 'کانال سیگنال ارز دیجیتال',
            9 => 'تمدید کانال سیگنال ارز دیجیتال', 10 => 'سبد گردانی', 11 => 'درامد دلاری',
        ],
        'crm_oncall_categories' => [1 => 'عدم پاسخگویی', 2 => 'پاسخ داده شده', 3 => 'پیگیری مجدد'],
    ];

    public function run(): void
    {
        foreach (self::LISTS as $table => $rows) {
            foreach ($rows as $id => $name) {
                if (! DB::table($table)->where('id', $id)->exists()) {
                    DB::table($table)->insert(['id' => $id, 'name' => $name]);
                }
            }

            // Explicit ids leave a PostgreSQL id sequence behind: move it past them.
            if (DB::getDriverName() === 'pgsql') {
                DB::statement("SELECT setval(pg_get_serial_sequence('{$table}', 'id'), (SELECT COALESCE(MAX(id), 1) FROM {$table}))");
            }
        }
    }
}
