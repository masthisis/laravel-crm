<?php

namespace App\Support;

use App\Models\CrmSetting;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Settings edited in the panel: technical ones by the developer
 * («تنظیمات توسعه‌دهنده»: legacy DB, PWA, SMS, polling) and sales ones by the
 * sales manager («تنظیمات فروش»: commission start and default, board days). A value saved here
 * overrides .env; an empty value falls back to .env. They are applied to
 * config on every boot, so web, queue and scheduler all see them.
 */
class CrmSettings
{
    private const CACHE_KEY = 'crm-settings';

    /** key => [config paths, type]; type: string | int | bool | secret (never shown back). */
    public const FIELDS = [
        'legacy_enabled' => [['crm.legacy.enabled'], 'bool'],
        'legacy_host' => [['database.connections.legacy.host', 'database.connections.legacy_write.host'], 'string'],
        'legacy_port' => [['database.connections.legacy.port', 'database.connections.legacy_write.port'], 'int'],
        'legacy_database' => [['database.connections.legacy.database', 'database.connections.legacy_write.database'], 'string'],
        'legacy_username' => [['database.connections.legacy.username'], 'string'],
        'legacy_password' => [['database.connections.legacy.password'], 'secret'],
        'legacy_timeout' => [['crm.legacy.statement_timeout_seconds'], 'int'],
        'legacy_write_username' => [['database.connections.legacy_write.username'], 'string'],
        'legacy_write_password' => [['database.connections.legacy_write.password'], 'secret'],
        'status_lookback_days' => [['crm.events.status_lookback_days'], 'int'],
        'webinar_product_id' => [['crm.events.webinar_product_id'], 'int'],
        'event_secret' => [['crm.events.secret'], 'secret'],
        'pwa_url' => [['crm.pwa.url'], 'string'],
        'pwa_api_url' => [['crm.pwa.api_url'], 'string'],
        'pwa_impersonation_secret' => [['crm.pwa.impersonation_secret'], 'secret'],
        'sms_api_key' => [['crm.sms.api_key'], 'secret'],
        'sms_base_url' => [['crm.sms.base_url'], 'string'],
        'sms_daily_limit' => [['crm.sms.daily_limit'], 'int'],
        // Sales settings («تنظیمات فروش», sales manager)
        'commission_start_at' => [['crm.commission.start_at'], 'string'],
        'commission_default_percent' => [['crm.commission.default_percent'], 'float'],
        'waiting_days' => [['crm.board.waiting_days'], 'int'],
        'waiting_late_days' => [['crm.board.waiting_late_days'], 'int'],
    ];

    /** @return array<string, string|null> saved values by key */
    public static function stored(): array
    {
        try {
            return Cache::rememberForever(self::CACHE_KEY, fn () => CrmSetting::query()->pluck('value', 'key')->all());
        } catch (Throwable) {
            return []; // not migrated yet, or no database during build: .env only
        }
    }

    /** Push the saved values into config (empty = keep .env). */
    public static function apply(): void
    {
        foreach (self::stored() as $key => $value) {
            if ($value === null || $value === '' || ! isset(self::FIELDS[$key])) {
                continue;
            }
            [$paths, $type] = self::FIELDS[$key];
            foreach ($paths as $path) {
                config([$path => self::cast($value, $type)]);
            }
        }
    }

    /** Current effective value (saved, else .env), for the form. Secrets are never returned. */
    public static function current(string $key): mixed
    {
        [$paths, $type] = self::FIELDS[$key];

        return $type === 'secret' ? null : config($paths[0]);
    }

    public static function isSet(string $key): bool
    {
        return filled(config(self::FIELDS[$key][0][0]));
    }

    /**
     * Save the form. A blank secret keeps the saved one; other blanks clear
     * the override (back to .env). Running workers are told to restart so
     * they pick the change up.
     *
     * @param  array<string, mixed>  $values
     */
    public static function save(array $values, ?int $userId): void
    {
        foreach (self::FIELDS as $key => [, $type]) {
            if (! array_key_exists($key, $values)) {
                continue;
            }
            $value = $values[$key];
            if ($type === 'secret' && blank($value)) {
                continue;
            }
            $value = $type === 'bool' ? ($value ? '1' : '0') : (blank($value) ? null : trim((string) $value));
            CrmSetting::query()->updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $userId]);
        }

        Cache::forget(self::CACHE_KEY);
        self::apply();
        DB::purge('legacy');
        DB::purge('legacy_write');
        Artisan::call('queue:restart');
    }

    private static function cast(string $value, string $type): mixed
    {
        return match ($type) {
            'bool' => $value === '1',
            'int' => (int) $value,
            'float' => (float) $value,
            default => $value,
        };
    }
}
