<?php

namespace App\Console\Commands;

use App\Models\LeadSource;
use App\Models\SyncRun;
use App\Models\User;
use App\Services\Leads\CaptureResult;
use App\Services\Leads\LeadCaptureService;
use App\Support\Roles;
use Filament\Notifications\Notification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Pulls leads from one or more external databases into this CRM.
 *
 * Connections are configured in config/crm.php (external_sync.connections)
 * — each names a DB connection, a table, a reference column and a
 * column mapping, so any foreign table can be ingested without touching
 * its schema. Reads are ordered by the reference column and chunked
 * (memory-safe); the last processed ref is stored on each run, so the
 * next run is incremental. Runs are audited in sync_runs. Rows become
 * entries of the connection's source through the one capture path,
 * keyed by the external ref, so a re-read row is never stored twice.
 */
class SyncExternalLeadsCommand extends Command
{
    protected $signature = 'crm:sync-external-leads
                            {connection? : Connection name from crm.external_sync.connections (default: the legacy single connection)}
                            {--all : Sync every configured connection}
                            {--dry-run : Report what would happen, write nothing}';

    protected $description = 'درون‌ریزی لید از پایگاه‌داده‌های لید بیرونی — تکه‌ای، افزایشی و دارای ثبت رسیدگی';

    protected const CHUNK = 200;

    public function handle(): int
    {
        if (! config('crm.external_sync.enabled')) {
            $this->info('همگام‌سازی بیرونی غیرفعال است (EXTERNAL_SYNC_ENABLED=false). کاری برای انجام نیست.');

            return self::SUCCESS;
        }

        $names = $this->connectionNames();

        if ($names === []) {
            $this->error('هیچ اتصال همگام‌سازی بیرونی تنظیم نشده است.');

            return self::FAILURE;
        }

        $failed = false;

        foreach ($names as $name) {
            $failed = ! $this->syncConnection($name) || $failed;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return array<int, string> */
    protected function connectionNames(): array
    {
        if ($this->option('all')) {
            return array_keys((array) config('crm.external_sync.connections', []));
        }

        $name = (string) ($this->argument('connection') ?: 'external');

        return [$name];
    }

    /**
     * @return array<string, mixed>|null Connection config, or null when not configured.
     */
    protected function configFor(string $name): ?array
    {
        $config = config("crm.external_sync.connections.{$name}");

        // Backwards-compatible fallback to the legacy flat config.
        if ($config === null && $name === 'external') {
            $config = [
                'connection' => config('crm.external_sync.connection', 'external'),
                'table' => config('crm.external_sync.table', 'external_leads'),
                'reference_column' => config('crm.external_sync.reference_column', 'id'),
                'columns' => (array) config('crm.external_sync.columns', []),
                'source_name' => (string) config('crm.external_sync.source_name', 'پایگاه‌داده بیرونی'),
            ];
        }

        if (! is_array($config)) {
            $this->error("اتصال [{$name}] تنظیم نشده است.");

            return null;
        }

        return $config;
    }

    protected function syncConnection(string $name): bool
    {
        $config = $this->configFor($name);

        if ($config === null) {
            return false;
        }

        $run = SyncRun::create([
            'connection_name' => $name,
            'source_name' => $config['source_name'] ?? 'پایگاه‌داده بیرونی',
            'trigger' => $this->option('all') ? 'schedule' : 'manual',
            'dry_run' => (bool) $this->option('dry-run'),
            'started_at' => now(),
        ]);

        // One stored source per connection (slug by connection name: Persian names slug to nothing).
        $source = LeadSource::query()->firstOrCreate(
            ['slug' => 'external-'.str($name)->slug()],
            ['name' => trim((string) $config['source_name']), 'type' => 'database_sync', 'is_active' => true, 'driver' => LeadSource::DRIVER_STORED],
        );
        $capture = app(LeadCaptureService::class);
        $refColumn = (string) $config['reference_column'];
        $columns = (array) $config['columns'];

        $lastRef = SyncRun::query()
            ->where('connection_name', $name)
            ->where('dry_run', false)
            ->whereNotNull('last_ref')
            ->latest('id')
            ->value('last_ref');

        $counts = ['seen' => 0, 'imported' => 0, 'skipped' => 0, 'failed' => 0];
        $errors = [];
        $cursor = $lastRef;

        try {
            DB::connection((string) $config['connection'])
                ->table((string) $config['table'])
                ->when($lastRef !== null, fn ($query) => $query->where($refColumn, '>', $lastRef))
                ->orderBy($refColumn)
                ->chunkById(self::CHUNK, function ($rows) use (&$cursor, &$counts, &$errors, $source, $refColumn, $columns, $run, $capture): void {
                    foreach ($rows as $row) {
                        $counts['seen']++;

                        $ref = $row->{$refColumn} ?? null;

                        if ($ref === null) {
                            $counts['failed']++;
                            $errors[] = ['ref' => null, 'reason' => 'شناسه مرجع وجود ندارد.'];

                            continue;
                        }

                        // Incremental cursor: highest ref wins (chunkById is ordered).
                        $cursor = (string) $ref;

                        if ($run->dry_run) {
                            $counts['imported']++;

                            continue;
                        }

                        $result = $capture->capture($source, [
                            'phone' => $row->{$columns['phone'] ?? 'phone'} ?? null,
                            'name' => $row->{$columns['name'] ?? 'name'} ?? null,
                            'origin_ref' => (string) $ref,
                            'payload' => array_filter(['email' => $row->{$columns['email'] ?? 'email'} ?? null, 'connection' => $run->connection_name]),
                        ]);

                        if ($result->status === CaptureResult::ALREADY_CAPTURED) {
                            $counts['skipped']++;
                        } elseif ($result->status === CaptureResult::INVALID_PHONE) {
                            $counts['failed']++; // stored flagged, reported here
                            $errors[] = ['ref' => (string) $ref, 'reason' => 'شماره موبایل معتبر نیست.'];
                        } else {
                            $counts['imported']++;
                        }
                    }
                }, $refColumn);
        } catch (\Throwable $e) {
            $run->update([
                'seen' => $counts['seen'],
                'imported' => $counts['imported'],
                'skipped' => $counts['skipped'],
                'failed' => $counts['failed'],
                'last_ref' => $cursor,
                'errors' => array_merge($errors, [['ref' => null, 'reason' => 'اتصال ناموفق بود: '.$e->getMessage()]]),
                'finished_at' => now(),
            ]);

            $this->error("[{$name}] همگام‌سازی ناموفق بود: {$e->getMessage()}");

            $this->notifyAdminsOfFailure($name, $e->getMessage());

            return false;
        }

        $run->update([...$counts, 'last_ref' => $cursor, 'errors' => $errors ?: null, 'finished_at' => now()]);

        $this->info(sprintf(
            '[%s] %sبررسی‌شده %d، درون‌ریزی‌شده %d، ردشده %d، ناموفق %d (نشانگر: %s)',
            $name,
            $run->dry_run ? 'اجرای آزمایشی — ' : '',
            $counts['seen'],
            $counts['imported'],
            $counts['skipped'],
            $counts['failed'],
            (string) $cursor,
        ));

        return true;
    }

    protected function notifyAdminsOfFailure(string $connection, string $message): void
    {
        $admins = User::query()->role(Roles::managers())->where('is_active', true)->get();

        Notification::make()
            ->title("همگام‌سازی بیرونی ناموفق بود [{$connection}]")
            ->icon('heroicon-o-exclamation-triangle')
            ->color('danger')
            ->body($message)
            ->sendToDatabase($admins, isEventDispatched: true);
    }
}
